"""Canal de homologação. Sem execução implícita, sem DSN ou chave de produção."""
import base64
import hashlib
import secrets
import subprocess
import time
from pathlib import Path
from urllib.parse import urlsplit

import requests
import fdb

from completa_7dias import serializar
from quitacao_lj import gravar, exigir

CANAL = 'quitacao-srvarm-homologacao-v1'
ROTA = '/modulos/tesouraria/quitacao_agente.php'


def assinar_windows(corpo, *, producao=False):
    # Mesmo provedor da janela de sete dias, mas sem acesso à chave daquela carga.
    cmd = r"""$ErrorActionPreference='Stop'
    $p = New-Object Security.Cryptography.CspParameters(24)
    $p.KeyContainerName = 'SuperDunga-Quitacao-Homologacao-E1'
    $p.Flags = [Security.Cryptography.CspProviderFlags]::UseExistingKey
    $rsa = [Security.Cryptography.RSACryptoServiceProvider]::new($p)
    try {
        if ($rsa.KeySize -lt 2048) {throw 'Chave inadequada'}
        $hash = [Convert]::FromBase64String([Console]::ReadLine())
        [Convert]::ToBase64String($rsa.SignHash($hash,'2.16.840.1.101.3.4.2.1'))
    } finally { $rsa.Dispose() }"""
    if producao:
        cmd = cmd.replace('SuperDunga-Quitacao-Homologacao-E1', 'SuperDunga-Quitacao-Producao-E1')
    digest = base64.b64encode(hashlib.sha256(corpo).digest())
    return subprocess.check_output(['powershell.exe','-NoProfile','-NonInteractive','-Command',cmd],
                                   input=digest+b'\n', creationflags=subprocess.CREATE_NO_WINDOW,
                                   timeout=20).decode('ascii').strip()


class CanalQuitacao:
    canal = CANAL
    def __init__(self, base, assinar=assinar_windows, ca=True):
        destino = urlsplit(base)
        exigir(destino.scheme == 'https' and destino.hostname
               and destino.username is None and destino.password is None and not destino.path
               and not destino.query and not destino.fragment
               and (ca is True or isinstance(ca, str) and ca), 'Canal de laboratório inválido')
        self.url = base + ROTA
        self.assinar = assinar
        self.ca = ca

    def solicitar(self, acao, **campos):
        nonce = secrets.token_hex(16)
        corpo = serializar(dict(campos, canal=self.canal, empresa=1, ts=int(time.time()),
                                nonce=nonce, acao=acao))
        with requests.Session() as sessao:
            sessao.trust_env = False
            resposta = sessao.post(self.url, data=corpo, allow_redirects=False, verify=self.ca,
                                    timeout=(8, 30), headers={'Content-Type': 'application/json',
                                    'X-SD-Quitacao': self.assinar(corpo)})
        if resposta.status_code != 200:
            raise RuntimeError(f'Quitação {acao}: HTTP {resposta.status_code}')
        dados = resposta.json()
        exigir(dados.get('nonce') == nonce and dados.get('canal') == self.canal,
               'Resposta não corresponde à solicitação')
        return dados

    def retirar(self, tipo, id):
        item = self.solicitar('retirar', tipo=tipo, id=id)['item']
        exigir(item['tipo'] == tipo and int(item['id']) == id, 'Operação divergente')
        return item

    def _entregar_recibos(self, con):
        # Não manter transação Firebird enquanto aguarda a rede.
        try:
            c=con.cursor()
            c.execute("""SELECT ORDEM,RECIBO FROM SD_QUIT_RECIBOS
                WHERE EMPRESA=1 AND ENTREGUE IS NULL ORDER BY CRIADO,ORDEM""")
            pendentes=c.fetchall()
        finally:
            if con.main_transaction.active:
                con.rollback()
        for ordem,recibo in pendentes:
            resposta=self.solicitar('gravado',tipo='estorno',id=ordem,recibo=recibo)
            exigir(resposta.get('recibo')==recibo,'Comprovante não confirmado')
            try:
                c.execute("""UPDATE SD_QUIT_RECIBOS SET ENTREGUE=CURRENT_TIMESTAMP
                    WHERE EMPRESA=1 AND ORDEM=? AND RECIBO=? AND ENTREGUE IS NULL""",(ordem,recibo))
                con.commit()
            except Exception:
                if con.main_transaction.active:
                    con.rollback()
                raise

    def executar(self, con, arquivo, usuario):
        # Não repetir retiradas incertas. Só a incremental confirma a gravação.
        caminho = Path(arquivo).resolve()
        exigir(caminho.name.startswith('SD_QUIT_') and caminho.suffix.lower()=='.fdb'
               and usuario > 0 and not con.main_transaction.active, 'Ambiente inválido')
        try:
            cursor = con.cursor()
            cursor.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
            exigir(Path(cursor.fetchone()[0]).resolve() == caminho, 'Banco de laboratório divergente')
            cursor.execute("SELECT 1 FROM RDB$RELATIONS WHERE RDB$RELATION_NAME='SD_QUIT_RECIBOS'")
            instalado=cursor.fetchone() is not None
        finally:
            if con.main_transaction.active:
                con.rollback()
        return self._processar(con,arquivo,usuario,instalado,gravar)

    def _processar(self, con, arquivo, usuario, instalado, gravador, limite=None):
        resultados = []
        if instalado:
            self._entregar_recibos(con)
        for ref in self.solicitar('listar')['pendentes']:
            if limite is not None and time.monotonic()>=limite:
                break
            if ref['tipo']=='estorno':
                exigir(instalado,'Instale os comprovantes na cópia de homologação antes de retirar estornos')
            item = self.retirar(**ref)
            try:
                resultados.append(gravador(con, arquivo, item, usuario))
            except (ValueError, fdb.DatabaseError) as erro:
                # Nunca interpretar perda de conexão ou falha de commit como rollback.
                if con.main_transaction.active:
                    raise
                if isinstance(erro, ValueError):
                    motivo = 'VALIDACAO_LJ'
                elif any(code in erro.args for code in (335544345,335544336,335544451)):
                    motivo = 'RESERVA_LJ'
                elif 335544665 in erro.args:
                    motivo = 'DUPLICIDADE_LJ'
                else:
                    raise
                self.solicitar('conflito', motivo=motivo, **ref)
                continue
            if item['tipo']=='estorno':
                self._entregar_recibos(con)
        return resultados
