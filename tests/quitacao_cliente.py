"""Cliente de ensaio executado exclusivamente no diretório descartável."""
import base64
import hashlib
import json
from pathlib import Path
import secrets
import sys
import time

import fdb
import requests
import leitura
from agente_quitacao import CANAL, CanalQuitacao

base = sys.argv[1]
raiz = Path(__file__).resolve().parent
banco = raiz/'SD_QUIT_ARM.fdb'
ca = str(raiz/'lab.crt')


def assinar(dados):
    print('ASSINAR '+base64.b64encode(dados).decode(), flush=True)
    return input().strip()


def conectar():
    return fdb.connect(database=str(banco), fb_library_name=str(raiz/'fbclient.dll'),
                       user='SYSDBA', no_db_triggers=True, charset='WIN1252')


def enviar(fase, registros, esperado):
    dados = json.dumps(registros, separators=(',', ':')).encode()
    msg = json.dumps(dict(canal=CANAL, empresa=1, acao='listar', ts=int(time.time()),
                          nonce=secrets.token_hex(16), fase=fase,
                          sha=hashlib.sha256(dados).hexdigest()), separators=(',', ':'))
    with requests.Session() as s:
        s.trust_env = False
        resp = s.post(base+'/incremental', data=dados, verify=ca, timeout=90,
                      allow_redirects=False, headers={'X-Lab':msg,'X-SD-Quitacao':assinar(msg.encode())})
        if resp.status_code != 200 or resp.json() != {'confirmados':esperado}:
            raise RuntimeError('Retorno divergente '+str(resp.status_code))


def executar():
    if not sys.flags.isolated or not banco.is_file() or banco.is_symlink() or banco.stat().st_nlink != 1:
        raise RuntimeError('Ambiente nao isolado')
    leitura.conectar = conectar
    canal = CanalQuitacao(base, assinar, ca)
    con = conectar()
    try:
        c = con.cursor()
        c.execute('SELECT MON$DATABASE_NAME, CURRENT_CONNECTION FROM MON$DATABASE')
        nome, _ = c.fetchone()
        if Path(nome).resolve() != banco:
            raise RuntimeError('Destino inesperado')
        print('Copia:', nome, flush=True)
        con.rollback()
        from quitacao_contadores_lab import instalar
        instalar(con, banco)
        for fase, tabelas, n in [('baixas', ['cr001','cr003','bnc001'],3),('taxa',['bnc001'],1)]:
            marcas = {}
            for t in tabelas:
                c.execute('SELECT MAX(REGSTAMP) FROM '+t)
                marcas[t] = c.fetchone()[0]
            con.rollback()
            if len(canal.executar(con,banco,6)) != n or canal.executar(con,banco,6):
                raise RuntimeError('Quantidade inesperada ou repeticao')
            lote = {}
            for t in tabelas:
                marca = marcas[t]
                valor = str(marca) if t != 'bnc001' else marca.strftime('%Y-%m-%d %H:%M:%S')
                r = leitura.app.test_client().get('/dados/'+t,query_string={'ultima_regstamp':valor,'empresa':1})
                if r.status_code != 200:
                    raise RuntimeError('Falha na leitura '+t)
                prefixo = 'SDT:' if fase=='taxa' else 'SDQ:'
                linhas = [x for x in r.get_json() if (x.get('HISTMOV') or '').startswith(prefixo)] if t=='bnc001' else [
                    x for x in r.get_json() if x['CRCONTADOR'] in (89441,89463,89467)]
                if len(linhas)!=n or not all(x['REGSTAMP']>str(marca) for x in linhas):
                    raise RuntimeError('REGSTAMP ou contagem divergente '+t)
                lote[t] = linhas
                print(t, 'REGSTAMP avancou:', len(linhas), flush=True)
            enviar(fase,lote,n)
            print('Confirmado:',fase,n,flush=True)
        if canal.solicitar('listar')['pendentes']:
            raise RuntimeError('Fila nao vazia')
        enviar('fim',{},0)
        print('OK: fila vazia, sem repeticao',flush=True)
    finally:
        con.close()


if __name__ == '__main__':
    executar()
