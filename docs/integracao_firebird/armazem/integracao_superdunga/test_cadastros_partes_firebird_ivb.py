"""Opt-in: restore two local FBKs into disposable embedded databases, never a live DSN."""
from contextlib import closing
from pathlib import Path
import hashlib
import os
import secrets
import shutil
import sqlite3
import subprocess
import tempfile
import unittest

from agente_cadastros_periodico import confirmar_com_limite, MAX_POST
from agente_producao_ivb import transporte
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import contratos, executor_cadastros, identidade, permissoes, ROLES
from test_agente_producao_ivb import canal, PHP, OPENSSL


@unittest.skipUnless(PHP and OPENSSL and os.getenv('IVB_TEST_FBK_DIR') and os.getenv('IVB_FIREBIRD_TEST_DLL'),
                     'Requer backups .fbk locais, Firebird embedded, PHP e OpenSSL de teste.')
class CanalCadastrosRestaurado(unittest.TestCase):
    def test_manual_em_partes(self):
        import fdb
        dll = Path(os.environ['IVB_FIREBIRD_TEST_DLL']).resolve(strict=True)
        fdb.load_api(str(dll))
        fontes = Path(os.environ['IVB_TEST_FBK_DIR']).resolve(strict=True)
        self.assertFalse(str(fontes).startswith('\\\\'))
        with tempfile.TemporaryDirectory(prefix='sd-ivb-cad-restaurado-') as temp:
            raiz = Path(temp)
            destinos = {}
            for lado in ROLES:
                fbk = (fontes / ('ESTOQUE-' + lado + '.fbk')).resolve(strict=True)
                self.assertEqual(fbk.parent, fontes)
                destino = raiz / (lado + '.fdb')
                env = {k:v for k,v in os.environ.items() if not k.startswith('ISC_')}
                env.update(ISC_USER='SYSDBA', FIREBIRD=str(dll.parent))
                subprocess.run([str(dll.with_name('gbak.exe')), '-c', '-kill', '-mode', 'read_write',
                                str(fbk), str(destino)], env=env, check=True, timeout=900)
                destinos[lado] = destino
            mapa = {'cadastros':[dict(tabela='EST004', chave=['EMPRESA','CODPRODUTO'],
                                      colunas_destino=['EMPRESA','CODPRODUTO','DESCPRODUTO','OBSPRODUTO'])]}
            contrato = contratos(mapa, ['EST004'])
            def abrir(lado, *, role=False):
                return fdb.connect(dsn=str(destinos[lado]), user='SD_TESTE_CAD' if role else 'SYSDBA',
                                   role=ROLES[lado] if role else None, charset='UTF8', no_db_triggers=not role)
            codigos = ['%06d' % i for i in range(980000,980128)]
            filtro = "EMPRESA=1 AND CODPRODUTO BETWEEN '980000' AND '980127'"
            insert = "INSERT INTO EST004(EMPRESA,CODPRODUTO,DESCPRODUTO,REGIMPORT,REGDISAB) VALUES(1,?,?,'N','N')"
            def consulta(lado, sql):
                with closing(abrir(lado)) as cn, closing(cn.cursor()) as cur:
                    return cur.execute(sql).fetchall()
            plano = []
            execs = {}
            for lado in ROLES:
                with closing(abrir(lado)) as cn, closing(cn.cursor()) as cur:
                    self.assertEqual(cur.execute('SELECT COUNT(*) FROM EST004 WHERE '+filtro).fetchone(),(0,))
                    for ddl in permissoes(lado,contrato):
                        cur.execute(ddl)
                    cur.execute('GRANT '+ROLES[lado]+' TO USER SD_TESTE_CAD')
                    cn.commit()
                    for c in (codigos if lado=='principal' else codigos[:1]):
                        cur.execute(insert,(c, 'TESTE NOVO' if lado=='principal' else 'TESTE ANTERIOR'))
                    cn.commit()
                    caminho=str(destinos[lado])
                    banco=identidade(cur,lado,caminho)
                    if lado=='principal':
                        # Exercise the real VARCHAR(2000) field and the final JSON wire size.
                        obs='\u00e1'*1800
                        cur.execute('UPDATE EST004 SET OBSPRODUTO=? WHERE '+filtro,(obs,))
                        cn.commit()
                        for c,stamp,desc,o in cur.execute('SELECT CODPRODUTO,REGSTAMP,DESCPRODUTO,OBSPRODUTO '
                                                          'FROM EST004 WHERE '+filtro+' ORDER BY CODPRODUTO'):
                            plano.append(dict(tabela='EST004',acao='upsert',chave=dict(EMPRESA=1,CODPRODUTO=c.strip()),
                                              regstamp_origem=stamp.isoformat(sep=' '),
                                              campos=dict(DESCPRODUTO=desc.strip(),OBSPRODUTO=o)))
                execs[lado]=executor_cadastros(lambda l=lado:abrir(l,role=True),lado,usuario='SD_TESTE_CAD',
                                               caminho=caminho,identidade_esperada=banco,contrato=contrato)

            site=Path(__file__).resolve().parents[4]/'modulos'/'fechamentodecaixa'
            dest=raiz/'app'/'modulos'/'fechamentodecaixa'
            dest.mkdir(parents=True)
            for nome in ('cadastros_executor','cadastros_execucoes','cadastros_partes','configuracao',
                         'acesso','producao_canal','parametros'):
                arq='ivb_'+nome+'.php'
                shutil.copyfile(site/arq,dest/arq)
            cfg=raiz/'app'/'config'
            cfg.mkdir()
            (cfg/'conexao.php').write_text("""<?php
$pdo_master=new PDO('sqlite:'.getenv('IVB_TEST_FILA'),null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo_master->sqliteCreateFunction('UTC_TIMESTAMP', static function(){ return gmdate('Y-m-d H:i:s'); });""")
            fila=raiz/'fila.sqlite'
            lote=secrets.token_hex(16)
            with closing(sqlite3.connect(fila)) as db:
                db.executescript("""
                CREATE TABLE ivb_cadastros_execucoes(id TEXT PRIMARY KEY,empresa INT,ativo INT,modo TEXT NOT NULL,etapa TEXT,
                  contexto TEXT,plano TEXT,assinatura TEXT,quantidade INT,tabelas TEXT,detalhe TEXT,alterado TEXT);
                CREATE TABLE ivb_cadastros_partes(empresa INT,lote TEXT,indice INT,assinatura TEXT,tamanho INT,
                  partes INT,trecho BLOB, PRIMARY KEY(empresa,lote,indice));
                CREATE TABLE ivb_cadastros_eventos(empresa INT,lote TEXT,evento TEXT,recibo TEXT,em TEXT);""")
                db.execute("INSERT INTO ivb_cadastros_execucoes(id,empresa,ativo,modo,etapa,contexto,quantidade) "
                           "VALUES(?,1,1,'manual','preparar','{}',0)",(lote,))
                db.commit()
            tokens={l:secrets.token_hex(32) for l in ROLES}
            env={'IVB_TEST_FILA':str(fila),'IVB_E1_CADASTROS_EXECUCAO':'S',
                 **{'IVB_E1_PRODUCAO_'+l.upper()+'_SHA256':hashlib.sha256(t.encode()).hexdigest()
                    for l,t in tokens.items()}}
            with canal(raiz,tokens,dest/'ivb_cadastros_executor.php',env) as (url,cert,_):
                post={l:transporte(url,t,str(cert),limite=16*1024*1024) for l,t in tokens.items()}
                self.assertEqual(post['principal']('retirar')['pedido']['id'],lote)
                r=dict(id=lote,etapa='preparar',ok=True,plano=serializar(plano))
                self.assertGreater(len(serializar(r)),1048576)
                eventos=[]
                def com_perda(lado):
                    def enviar(acao,msg):
                        self.assertLessEqual(len(serializar(msg).encode()),MAX_POST)
                        resposta=post[lado](acao,msg)
                        if msg.get('indice')==0:
                            self.assertIsNone(post['auxiliar']('retirar')['pedido'])
                        chave=(lado,msg['etapa'],msg.get('envio'),msg.get('indice'))
                        if chave not in eventos:
                            eventos.append(chave)
                            raise TimeoutError('ACK perdido depois do commit no painel local')
                        return resposta
                    return enviar
                confirmar_com_limite(com_perda('principal'),r,esperar=lambda _:None)
                for lado,etapa in [('auxiliar','aplicar'),('principal','marcar')]:
                    p=post[lado]('retirar')['pedido']
                    self.assertEqual((p['id'],p['etapa'],p['plano']),(lote,etapa,r['plano']))
                    self.assertIsNone(post[lado]('retirar')['pedido'])
                    prova=execs[lado](dict(lado=lado,fase='cadastros',empresa=1,
                                          prova_auxiliar=p['assinatura'] if lado=='principal' else None),
                                     p['plano'].encode())
                    confirmar_com_limite(com_perda(lado),dict(id=lote,etapa=etapa,ok=True,prova=prova),
                                         esperar=lambda _:None)
                    self.assertIsNone(post[lado]('retirar')['pedido'])
            self.assertEqual(consulta('principal','SELECT COUNT(*) FROM EST004 WHERE '+filtro+" AND REGIMPORT='S'"),[(128,)])
            self.assertEqual(consulta('auxiliar','SELECT COUNT(*) FROM EST004 WHERE '+filtro+
                                      " AND DESCPRODUTO='TESTE NOVO' AND CHAR_LENGTH(OBSPRODUTO)=1800"),[(128,)])
            with closing(sqlite3.connect(fila)) as db:
                self.assertEqual(db.execute('SELECT etapa,quantidade,ativo FROM ivb_cadastros_execucoes').fetchall(),
                                 [('concluido',128,None)])
                self.assertEqual(db.execute('SELECT COUNT(*) FROM ivb_cadastros_partes').fetchone(),(0,))
                self.assertEqual(db.execute('SELECT COUNT(*) FROM ivb_cadastros_eventos').fetchone(),(6,))
