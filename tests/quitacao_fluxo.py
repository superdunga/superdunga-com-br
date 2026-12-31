"""Ponte temporária de homologação; não instala serviços nem usa DSN do LJ."""
import ast
from decimal import Decimal
import hashlib
import os
from pathlib import Path
from queue import Queue
import ssl
import subprocess
import zipfile
import requests
from werkzeug.wrappers import Response
from werkzeug.utils import send_file
from quitacao_https import iniciar, par_teste


def pacote(destino, arm, doc):
    fb = Path(os.environ['SD_FBCLIENT']).parent
    with zipfile.ZipFile(destino,'x',zipfile.ZIP_DEFLATED, compresslevel=1) as z:
        z.write(os.environ['SD_ARM_COPIA'],'SD_QUIT_ARM.fdb')
        for nome in ['agente_quitacao.py','quitacao_lj.py','completa_7dias.py']:
            z.write(arm/nome,nome)
        z.write(Path(__file__).with_name('quitacao_cliente.py'),'cliente.py')
        z.write(Path(__file__).with_name('quitacao_contadores_lab.py'),'quitacao_contadores_lab.py')
        fonte = (doc/'armazem/htdocs/firebird_teste.py').read_text(encoding='utf-8-sig')
        linhas = fonte.splitlines()
        fn, = [f for f in ast.parse(fonte).body if isinstance(f,ast.FunctionDef) and f.name=='conectar']
        linhas[fn.lineno-1:fn.end_lineno] = ['def conectar(): raise RuntimeError("Sem copia")']
        script = '\n'.join(linhas)
        assert 'ESTOQUE.FDB' not in script.upper() and 'fdb.connect(' not in script
        z.writestr('leitura.py',script.encode())
        for padrao in ['*.dll','*.dat','firebird.msg','plugins/engine13.dll','intl/*','tzdata/*','*License.txt']:
            for arq in fb.glob(padrao):
                if arq.is_file():
                    z.write(arq,arq.relative_to(fb))
        z.writestr('firebird.conf','Providers = Engine13\n')
        for dep in os.environ['PYTHONPATH'].split(os.pathsep):
            for arq in Path(dep).rglob('*'):
                if arq.is_file() and (arq.suffix in ('.py','.pem') or arq.name=='METADATA') and arq.relative_to(dep).parts[0]!='bin':
                    z.write(arq,arq.relative_to(dep))


def homologar(pasta, cmd, arm, doc, port, site, sql):
    sub = pasta/'consulta'
    sub.mkdir()
    arquivo = sub/'arm.zip'
    pacote(arquivo,arm,doc)
    publica = os.getenv('SD_QUIT_LAB_PUBLICA')
    if publica:
        host, origem = os.environ['SD_QUIT_LAB_IP'], os.environ['SD_QUIT_LAB_ORIGEM']
    else:
        host = origem = '127.0.0.1'
        publica, _ = par_teste(sub)
    if not __debug__:
        raise RuntimeError('As verificações de teste precisam estar ativas')
    fila = Queue()
    fases = ['pacote','baixas','taxa','fim']

    def receber(req,pedido):
        fase = pedido.get('fase')
        if not fases or fase != fases[0] or pedido.get('sha') != hashlib.sha256(req.get_data()).hexdigest():
            return Response(status=403)
        if (fase=='pacote') != (req.path=='/pacote'):
            return Response(status=403)
        fases.pop(0)
        print('Autenticado:',req.remote_addr,fase,flush=True)
        if fase=='pacote':
            return send_file(arquivo,req.environ,conditional=False)
        retorno = Queue()
        fila.put((fase,req.get_json(force=True),retorno))
        return Response(response='{"confirmados":%d}'%retorno.get(timeout=75),content_type='application/json')

    srv,crt = iniciar(pasta,cmd,consulta=(host,origem,publica,lambda *_: None),fluxo=receber)
    try:
        pin = hashlib.sha256(ssl.PEM_cert_to_DER_cert(crt.read_text())).hexdigest()
        base = f'https://{host}:{srv.server_port}'
        with arquivo.open('rb') as f:
            sha = hashlib.file_digest(f,'sha256').hexdigest()
        print(base,pin,sha,arquivo.stat().st_size,flush=True)
        if host=='127.0.0.1':
            processo = subprocess.Popen(['pwsh','-NoProfile','-File',str(Path(__file__).with_name('quitacao_rede.ps1')),
                                         base,pin,sha,str(sub/'teste.pem')])
        with requests.Session() as s:
            s.trust_env = False
            for etapa,n,tab in [('baixas',3,['cr001','cr003','bnc001']),('taxa',1,['bnc001']),('fim',0,[])]:
                if host=='127.0.0.1':
                    from time import sleep
                    while fila.empty() and processo.poll() is None:
                        sleep(.1)
                    if fila.empty():
                        raise RuntimeError('Cliente encerrado antes da confirmação')
                espera = 7200 if etapa == 'baixas' else 1200
                fase,lote,q = fila.get(timeout=espera if host!='127.0.0.1' else 100)
                try:
                    assert etapa==fase and list(lote)==tab and site('confirmar')==0
                    for t in tab:
                        dados = lote[t]
                        assert len(dados)==n
                        if t!='bnc001':
                            assert sorted(r['CRCONTADOR'] for r in dados)==[89441,89463,89467]
                        elif etapa=='taxa':
                            assert dados[0]['TIPOES']==147 and Decimal(str(dados[0]['VALORMOV']))==Decimal('0.40')
                        resp=s.post(f'http://127.0.0.1:{port}/tesouraria/receber_firebird.php',
                                    params={'empresa':1,'tabela':t},json=dados,timeout=20)
                        assert resp.json()['processados']==n
                        assert site('confirmar')==(n if t=='bnc001' else 0)
                        print('Incremental:',t,n,'processados',flush=True)
                    if fase=='fim':
                        sql.execute("SELECT CBCONTADOR,SUM(IF(TIPOMOV='C',VALORMOV,-VALORMOV)) FROM armazem_bnc001 WHERE HISTMOV LIKE 'SD_:%' GROUP BY CBCONTADOR")
                        saldos=dict(sql.fetchall())
                        assert saldos=={12:Decimal('46.49'),29:Decimal('5.27')}
                        print('Saldos do ensaio',saldos,flush=True)
                    print('Confirmados',etapa,n,flush=True)
                    q.put(n)
                except Exception:
                    q.put(-1)
                    raise
        if host=='127.0.0.1':
            assert processo.wait(timeout=30)==0
    finally:
        srv.shutdown()
        srv.server_close()
