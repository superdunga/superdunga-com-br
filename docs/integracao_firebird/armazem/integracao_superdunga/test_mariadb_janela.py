"""Integracao local XAMPP. Instancia descartavel com porta aleatoria e sem dados reais."""
import hashlib
from test_rota_7dias import par_teste
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
from urllib.request import Request, urlopen
import completa_7dias as j


def porta():
    with socket.socket() as s:
        s.bind(('127.0.0.1',0))
        return s.getsockname()[1]


def aguardar(p, n):
    for _ in range(100):
        if p.poll() is not None:
            raise RuntimeError("Servidor de teste interrompido")
        try:
            with socket.create_connection(('127.0.0.1',n),timeout=.1):
                return
        except OSError:
            time.sleep(.1)
    raise RuntimeError("Timeout local")


def teste(base):
    binario = Path('C:/xampp/mysql/bin')
    db = base/'db'
    senha = secrets.token_hex(16)
    n = porta()
    subprocess.run([binario/'mysql_install_db.exe',f'--datadir={db}',f'--password={senha}'],
                   check=True,stdout=subprocess.DEVNULL)
    server = subprocess.Popen([binario/'mysqld.exe','--no-defaults',f'--datadir={db}',
                               '--bind-address=127.0.0.1',f'--port={n}'])
    php = None
    def sql(cmd):
        return subprocess.check_output([binario/'mysql.exe','--no-defaults','-h127.0.0.1',
               f'-P{n}','-uroot','-BN','-e',cmd],env=dict(os.environ,MYSQL_PWD=senha),text=True).strip()
    try:
        aguardar(server,n)
        sql("""CREATE DATABASE isolado; USE isolado;
        CREATE TABLE armazem_bnc001 (EMPRESA INT,MOVCONTADOR INT, DTLANC DATETIME,
          DTMOV DATETIME,REGSTAMP DATETIME);
        CREATE TABLE financeiro_extrato_bancario (id INT,cbcontador INT,bnc001_empresa INT,
          bnc001_movcontador INT, conciliado CHAR(1));
        CREATE TABLE financeiro_extrato_conciliacoes_log (empresa_id INT, cbcontador INT,
          extrato_id INT,movcontador INT,tipo_match VARCHAR(60),usuario_id INT);
        CREATE TABLE armazem_cr001 (EMPRESA INT,
            CRCONTADOR INT,
            DTVENDA DATETIME,
            NUMPARCELA INT,
            NOTAFISCAL VARCHAR(20),
            TITULO VARCHAR(20),
            VALORVENDA DECIMAL(15,4),
            CLICONTADOR INT,
            CMCONTADOR INT,
            OBSERVACAO VARCHAR(250),
            NUMCH VARCHAR(20),
            DTEMISSAO DATETIME,
            VLRPARCELA DECIMAL(15,4),
            PARCELA VARCHAR(7),
            DTVENC DATETIME,
            VLRRESTANTE DECIMAL(15,4),
            VLRPAGO DECIMAL(15,4),
            DTPAGTO DATETIME,
            STATUS CHAR(2),
            TIPODOCORIGEM VARCHAR(5),
            NUMDOCORIGEM INT,
            TIPOCR CHAR(2),
            REGSTAMP DATETIME,
            USERLANC INT,
            TIPOES INT,
            DTLANC DATETIME,
            CHAVEINTEGRACAO VARCHAR(50),
            CONTROLE VARCHAR(60),
            DTALT DATETIME,
            USERALT INT,
            CBCONTADOR INT,
            recebimento_id INT,
            enviado_firebird CHAR(1),
            data_envio_firebird datetime,
            tentativa_envio int default 0,
            erro_envio text,
            validado char(1),
            usuario_validacao int,
            data_validacao datetime,
            cm_original int,
            financeiro_verificado char(1),
            financeiro_verificado_por int,
            financeiro_verificado_em datetime,
            excluido_firebird char(1) DEFAULT 'N',
            data_exclusao_firebird datetime,
            motivo_sync varchar(100),
            ultima_presenca_firebird datetime,
            PRIMARY KEY(EMPRESA,
            CRCONTADOR));
        CREATE TABLE armazem_est007 (EMPRESA INT,VENDACONTADOR INT,DTEMISSAO DATETIME);
        CREATE TABLE armazem_est008 (EMPRESA INT,ITEMVENDACONTADOR INT,VENDACONTA INT,PRODUTO INT,
          REGSTAMP DATETIME,excluido_firebird CHAR(1),data_exclusao_firebird DATETIME,
          motivo_sync VARCHAR(200),ultima_presenca_firebird DATETIME);
        INSERT INTO armazem_bnc001 VALUES (1,1,NOW(),NULL,NULL),(1,2,NOW(),NULL,NULL),
        (1,3,'2020-01-01',NULL,NULL),(2,4,NOW(),NULL,NULL);
        INSERT INTO financeiro_extrato_bancario SELECT MOVCONTADOR,1,EMPRESA,MOVCONTADOR,'S' FROM armazem_bnc001;
        INSERT INTO armazem_cr001 (EMPRESA,CRCONTADOR,DTLANC,REGSTAMP) SELECT EMPRESA,MOVCONTADOR,DTLANC,NULL FROM armazem_bnc001;
        INSERT INTO armazem_est007 SELECT EMPRESA,55908+MOVCONTADOR,DTLANC FROM armazem_bnc001;
        INSERT INTO armazem_est008 SELECT EMPRESA,55908+MOVCONTADOR,MOVCONTADOR,100,NULL,'N',NULL,NULL,NULL FROM armazem_bnc001;
        """)
        sql('USE isolado;'+(j.BASE.parents[1]/'cr003/armazem_cr003.sql').read_text())
        cols = sql("SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema='isolado' "
                   "AND table_name='armazem_cr003' ORDER BY ordinal_position LIMIT 43").splitlines()
        assert len(cols)==43 and cols[-1]=='BAIXADODEVCRED'
        pasta = base/'modulos/tesouraria'
        pasta.mkdir(parents=True)
        (base/'config').mkdir()
        (base/'config/conexao.php').write_text("<?php $pdo_master=new PDO('mysql:host=127.0.0.1;port=%d;dbname=isolado','root',getenv('TEST_DB'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);" % n)
        for file in ['janela7.json','receber_janela7.php','receber_firebird.php','receber_ids_bnc001.php']:
            shutil.copyfile(j.BASE.parents[3]/'modulos/tesouraria'/file,pasta/file)
        publica,sign=par_teste(base)
        port=porta()
        php=subprocess.Popen(['C:/xampp/php/php.exe','-S',f'127.0.0.1:{port}'],cwd=pasta,
                             env=dict(os.environ,TEST_DB=senha,SD_J7_PUBLIC=publica))
        aguardar(php,port)
        for empresa,flag in [(1,None),(4,'N'),(5,'S'),(1,'S')]:
            row = dict.fromkeys(cols)
            row.update(EMPRESA=empresa, QTCRCONTADOR=7, VLRRECEBIDO='12.12345678')
            if flag is None:
                del row['BAIXADODEVCRED']
            else:
                row['BAIXADODEVCRED']=flag
            url=f'http://127.0.0.1:{port}/receber_firebird.php?tabela=cr003&empresa={empresa}'
            with urlopen(Request(url,j.serializar([row]),{'Content-Type':'application/json'}),timeout=10) as resp:
                assert 'erro' not in json.loads(resp.read())
            assert sql(f"USE isolado; SELECT BAIXADODEVCRED FROM armazem_cr003 WHERE EMPRESA={empresa}") == (flag or 'NULL')
        assert sql("USE isolado; SELECT GROUP_CONCAT(BAIXADODEVCRED ORDER BY EMPRESA) FROM armazem_cr003 "
                   "WHERE QTCRCONTADOR=7 AND VLRRECEBIDO=12.12345678")=='S,N,S'
        mapa=json.loads((pasta/'janela7.json').read_text())
        ini,fim=j.janela(j.datetime.now(j.BR).date())
        for tabela,ids in [('bnc001',[[1]]),('cr001',[[1]]),('est008',[[1,55909,1,100]])]:
            body=j.serializar(dict(empresa=1,ts=int(time.time()),acao='ativos',tabela=tabela,
                leitura=int(time.time()),inicio=ini,fim=fim,total=len(ids),dados=ids,
                mapa=hashlib.sha256(j.serializar(mapa)).hexdigest()))
            signature=sign(body)
            with urlopen(Request(f'http://127.0.0.1:{port}/receber_janela7.php',body,
                {'X-SD-J7':signature,'Content-Type':'application/json'}),timeout=10) as resp:
                data=resp.read()
                print(data[:500])
                assert json.loads(data)['status']=='ok'
        for query,expected in [('SELECT GROUP_CONCAT(id ORDER BY id) FROM financeiro_extrato_bancario WHERE conciliado="S"','1,3,4'),
                               ('SELECT movcontador FROM financeiro_extrato_conciliacoes_log','2'),
                               ('SELECT MOVCONTADOR FROM armazem_bnc001 WHERE deletado="S"','2'),
                               ('SELECT CRCONTADOR FROM armazem_cr001 WHERE excluido_firebird="S"','2'),
                               ('SELECT VENDACONTA FROM armazem_est008 WHERE ausente_est008_contagem>0','2')]:
            assert sql('USE isolado;'+query)==expected,query
        sql('USE isolado;'+(j.BASE.parents[1]/'cr001/ampliar_cr001.sql').read_text())
        nomes=sql('USE isolado; SHOW COLUMNS FROM armazem_cr001').splitlines()
        campos=[s.split()[0] for s in nomes if s.split()[0].isupper() and s.split()[0]!='CBCONTADOR']
        assert len(nomes)==179 and len(campos)==162
        for empresa in (1,4,5):
            row=dict.fromkeys(campos)
            if empresa==1:
                for col in ('IDENTIFICADORBOLETOBANCO','WHATSAPPENVIADO','BOLETOVERSAO','DTENVIOWHATSAPP','VALORBYTE'):
                    del row[col]
            else:
                row['VALORBYTE']=empresa
            row.update(EMPRESA=empresa,CRCONTADOR=7777,NSU='000042',VLRPAGO='1.12345678',CMCONTADOR=14)
            url=f'http://127.0.0.1:{port}/receber_firebird.php?tabela=cr001&empresa={empresa}'
            for nsu in ('000042','000043'):
                row['NSU']=nsu
                with urlopen(Request(url,j.serializar([row]),{'Content-Type':'application/json'}),timeout=10) as resp:
                    assert 'erro' not in json.loads(resp.read())
                if nsu=='000042':
                    sql(f'USE isolado; UPDATE armazem_cr001 SET CBCONTADOR=55,recebimento_id=777 WHERE EMPRESA={empresa} AND CRCONTADOR=7777')
        assert sql("USE isolado; SELECT GROUP_CONCAT(IFNULL(VALORBYTE,0) ORDER BY EMPRESA) FROM armazem_cr001 "
                   "WHERE CRCONTADOR=7777 AND NSU='000043' AND VLRPAGO=1.12345678 AND CBCONTADOR=55 AND recebimento_id=777")=='0,4,5'
    finally:
        if php:
            php.terminate()
            php.wait()
        if server.poll() is None:
            subprocess.run([binario/'mysqladmin.exe','--no-defaults','-h127.0.0.1',f'-P{n}','-uroot','shutdown'],
                           env=dict(os.environ,MYSQL_PWD=senha))
            server.wait(timeout=15)


if __name__=='__main__':
    with tempfile.TemporaryDirectory() as local:
        teste(Path(local))
