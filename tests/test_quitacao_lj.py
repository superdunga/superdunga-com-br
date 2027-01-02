"""Ensaio Windows. SD_ARM_COPIA deve apontar para a cópia offline do Armazém."""
import json
import ssl
import hashlib
from threading import Event
import os
import runpy
import shutil
import subprocess
import sys
import tempfile
import time
import secrets
from pathlib import Path
from datetime import date, timedelta
from decimal import Decimal
from unittest.mock import patch

import fdb
import pymysql
import requests

ROOT = Path(__file__).resolve().parents[1]
DOC = ROOT/'docs/integracao_firebird'
ARM = DOC/'armazem/integracao_superdunga'
sys.path.insert(0, str(ARM))
from quitacao_lj import gravar
from test_mariadb_janela import porta, aguardar, par_teste
from agente_quitacao import CANAL, CanalQuitacao
from quitacao_https import iniciar


def consulta_isolada(pasta, cmd, ids):
    (pasta/'consulta').mkdir()
    remoto = os.environ.get('SD_QUIT_LAB_PUBLICA')
    if remoto:
        host, origem = os.environ['SD_QUIT_LAB_IP'], os.environ['SD_QUIT_LAB_ORIGEM']
        publica = remoto
    else:
        host = origem = '127.0.0.1'
        publica, assinar = par_teste(pasta/'consulta')
    recebido = Event()
    esperado = [dict(tipo='baixa',id=i) for i in ids]

    def conferir(status, pedido, body):
        if status == 200 and json.loads(body) == dict(nonce=pedido['nonce'],canal=CANAL,pendentes=esperado):
            recebido.set()

    srv, crt = iniciar(pasta, cmd, consulta=(host, origem, publica, conferir))
    try:
        base = f'https://{host}:{srv.server_port}'
        if remoto:
            der = ssl.PEM_cert_to_DER_cert(crt.read_text())
            print(base, 'SHA256', hashlib.sha256(der).hexdigest(), flush=True)
            if not recebido.wait(600):
                raise TimeoutError('Sem consulta válida do SRVARM')
        else:
            cliente = CanalQuitacao(base, assinar, str(crt))
            try:
                cliente.solicitar('retirar', tipo='baixa', id=ids[0])
                raise AssertionError('Retirada indevida')
            except RuntimeError as erro:
                assert 'HTTP 403' in str(erro)
            assert cliente.solicitar('listar')['pendentes'] == esperado
            assert recebido.is_set()
        print('OK: consulta restrita', origem, len(esperado), 'pendentes', flush=True)
    finally:
        srv.shutdown()
        srv.server_close()


def ensaio(pasta):
    banco = pasta/'SD_QUIT_TESTE.fdb'
    shutil.copyfile(os.environ['SD_ARM_COPIA'], banco)

    def conectar():
        return fdb.connect(database=str(banco), user='SYSDBA', no_db_triggers=True,
                           charset='WIN1252', fb_library_name=os.environ['SD_FBCLIENT'])

    db = pymysql.connect(host='127.0.0.1', port=33791, user='root', autocommit=True)
    sql = db.cursor()
    nome = 'teste_quitacao_'+os.urandom(6).hex()
    sql.execute('CREATE DATABASE '+nome+' CHARACTER SET utf8mb4')
    sql.execute('USE '+nome)
    web = https = None
    try:
        def ddl(arquivo):
            for parte in (ROOT/arquivo).read_text(encoding='utf-8-sig').split(';'):
                if parte.strip():
                    sql.execute(parte)

        base = (ARM/'test_mariadb_janela.py').read_text()
        sql.execute(base[base.index('CREATE TABLE armazem_cr001'):].split(';')[0])
        ddl(DOC/'cr001/ampliar_cr001.sql')
        ddl(DOC/'cr003/armazem_cr003.sql')
        ddl('scripts/quitacao_recebiveis.sql')
        sql.execute('CREATE TABLE empresas (id INT PRIMARY KEY)')
        sql.execute('INSERT INTO empresas VALUES (1)')
        sql.execute("UPDATE armazem_quitacao_agenda SET ativa='S'")
        sql.execute("""CREATE TABLE armazem_bnc001 (EMPRESA INT,MOVCONTADOR INT,DTMOV DATETIME,
            NUMDOC VARCHAR(40),TIPOMOV CHAR(1),PAGTOEM VARCHAR(5),CBCONTADOR INT,TIPOES INT,
            CLICONTADOR INT,FCONTADOR INT,HISTMOV VARCHAR(250),VALORMOV DECIMAL(19,8),
            TIPODOCORIGEM VARCHAR(20),NUMDOCORIGEM VARCHAR(50),CLASSIFICACAO INT,NUMCONTROLE INT,
            REGSTAMP DATETIME,USERBNCLANC INT,NUMPARC INT,CONTRAPARTIDA CHAR(1),ORIGEMCPART INT,
            USERBNCALT INT,DTALT DATETIME,DTLANC DATETIME,DTPROCESSADO DATETIME,CMCONTADOR INT,
            CNPJADM VARCHAR(25),deletado CHAR(1),PRIMARY KEY(EMPRESA,MOVCONTADOR))""")
        sql.execute("""CREATE TABLE armazem_conciliacao_recebimentos (id INT PRIMARY KEY,empresa_id INT,
            origem VARCHAR(64),CMCONTADOR INT,CRCONTADOR INT,data_prevista DATE,data_recebimento DATE,
            status VARCHAR(30),valor_bruto DECIMAL(14,2),valor_desconto DECIMAL(14,2),
            valor_liquido DECIMAL(14,2),containterm INT,contabaixa INT)""")
        sql.execute("""CREATE TABLE armazem_conciliacao_config_contas (empresa_id INT, origem VARCHAR(64)
            COLLATE utf8mb4_unicode_ci, CMCONTADOR INT, containterm INT, contabaixa INT, versao INT)""")
        sql.execute("INSERT INTO armazem_conciliacao_config_contas VALUES (1,'CIELO_API_OUTROS',14,12,29,1)")
        sql.execute("CREATE TABLE armazem_bnc002 (EMPRESA INT,CBCONTADOR INT,CONTABLOQUEADA CHAR(1),excluido_firebird CHAR(1))")
        sql.execute("INSERT INTO armazem_bnc002 VALUES (1,12,'N','N'),(1,29,'N','N')")
        sql.execute("CREATE TABLE conciliacao_recebimentos_desvinculos_firebird (empresa_id INT,crcontador INT,status VARCHAR(30))")

        receptor = pasta/'modulos/tesouraria'
        receptor.mkdir(parents=True)
        shutil.copyfile(ROOT/'modulos/tesouraria/receber_firebird.php',receptor/'receber_firebird.php')
        (pasta/'config').mkdir()
        shutil.copyfile(ROOT/'config/quitacao_espelho.php',pasta/'config/quitacao_espelho.php')
        shutil.copyfile(ROOT/'modulos/tesouraria/quitacao_agente.php',receptor/'quitacao_agente.php')
        for arquivo in ('quitacao_agenda.php','quitacao_confirmar.php','quitacao_revisao.php','quitacao_estorno.php','quitacao_recebiveis.php','modulos.php'):
            shutil.copyfile(ROOT/'config'/arquivo,pasta/'config'/arquivo)
        (pasta/'config/conexao.php').write_text(
            "<?php $pdo_master=new PDO('mysql:host=127.0.0.1;port=33791;dbname="+nome+
            ";charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);")
        php = Path(os.environ['SD_PHP'])
        cmd = [php,'-n','-d','extension_dir='+str(php.parent/'ext'),'-d','extension=php_pdo_mysql.dll']
        if os.getenv('SD_TESTE_TRANSFERENCIAS')=='1':
            cmd+=['-d','extension=php_mbstring.dll']
        port = porta()
        piloto=os.getenv('SD_QUIT_PILOTO')=='1'
        if piloto:
            rota=receptor/'receber_firebird.php'
            rota.write_text(rota.read_text(encoding='utf8').replace('etelema_superdunga',nome),encoding='utf8')
        web = subprocess.Popen(cmd+['-S',f'127.0.0.1:{port}','-t',str(pasta/'modulos')],cwd=pasta,stderr=subprocess.DEVNULL,
                               env=dict(os.environ,SD_QUIT_AMBIENTE='isolado' if piloto else 'homologacao'))
        aguardar(web,port)
        https,canal = iniciar(pasta,cmd)
        api = runpy.run_path(str(DOC/'armazem/htdocs/firebird_teste.py'))
        api['dados_cr001'].__globals__['conectar'] = conectar
        client = api['app'].test_client()
        http = requests.Session()
        http.trust_env = False

        def site(*args):
            return json.loads(subprocess.check_output(cmd+[ROOT/'tests/quitacao_lj.php',*map(str,args)],
                cwd=pasta,env=dict(os.environ,SD_TESTE_BANCO=nome)))

        def entregar(tabela,dados,**params):
            retorno=http.post(f'http://127.0.0.1:{port}/tesouraria/receber_firebird.php',
                              params={'empresa':1,'tabela':tabela,**params},json=dados,timeout=30)
            assert retorno.json().get('processados')==len(dados), retorno.text[:180]

        def incremental(tabela, marcador, ids=None):
            if tabela=='bnc001':
                marcador=marcador.strftime('%Y-%m-%d %H:%M:%S')
            resposta=client.get('/dados/'+tabela,query_string={'ultima_regstamp':str(marcador),'empresa':1})
            assert resposta.status_code==200, resposta.data[:220]
            dados=resposta.get_json()
            if ids:
                dados=[r for r in dados if r['CRCONTADOR'] in ids]
            entregar(tabela,dados)
            return dados

        con=conectar()
        try:
            assert banco.parent==pasta and banco.name=='SD_QUIT_TESTE.fdb'
            from quitacao_contadores_lab import instalar
            instalar(con, banco)
            con.execute_immediate((ARM/'quitacao_recibos_lab.sql').read_text())
            con.commit()
            c=con.cursor()
            if piloto:
                # Somente no arquivo descartável: um cartão de outra origem e um PIX direto.
                c.execute("UPDATE CR001 SET CMCONTADOR=6 WHERE EMPRESA=1 AND CRCONTADOR=89463")
                c.execute("UPDATE CR001 SET CMCONTADOR=7 WHERE EMPRESA=1 AND CRCONTADOR=89467")
                if os.getenv('SD_PIX_DUP')=='1':
                    c.execute("""UPDATE CR001 SET CMCONTADOR=7,VLRPARCELA=14.03,VLRRESTANTE=14.03,
                        DTVENC='2026-12-24' WHERE EMPRESA=1 AND CRCONTADOR IN (89441,89463)""")
                    sql.execute("INSERT INTO armazem_conciliacao_config_contas VALUES (1,'CIELO_API_OUTROS',7,12,29,1)")
                con.commit()
                sql.execute("""INSERT INTO armazem_conciliacao_config_contas VALUES
                    (1,'SIPAG_POS_OUTROS',6,12,18,1),(1,'PAGSEGURO_PIX',7,NULL,15,1)""")
                sql.execute("INSERT INTO armazem_bnc002 VALUES (1,15,'N','N'),(1,18,'N','N')")
            marcas={}
            for tabela in ('cr001','bnc001','cr003'):
                c.execute('SELECT MAX(REGSTAMP) FROM '+tabela)
                marcas[tabela]=c.fetchone()[0]
            c.execute("""SELECT CRCONTADOR,REGSTAMP FROM CR001 WHERE EMPRESA=1
                         AND CRCONTADOR IN (89441,89463,89467)""")
            inicio=min(x[1] for x in c.fetchall())
            con.rollback()
            originais=incremental('cr001',inicio,{89441,89463,89467})
            assert len(originais)==3
            ids=[]
            for r in sorted(originais,key=lambda x:x['CRCONTADOR']):
                cr=r['CRCONTADOR']
                rid=int(r['CHAVEINTEGRACAO'])
                valor=Decimal(r['VLRPARCELA'])
                taxa=Decimal('0.20') if cr!=89467 else Decimal('0.00')
                inter=12 if taxa else None
                sql.execute("""INSERT INTO armazem_conciliacao_recebimentos VALUES
                    (%s,1,'CIELO_API_OUTROS',14,%s,%s,NULL,'APROVADA',%s,%s,%s,%s,29)""",
                    (rid,cr,r['DTVENC'][:10],valor,taxa,valor-taxa,inter))
                sql.execute("UPDATE armazem_cr001 SET recebimento_id=%s,enviado_firebird='S' WHERE CRCONTADOR=%s",(rid,cr))
                if os.getenv('SD_QUIT_PILOTO')!='1':
                    ids.append(site('preparar',rid))

            if piloto:
                sql.execute("""UPDATE armazem_conciliacao_recebimentos SET origem='SIPAG_POS_OUTROS',
                    CMCONTADOR=6,contabaixa=18,status='Transação Processada' WHERE CRCONTADOR=89463""")
                sql.execute("""UPDATE armazem_conciliacao_recebimentos SET origem='PAGSEGURO_PIX',
                    CMCONTADOR=7,contabaixa=15,status='LIQUIDADA' WHERE CRCONTADOR=89467""")
                from quitacao_piloto import testar
                if os.getenv('SD_PIX_DUP')=='1':
                    sql.execute("""UPDATE armazem_conciliacao_recebimentos SET origem='CIELO_API_OUTROS',
                        CMCONTADOR=7,contabaixa=29,status='APROVADA' WHERE CRCONTADOR IN (89441,89463)""")
                https.shutdown()
                testar(pasta,cmd,sql,nome,ddl,con,banco,incremental,marcas,entregar)
                return

            def enviar(req, assinar=True):
                corpo=json.dumps(req).encode()
                assinatura=canal.assinar(corpo) if assinar else ''
                return http.post(canal.url,data=corpo,headers={'X-SD-Quitacao':assinatura},
                                 verify=canal.ca,timeout=20).status_code

            pedido=dict(canal=CANAL,empresa=1,acao='retirar',id=ids[0],tipo='baixa',
                        nonce=secrets.token_hex(16),ts=int(time.time()))
            assert enviar(pedido,False)==403
            outra = pasta/'outra'
            outra.mkdir()
            _, assinar_outra = par_teste(outra)
            corpo = json.dumps(pedido).encode()
            assert http.post(canal.url,data=corpo,headers={'X-SD-Quitacao':assinar_outra(corpo)},
                             verify=canal.ca,timeout=20).status_code==403
            try:
                http.post(canal.url,data=corpo,verify=True,timeout=20)
                raise AssertionError('Certificado não confiável aceito')
            except requests.exceptions.SSLError:
                pass
            try:
                canal.executar(con,pasta/'SD_QUIT_OUTRO.fdb',6)
                raise AssertionError('Banco errado aceito')
            except ValueError as erro:
                assert 'divergente' in str(erro)
            assert enviar(dict(pedido,empresa=4))==400
            assert enviar(dict(pedido,ts=pedido['ts']-180))==400
            assert http.post(canal.url,data=b'{}',headers={'X-SD-Quitacao':canal.assinar(json.dumps(pedido).encode())},
                             verify=canal.ca,timeout=20).status_code==403
            sql.execute("UPDATE armazem_quitacao_agenda SET ativa='N'")
            assert enviar(pedido)==409
            sql.execute("UPDATE armazem_quitacao_agenda SET ativa='S'")
            assert enviar(pedido)==409
            assert canal.solicitar('listar')['pendentes']==[dict(tipo='baixa',id=i) for i in ids]
            print('OK: HTTPS, assinatura, adulteração, empresa, validade, pausa e replay')
            if os.environ.get('SD_QUIT_FLUXO') == '1':
                from quitacao_fluxo import homologar
                homologar(pasta, cmd, ARM, DOC, port, site, sql)
                return
            consulta_isolada(pasta, cmd, ids)
            if os.environ.get('SD_QUIT_LAB_PUBLICA'):
                return
            if os.environ.get('SD_QUIT_CONFLITO')=='1':
                outra_con=conectar()
                try:
                    outra_con.cursor().execute("UPDATE CR001 SET STATUS=STATUS WHERE EMPRESA=1 AND CRCONTADOR=89441")
                    assert len(canal.executar(con,banco,6))==2
                finally:
                    outra_con.rollback()
                    outra_con.close()
                pendentes=[p for p in site('pendencias') if p['estado']=='CONFLITO']
                assert len(pendentes)==1 and pendentes[0]['estado']=='CONFLITO'
                assert json.loads(pendentes[0]['detalhe'])['motivo']=='RESERVA_LJ'
                assert canal.solicitar('listar')['pendentes']==[]
                assert site('confirmar')==0 and site('proteger',89441)
                assert canal.executar(con,banco,6)==[]
                assert canal.solicitar('listar')['pendentes']==[]
                print('OK: conflito real comunicado, sem repeticao, independentes liberados')
                return
            itens=[canal.retirar('baixa',ids[0])]
            if os.getenv('SD_QUIT_DISPUTA') == '1':
                from quitacao_concorrencia import testar, testar_vinculo, testar_agente_primeiro, testar_reservas
                testar_reservas(conectar,banco)
                testar(conectar,con,banco,itens[0])
            assert enviar(dict(pedido,nonce=secrets.token_hex(16)))==409

            def rejeitar(item):
                try:
                    gravar(con,banco,item,6)
                except ValueError:
                    return
                raise AssertionError('Não bloqueou')
            rejeitar(dict(itens[0],regstamp='2001-01-01 00:00:00'))
            rejeitar(dict(itens[0],data_prevista=str(date.today()+timedelta(days=1))))
            executar = fdb.Cursor.execute
            def interromper(cursor, comando, *args, **kwargs):
                if comando.startswith('INSERT INTO BNC001'):
                    raise RuntimeError('falha simulada')
                return executar(cursor,comando,*args,**kwargs)
            with patch.object(fdb.Cursor,'execute',interromper):
                try:
                    gravar(con,banco,itens[0],6)
                except RuntimeError as erro:
                    assert str(erro)=='falha simulada'
                else:
                    raise AssertionError('Falha não injetada')
            c.execute("""SELECT STATUS,REGSTAMP FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=89441
                AND NOT EXISTS (SELECT 1 FROM CR003 WHERE EMPRESA=1 AND CRCONTADOR=89441)""")
            status,stamp=c.fetchone()
            assert status=='AB' and stamp.strftime('%Y-%m-%d %H:%M:%S.%f')==itens[0]['regstamp']
            con.rollback()
            print('OK: rollback CR001, REGSTAMP e CR003')
            if os.getenv('SD_QUIT_DISPUTA')=='1':
                testar_agente_primeiro(conectar,con,banco,itens[0])
            else:
                gravar(con,banco,itens[0],6)
            rejeitar(itens[0])
            assert len(canal.executar(con,banco,6))==2
            assert canal.executar(con,banco,6)==[]
            assert site('confirmar')==0
            antigos={}
            for tab in ('cr001','cr003','bnc001'):
                dados=incremental(tab,marcas[tab])
                chave='MOVCONTADOR' if tab=='bnc001' else 'CRCONTADOR'
                novos=[r for r in dados if (r.get('HISTMOV') or '').startswith('SDQ:')] if tab=='bnc001' else [
                    r for r in dados if r[chave] in (89441,89463,89467)]
                assert len(novos)==3
                antigos[tab]=novos
                assert all(r['REGSTAMP']>str(marcas[tab]) for r in novos)
                print(tab, 'REGSTAMP avançou:',len(novos))
                assert site('confirmar')==(3 if tab=='bnc001' else 0)
            assert canal.solicitar('listar')['pendentes']==[dict(tipo='taxa',id=1)]
            taxa=canal.retirar('taxa',1)
            assert Decimal(taxa['valor'])==Decimal('0.40') and len(taxa['itens'])==2
            rejeitar(dict(taxa,valor='0.41'))
            if os.getenv('SD_QUIT_DISPUTA')=='1':
                testar_vinculo(conectar,con,banco,taxa)
            gravar(con,banco,taxa,6)
            rejeitar(taxa)
            assert site('confirmar')==0
            movimentos=incremental('bnc001',marcas['bnc001'])
            assert len([m for m in movimentos if m['TIPOES']==147 and m['REGSTAMP']>str(marcas['bnc001'])])==1
            assert site('confirmar')==1 and site('confirmar')==0
            sql.execute("SELECT CBCONTADOR,SUM(IF(TIPOMOV='C',VALORMOV,-VALORMOV)) FROM armazem_bnc001 WHERE HISTMOV LIKE 'SD_:%' GROUP BY CBCONTADOR")
            assert dict(sql.fetchall())=={12:Decimal('46.49'),29:Decimal('5.27')}
            print('OK: três baixas, uma taxa, retorno parcial, reenvio e confirmação')
            assert site('pendencias')==[] and site('proteger',89441)
            if os.getenv('SD_QUIT_ESTORNO'):
                os.environ['SD_QUIT_AMBIENTE']='homologacao'
                if os.environ['SD_QUIT_ESTORNO']=='divergencia':
                    site('estornar',1)
                    site('estornar',3)
                    sql.execute("UPDATE armazem_conciliacao_recebimentos SET valor_desconto=0.11 WHERE CRCONTADOR=89441")
                    assert enviar(dict(pedido,acao='retirar',tipo='estorno',id=1,nonce=secrets.token_hex(16)))==409
                    assert canal.solicitar('listar')['pendentes']==[dict(tipo='estorno',id=3)]
                    assert site('proteger',89441)
                    print('OK: estorno divergente bloqueado, outro pedido disponível')
                    return
                antigos['bnc001']=[m for m in movimentos if (m['HISTMOV'] or '').startswith(('SDQ:','SDT:'))]
                for i,cr in enumerate((89441,89463,89467),1):
                    pedido=site('estornar',i)
                    assert int(pedido['CRCONTADOR'])==cr
                    assert canal.solicitar('listar')['pendentes']==[dict(tipo='estorno',id=i)]
                    if os.getenv('SD_QUIT_ESTORNO')=='rede':
                        original=canal.solicitar
                        def interromper_aviso(acao,**args):
                            if acao!='gravado':
                                return original(acao,**args)
                            if i!=1:
                                original(acao,**args)
                            raise requests.Timeout('queda controlada')
                        with patch.object(canal,'solicitar',interromper_aviso):
                            try:
                                canal.executar(con,banco,6)
                                raise AssertionError('Não simulou queda')
                            except requests.Timeout as e:
                                assert str(e)=='queda controlada'
                        con.close()
                        con=conectar()
                        c=con.cursor()
                        c.execute("SELECT RECIBO FROM SD_QUIT_RECIBOS WHERE ORDEM=? AND ENTREGUE IS NULL",(i,))
                        recibo=c.fetchone()[0]
                        c.execute("SELECT STATUS FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=?",(cr,))
                        assert c.fetchone()[0].strip()=='AB'
                        con.rollback()
                        sql.execute("SELECT estado FROM armazem_quitacao_recebimentos WHERE id=%s",(i,))
                        assert sql.fetchone()==(('ESTORNO_ENVIANDO' if i==1 else 'ESTORNO_RETORNO'),)
                        canal=CanalQuitacao(canal.url.split('/modulos/')[0],canal.assinar,canal.ca)
                        try:
                            canal.solicitar('gravado',tipo='estorno',id=i,recibo='0'*32)
                            raise AssertionError('Aceitou comprovante inválido')
                        except RuntimeError as erro:
                            assert '409' in str(erro)
                        with patch('agente_quitacao.gravar',side_effect=AssertionError('Repetiu operação')):
                            assert canal.executar(con,banco,6)==[]
                        sql.execute("SELECT COUNT(*) FROM armazem_quitacao_eventos WHERE quitacao_id=%s AND tipo='ESTORNO_RETORNO'",(i,))
                        assert sql.fetchone()==(1,)
                        c.execute("SELECT COUNT(*) FROM SD_QUIT_RECIBOS WHERE ORDEM=? AND ENTREGUE IS NOT NULL",(i,))
                        assert c.fetchone()==(1,)
                        con.rollback()
                        print('OK: recuperação sem nova escrita financeira',cr)
                    elif i==1:
                        ordem=canal.retirar('estorno',i)
                        if os.getenv('SD_QUIT_DISPUTA')=='1':
                            testar_vinculo(conectar,con,banco,ordem)
                        def falha(cur,query,*args,**kwargs):
                            if query.startswith('UPDATE CR001 SET'): raise RuntimeError('interrupcao')
                            return executar(cur,query,*args,**kwargs)
                        with patch.object(fdb.Cursor,'execute',falha):
                            try:
                                gravar(con,banco,ordem,6)
                                assert False
                            except RuntimeError as e:
                                assert str(e)=='interrupcao'
                        gravar(con,banco,ordem,6)
                        rejeitar(ordem)
                        canal.solicitar('gravado',tipo='estorno',id=i,recibo=ordem['recibo'])
                    else:
                        assert len(canal.executar(con,banco,6))==1
                    assert canal.executar(con,banco,6)==[]
                    assert site('confirmar')==0 and site('proteger',cr)
                    incremental('cr001',marcas['cr001'],[cr])
                    if i==1:
                        assert site('confirmar')==0 and site('proteger',cr)
                    incremental('bnc001',marcas['bnc001'])
                    assert site('confirmar')==0 and not site('proteger',cr)
                    sql.execute("SELECT estado FROM armazem_quitacao_recebimentos WHERE id=%s",(i,))
                    assert sql.fetchone()==('ESTORNADA_SD',)
                    if os.getenv('SD_QUIT_ESTORNO')=='rede':
                        assert canal.solicitar('gravado',tipo='estorno',id=i,recibo=recibo)['recibo']==recibo
                    c.execute("SELECT VALORMOV FROM BNC001 WHERE HISTMOV='SDT:1'")
                    valor=c.fetchone()
                    con.rollback()
                    assert valor==((Decimal('0.40')-Decimal(pedido['taxa']),) if i==1 else None)
                    print('OK estorno',cr,'taxa restante',valor)
                    if i==1 and os.getenv('SD_QUIT_ESTORNO')=='atraso':
                        sql.execute("SELECT REGSTAMP FROM armazem_bnc001 WHERE HISTMOV='SDT:1'")
                        marca=str(sql.fetchone()[0])
                        antiga=next(x for x in antigos['bnc001'] if x['HISTMOV']=='SDT:1')
                        entregar('bnc001',[dict(antiga,REGSTAMP=marca)])
                        sql.execute("SELECT VALORMOV FROM armazem_bnc001 WHERE HISTMOV='SDT:1'")
                        assert sql.fetchone()==valor
                        print('OK: taxa preservada no empate de REGSTAMP')
                if os.getenv('SD_QUIT_ESTORNO')=='atraso':
                    def conferir():
                        sql.execute("SELECT COUNT(*) FROM armazem_cr001 WHERE CRCONTADOR IN (89441,89463,89467) AND STATUS='AB'")
                        ab=sql.fetchone()[0]
                        sql.execute("SELECT COUNT(*) FROM armazem_cr003 WHERE OBSBAIXA LIKE 'SDQ:%' AND excluido_firebird='N'")
                        qt=sql.fetchone()[0]
                        sql.execute("SELECT COUNT(*) FROM armazem_bnc001 WHERE HISTMOV='LJ TESTE' AND COALESCE(deletado,'N')='N'")
                        return ab,qt,sql.fetchone()[0]
                    for tab,dados in antigos.items():
                        entregar(tab,dados)
                    entregar('cr003_ativos',[x['QTCRCONTADOR'] for x in antigos['cr003']],
                             inicio='2026-12-24',fim='2026-12-25',confirmar_snapshot=1)
                    antes=conferir()
                    for proc,tab,pk in [('ST_QTCRLANC','cr003','QTCRCONTADOR'),
                                        ('ST_MOVBANCARIO','bnc001','MOVCONTADOR')]:
                        c.execute('EXECUTE PROCEDURE '+proc+'(1)')
                        assert c.fetchone()[0]+1 > max(x[pk] for x in antigos[tab])
                    # Simular também um escritor legado que força uma chave já excluída.
                    qt=min(x['QTCRCONTADOR'] for x in antigos['cr003'])
                    mov=min(x['MOVCONTADOR'] for x in antigos['bnc001'])
                    c.execute("""INSERT INTO CR003 (EMPRESA,QTCRCONTADOR,CRCONTADOR,DTREC,DTBAIXA,VLRRECEBIDO,
                      CONTACAIXA,BAIXADOAPRAZO,USERBAIXA,TIPODOC,NUMDOC,OBSBAIXA,JUROS,DESCONTO,EMPDESTINO)
                      VALUES (1,?,89467,CURRENT_DATE,CURRENT_TIMESTAMP,5.27,29,'N',6,'BANCO',1,'LJ TESTE',0,0,1)""",(qt,))
                    c.execute("""INSERT INTO BNC001 (EMPRESA,MOVCONTADOR,DTMOV,DTLANC,TIPOMOV,PAGTOEM,
                      CBCONTADOR,TIPOES,CLICONTADOR,FCONTADOR,HISTMOV,VALORMOV,TIPODOCORIGEM,NUMDOCORIGEM,
                      USERBNCLANC,CMCONTADOR,CONTRAPARTIDA,ORIGEMCPART,EMPORIGEM)
                      VALUES (1,?,CURRENT_DATE,CURRENT_TIMESTAMP,'C','CC',29,3,0,0,'LJ TESTE',5.27,'RECEB','89467',6,14,'N',0,1)""",(mov,))
                    con.commit()
                    for tab in ('cr003','bnc001'):
                        incremental(tab,marcas[tab])
                    depois=conferir()
                    for tab,dados in antigos.items():
                        entregar(tab,dados)
                    final=conferir()
                    print('Reenvio antigo, reutilizacao, reenvio final:',antes,depois,final)
                    assert antes==(3,0,0) and depois==final==(3,0,1)
                    sql.execute("SELECT OBSBAIXA FROM armazem_cr003 WHERE EMPRESA=1 AND QTCRCONTADOR=%s AND excluido_firebird='N'",(qt,))
                    assert sql.fetchone()==('LJ TESTE',)
                return
            sql.execute("UPDATE armazem_cr001 SET REGSTAMP=DATE_ADD(REGSTAMP,INTERVAL 1 SECOND) WHERE CRCONTADOR=89441")
            assert site('confirmar')==0 and site('pendencias')==[]
            sql.execute("UPDATE armazem_conciliacao_recebimentos SET valor_desconto=0.01 WHERE CRCONTADOR=89467")
            assert site('confirmar')==0
            assert json.loads(site('pendencias')[0]['detalhe'])['motivo']=='RECEBIVEL'
            sql.execute("UPDATE armazem_bnc001 SET VALORMOV=0.41 WHERE HISTMOV='SDT:1'")
            assert site('confirmar')==0
            assert sum(x['taxa_estado']=='REVISAO' for x in site('pendencias'))==2
            sql.execute("UPDATE armazem_cr003 SET QTCRESTORNO=1 WHERE CRCONTADOR=89441")
            assert site('confirmar')==0
            def estado_cr(cr):
                return next(x['estado'] for x in site('pendencias') if int(x['CRCONTADOR'])==cr)
            assert estado_cr(89441)=='REVISAO' and site('proteger',89441)
            sql.execute("UPDATE armazem_cr001 SET STATUS='AB',VLRRESTANTE=VLRPARCELA,VLRPAGO=0,DTPAGTO=NULL WHERE CRCONTADOR=89441")
            assert site('confirmar')==0 and estado_cr(89441)=='REVISAO'
            sql.execute("UPDATE armazem_bnc001 SET deletado='S' WHERE HISTMOV='SDQ:1'")
            assert site('confirmar')==0 and estado_cr(89441)=='ESTORNADA'
            assert not site('proteger',89441)
            sql.execute("UPDATE armazem_cr001 SET STATUS='QT',VLRRESTANTE=0,VLRPAGO=VLRPARCELA WHERE CRCONTADOR=89441")
            assert site('proteger',89441)
            assert site('confirmar')==0 and estado_cr(89441)=='REVISAO'
            sql.execute("UPDATE armazem_bnc001 SET VALORMOV=1 WHERE HISTMOV='SDQ:2'")
            assert site('confirmar')==0 and estado_cr(89463)=='REVISAO'
            assert canal.solicitar('listar')['pendentes']==[]
            sql.execute("SELECT COUNT(*) FROM armazem_quitacao_eventos")
            eventos=sql.fetchone()
            assert site('confirmar')==0
            sql.execute("SELECT COUNT(*) FROM armazem_quitacao_eventos")
            assert sql.fetchone()==eventos
            print('OK: alteracoes, taxa compartilhada, estorno em etapas e auditoria idempotente')
        finally:
            con.close()
    finally:
        if https:
            https.shutdown()
            https.server_close()
        if web:
            web.terminate()
            web.wait()
        sql.execute('DROP DATABASE '+nome)
        db.close()


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as tmp:
        ensaio(Path(tmp))
