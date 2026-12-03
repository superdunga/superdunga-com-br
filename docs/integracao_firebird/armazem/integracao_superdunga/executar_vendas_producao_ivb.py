"""Coordinate one manual sales order through the restricted document executors."""

from contextlib import ExitStack, closing
from datetime import date, datetime, timedelta, timezone
import hashlib
import re
import sqlite3

from controle_lote_vendas_ivb import ler_json, salvar_json
from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import contratos_documentos, executor_documentos
from gerar_previa_cadastros_ivb import codigo_empresa
from planejar_vendas_producao_ivb import planejar_vendas, role_leitura_vendas
from plano_documentos_manual_ivb import dados_para_agente


class VendasAguardandoConferencia(RuntimeError):
    pass


def processar_pedido_vendas(postar, outbox, executar_pedido):
    """A lost HTTPS response replays the receipt, never the sale writes."""
    if not outbox.is_file():
        pedido = postar('retirar_vendas')['pedido']
        if pedido is None:
            return False
        if set(pedido) != {'id', 'fim', 'config', 'trocas'} or not re.fullmatch(
                r'[a-f0-9]{32}', pedido.get('id', '')):
            raise ValueError('Pedido de vendas invalido.')
        try:
            retorno = executar_pedido(pedido)
            resultado = {'situacao': 'concluido', 'integradas': retorno['integradas'],
                         'pendencias': retorno['pendencias']}
        except Exception:
            resultado = {'situacao': 'conferencia', 'integradas': 0, 'pendencias': []}
        salvar_json(outbox, {'id': pedido['id'], 'resultado': resultado})
    if postar('concluir_vendas', ler_json(outbox)).get('ok') is not True:
        raise RuntimeError('Servidor nao confirmou o recibo de vendas.')
    outbox.unlink()
    return True


def executor_da_fila_vendas(diario, *, mapa, mapa_vendas, conexoes, empresa=1, origem=1, destino=1):
    def executar_pedido(pedido):
        trocas = pedido['trocas']
        if not isinstance(trocas, list) or len(trocas) > 1:
            raise ValueError('Revisao fora do escopo.')
        escolhas = {}
        for troca in trocas:
            if (not isinstance(troca, dict) or set(troca) not in ({'origem', 'produto', 'codigo'},
                                                                {'origem', 'produto', 'codigo', 'quantidades_auxiliares'})
                    or type(troca['origem']) is not int or troca['origem'] < 1
                    or not all(isinstance(troca[k], str) and re.fullmatch(r'[0-9]{6}', troca[k])
                               for k in ('produto', 'codigo'))
                    or troca['produto'] == troca['codigo']):
                raise ValueError('Codigo de substituicao invalido.')
            escolhas[troca['origem']] = {troca['produto']: {'codigo': troca['codigo']}}
            if 'quantidades_auxiliares' in troca:
                qtd = troca['quantidades_auxiliares']
                if (not isinstance(qtd, dict) or not qtd or len(qtd) > 100 or not all(
                        re.fullmatch(r'[1-9][0-9]{0,8}', item) and isinstance(valor, str)
                        and re.fullmatch(r'[1-9][0-9]{0,8}', valor) for item, valor in qtd.items())):
                    raise ValueError('Quantidade do auxiliar invalida.')
                escolhas[troca['origem']][troca['produto']]['quantidades_auxiliares'] = qtd
        return integrar_vendas(diario, pedido['id'], date.fromisoformat(pedido['fim']), config=pedido['config'],
                               mapa=mapa, mapa_vendas=mapa_vendas, conexoes=conexoes, escolhas=escolhas,
                               empresa=empresa, origem=origem, destino=destino)

    return executar_pedido


def integrar_vendas(diario, pedido, fim, *, config, mapa, mapa_vendas, conexoes, escolhas=None,
                    empresa=1, origem=1, destino=1):
    """Process a trusted manual request with site-installed connection factories."""
    import fdb

    if config.get('IntegraAuto', 'N') != 'N' or set(conexoes) != {'principal', 'auxiliar'}:
        raise ValueError('Somente integracao manual de vendas com os dois bancos configurados.')
    empresa, origem, destino = map(codigo_empresa, (empresa, origem, destino))
    if type(fim) is not date or fim > datetime.now(timezone(timedelta(hours=-3))).date():
        raise ValueError('Data final de vendas invalida.')
    contratos = contratos_documentos(mapa, mapa_vendas)
    executar = {}
    with ExitStack() as pilha:
        cursores = {}
        for lado in ('principal', 'auxiliar'):
            c = conexoes[lado]
            usuario = c['usuario_leitura'].strip().upper()
            if usuario in ('SYSDBA', 'RDB$ADMIN', c['usuario_escrita'].strip().upper()):
                raise ValueError('A coleta exige conta de leitura exclusiva.')
            con = pilha.enter_context(closing(c['leitura']()))
            tp = bytes((fdb.isc_tpb_version3, fdb.isc_tpb_read, fdb.isc_tpb_concurrency, fdb.isc_tpb_nowait))
            con.begin(tpb=tp)
            pilha.callback(con.rollback)
            cur = pilha.enter_context(closing(con.cursor()))
            atual = cur.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
            if tuple(v.strip().upper() for v in atual) != (usuario, role_leitura_vendas(empresa)):
                raise ValueError('Conta ou role de leitura inesperada.')
            if identidade(cur, lado, c['caminho']) != c['identidade']:
                raise ValueError('Identidade Firebird divergente na leitura de vendas.')
            cursores[lado] = cur
            executar[lado] = executor_documentos(c['escrita'], lado, usuario=c['usuario_escrita'],
                                                  caminho=c['caminho'], identidade_esperada=c['identidade'],
                                                  contratos=contratos, empresa=empresa, origem=origem, destino=destino)
        plano = planejar_vendas(cursores['principal'], cursores['auxiliar'], mapa_vendas,
                                contratos, fim, config=config, escolhas=escolhas,
                                empresa=empresa, origem_firebird=origem, destino=destino)
    resultado = executar_vendas_manual(diario, pedido, plano, executar['auxiliar'], executar['principal'],
                                       empresa=empresa)
    return {**resultado, 'pendencias': plano['pendentes']}


def executar_vendas_manual(diario, pedido, plano, aplicar_auxiliar, marcar_principal, *, empresa=1):
    empresa = codigo_empresa(empresa)
    if (not isinstance(pedido, str) or not re.fullmatch(r'[a-f0-9]{32}', pedido)
            or plano.get('fase') != 'vendas_aptas' or plano.get('empresa') != empresa):
        raise ValueError('Pedido de vendas fora do escopo.')
    documentos = plano['documentos']
    if not isinstance(documentos, list) or len(documentos) > 100:
        raise ValueError('O executor aceita ate 100 vendas por pedido.')
    dados = dados_para_agente(plano, empresa=empresa)
    assinatura = hashlib.sha256(dados).hexdigest()
    base = {'empresa': empresa, 'fase': 'vendas_aptas'}
    with closing(sqlite3.connect(diario, isolation_level=None, timeout=5)) as con:
        con.execute('PRAGMA synchronous = FULL')
        con.execute("""CREATE TABLE IF NOT EXISTS vendas_manuais (
            pedido TEXT PRIMARY KEY, assinatura TEXT NOT NULL, etapa TEXT NOT NULL,
            quantidade INTEGER NOT NULL
        )""")
        con.execute("""CREATE UNIQUE INDEX IF NOT EXISTS uma_execucao_vendas
                       ON vendas_manuais ((1)) WHERE etapa <> 'concluido'""")
        con.execute('BEGIN IMMEDIATE')
        anterior = con.execute('SELECT assinatura, etapa, quantidade FROM vendas_manuais WHERE pedido=?',
                               (pedido,)).fetchone()
        if anterior:
            if anterior != (assinatura, 'concluido', len(documentos)):
                raise VendasAguardandoConferencia('Pedido alterado ou sem confirmacao nos dois bancos.')
            return {'integradas': anterior[2], 'repetido': True}
        try:
            con.execute('INSERT INTO vendas_manuais VALUES (?, ?, ?, ?)',
                        (pedido, assinatura, 'aplicando' if documentos else 'concluido', len(documentos)))
        except sqlite3.IntegrityError as erro:
            raise VendasAguardandoConferencia('Ha uma execucao em andamento ou aguardando conferencia.') from erro
        con.commit()
        if documentos:
            prova = aplicar_auxiliar({**base, 'lado': 'auxiliar'}, dados)
            if prova != assinatura:
                raise VendasAguardandoConferencia('Gravacao no auxiliar sem comprovante valido.')
            con.execute("UPDATE vendas_manuais SET etapa='auxiliar_confirmado' WHERE pedido=?", (pedido,))
            prova_origem = marcar_principal({**base, 'lado': 'principal', 'prova_auxiliar': prova}, dados)
            if prova_origem != assinatura:
                raise VendasAguardandoConferencia('Marcacao no principal sem comprovante valido.')
            con.execute("UPDATE vendas_manuais SET etapa='concluido' WHERE pedido=?", (pedido,))
    return {'integradas': len(documentos), 'repetido': False}
