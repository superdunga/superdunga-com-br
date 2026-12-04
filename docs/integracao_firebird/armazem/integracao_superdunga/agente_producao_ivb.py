"""One-shot HTTPS worker shared by the principal and auxiliary IVB roles."""

from contextlib import closing
import hashlib
import json
import re
import sqlite3
import ssl
from urllib.parse import urlsplit
from urllib.request import build_opener, HTTPRedirectHandler, HTTPSHandler, Request

from controle_producao_ivb import FASES_COM_GRAVACAO, serializar


LIMITE = 262144
PASSOS = {'auxiliar': 'aplicar_auxiliar', 'principal': 'marcar_principal'}


class SemRedirecionar(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def hex_valido(valor, tamanho):
    return isinstance(valor, str) and re.fullmatch(r'[a-f0-9]{%s}' % tamanho, valor) is not None


def transporte(url, token, ca=None, *, empresa=1, limite=LIMITE):
    if type(empresa) is not int or not 1 <= empresa <= 999999999:
        raise ValueError('Empresa do agente invalida.')
    partes = urlsplit(url)
    if (partes.scheme != 'https' or not partes.hostname or partes.username is not None
            or partes.password is not None or partes.query or partes.fragment or not hex_valido(token, 64)):
        raise ValueError('Endereco HTTPS ou token de gravacao invalido.')
    cliente = build_opener(SemRedirecionar(), HTTPSHandler(context=ssl.create_default_context(cafile=ca)))

    def postar(acao, dados=None):
        if acao not in ('retirar', 'confirmar', 'conferir_cadastros', 'conferir_vendas',
                        'retirar_vendas', 'retirar_vendas_v2', 'etapa_previa_vendas', 'concluir_vendas'):
            raise ValueError('Acao fora do canal.')
        corpo = serializar(dados or {}).encode()
        if len(corpo) > limite:
            raise ValueError('Pedido acima do limite.')
        req = Request(f'{url}?acao={acao}&empresa={empresa}', data=corpo,
                      headers={'X-IVB-Producao-Token': token, 'Content-Type': 'application/json'})
        with cliente.open(req, timeout=2 if acao == 'etapa_previa_vendas' else 12) as resposta:
            raw = resposta.read(limite + 1)
            if len(raw) > limite:
                raise ValueError('Resposta acima do limite.')
            return json.loads(raw)

    return postar


def conferir_pedido(lado, pedido, empresa=1):
    campos = {'empresa', 'automatico', 'lote', 'fase', 'tentativa', 'plano', 'lado', 'passo'}
    if lado == 'principal':
        campos.add('prova_auxiliar')
    if (not isinstance(pedido, dict) or set(pedido) != campos
            or type(pedido['empresa']) is not int or pedido['empresa'] != empresa
            or pedido['automatico'] is not False
            or pedido['lado'] != lado or pedido['passo'] != PASSOS[lado]
            or pedido['fase'] not in FASES_COM_GRAVACAO
            or not hex_valido(pedido['lote'], 32) or not hex_valido(pedido['tentativa'], 32)
            or not hex_valido(pedido['plano'], 64)
            or (lado == 'principal' and not hex_valido(pedido['prova_auxiliar'], 64))):
        raise ValueError('Pedido fora do escopo manual da empresa do agente.')


class AgenteProducao:
    def __init__(self, lado, diario, postar, localizar_plano, executar_local, *, empresa=1):
        if lado not in PASSOS or type(empresa) is not int or not 1 <= empresa <= 999999999:
            raise ValueError('Lado ou empresa invalidos.')
        self.empresa = empresa
        self.lado, self.diario, self.postar = lado, diario, postar
        self.localizar_plano, self.executar_local = localizar_plano, executar_local
        with closing(self._abrir()) as con:
            con.execute('BEGIN IMMEDIATE')
            legado = con.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='entregas'").fetchone()
            con.execute('CREATE TABLE IF NOT EXISTS escopo (id INTEGER PRIMARY KEY CHECK (id=1), empresa INTEGER NOT NULL)')
            con.execute('INSERT OR IGNORE INTO escopo VALUES (1, ?)', (1 if legado else empresa,))
            if con.execute('SELECT empresa FROM escopo WHERE id=1').fetchone() != (empresa,):
                raise ValueError('O diario pertence a outra empresa.')
            con.execute("""CREATE TABLE IF NOT EXISTS entregas (
                lado TEXT NOT NULL,
                tentativa TEXT NOT NULL,
                recibo TEXT,
                enviado INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (lado, tentativa)
            )""")
            con.execute("""CREATE UNIQUE INDEX IF NOT EXISTS uma_entrega_local_ativa
                ON entregas (lado) WHERE enviado = 0""")
            con.commit()

    def _abrir(self):
        con = sqlite3.connect(self.diario, isolation_level=None, timeout=5)
        con.execute('PRAGMA synchronous = FULL')
        return con

    def processar_uma(self):
        with closing(self._abrir()) as con:
            pendente = con.execute('SELECT tentativa, recibo FROM entregas WHERE lado = ? AND enviado = 0',
                                   (self.lado,)).fetchone()
        if pendente is not None:
            if pendente[1] is None:
                raise RuntimeError('Execucao anterior sem comprovante; confira o banco, nao reexecute.')
            self._confirmar(json.loads(pendente[1]))
            return True
        pedido = self.postar('retirar')['pedido']
        if pedido is None:
            return False
        conferir_pedido(self.lado, pedido, self.empresa)
        with closing(self._abrir()) as con:
            try:
                con.execute('INSERT INTO entregas (lado, tentativa) VALUES (?, ?)', (self.lado, pedido['tentativa']))
            except sqlite3.IntegrityError as erro:
                raise RuntimeError('Tentativa duplicada ou outra execucao em aberto.') from erro
        recibo = {k: pedido[k] for k in ('lado', 'lote', 'tentativa', 'plano')}
        if self.empresa != 1:
            recibo['empresa'] = self.empresa
        try:
            plano = self.localizar_plano(pedido.copy())
            if not isinstance(plano, bytes) or hashlib.sha256(plano).hexdigest() != pedido['plano']:
                raise ValueError('Plano local nao confere com a aprovacao.')
            prova = self.executar_local(pedido.copy(), plano)
            if not hex_valido(prova, 64):
                raise ValueError('O executor nao confirmou o commit.')
        except Exception:
            recibo.update(situacao='inconclusivo', prova=None)
        else:
            recibo.update(situacao='confirmado', prova=prova)
        with closing(self._abrir()) as con:
            con.execute('UPDATE entregas SET recibo = ? WHERE lado = ? AND tentativa = ?',
                        (serializar(recibo), self.lado, pedido['tentativa']))
        self._confirmar(recibo)
        return True

    def _confirmar(self, recibo):
        if self.postar('confirmar', recibo).get('ok') is not True:
            raise RuntimeError('Servidor nao confirmou o recebimento do comprovante.')
        with closing(self._abrir()) as con:
            con.execute('UPDATE entregas SET enviado = 1 WHERE lado = ? AND tentativa = ?',
                        (self.lado, recibo['tentativa']))
