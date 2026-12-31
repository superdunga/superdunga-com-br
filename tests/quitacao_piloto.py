"""Fluxo definitivo com CGI, chaves efêmeras, Firebird e MariaDB descartáveis."""
import re
import subprocess
from unittest.mock import patch

import quitacao_srvarm as agente
from quitacao_https import iniciar


def testar(pasta,cmd,sql,nome,ddl,con,banco,incremental,marcas,entregar):
    assert re.fullmatch('teste_quitacao_[a-f0-9]{12}',nome)
    assert banco==pasta/'SD_QUIT_TESTE.fdb'
    ddl('scripts/quitacao_agente_e1.sql')
    ddl('scripts/quitacao_modo_e1.sql')
    ddl('scripts/quitacao_modo_e1.sql')
    for f in ('modulos/tesouraria/quitacao_agente.php','config/quitacao_estorno.php','config/quitacao_confirmar.php'):
        arquivo=pasta/f
        arquivo.write_text(arquivo.read_text(encoding='utf8').replace('etelema_superdunga',nome),encoding='utf8')
    srv,publica,assinar,crt=iniciar(pasta,cmd,piloto=True)
    try:
        sql.execute("INSERT INTO armazem_quitacao_agente (empresa_id,publica_pem,vinculado_em) VALUES (1,%s,NOW())",(publica,))
        canal=agente.CanalPrincipal()
        canal.url=f'https://127.0.0.1:{srv.server_port}/modulos/tesouraria/quitacao_agente.php'
        canal.ca=crt
        canal.assinar=assinar
        def php(acao):
            codigo="""require 'config/conexao.php';require 'config/quitacao_agenda.php';
            $p=$pdo_master;$_SESSION=['empresa_id'=>1,'nivel'=>'MASTER','usuario_id'=>77];
            $v=(int)$p->query('SELECT versao FROM armazem_quitacao_agenda')->fetchColumn();
            try {"""+acao+"""}catch(DomainException $e){echo 'NEGADO';}"""
            return subprocess.check_output(cmd+['-r',codigo],cwd=pasta).decode().strip()
        def ciclo():
            sql.execute('UPDATE armazem_quitacao_agenda SET ultimo_inicio=NULL')
            return php('echo quitacaoAgendaExecutar($p);')
        def modo(m):
            return php("quitacaoModoAlterar($p,$v,'"+m+"',6,89441);echo 'OK';")
        def valor(query):
            sql.execute(query)
            return sql.fetchone()[0]
        with patch.object(agente,'BANCO',banco):
            assert ciclo()=='PRÉVIA: 3'
            canal.executar(con)
            assert modo('INDIVIDUAL')=='NEGADO'
            canal.usuario=6
            canal.executar(con)
            assert modo('REAL')=='NEGADO'
            assert modo('INDIVIDUAL')=='OK'
            assert ciclo()=='CONCLUÍDA: 1'
            assert canal.status('PRONTO')=='INDIVIDUAL'
            assert modo('PREVIA')=='OK'
            try:
                canal.retirar('baixa',1)
                raise AssertionError('Retirada após retorno à prévia')
            except RuntimeError as e:
                assert '409' in str(e)
            assert modo('INDIVIDUAL')=='OK'
            canal.executar(con)
            canal.executar(con)
            assert valor('SELECT COUNT(*) FROM armazem_quitacao_recebimentos')==1
            assert modo('REAL')=='NEGADO'
            for tabela in ('cr001','cr003','bnc001'):
                incremental(tabela,marcas[tabela])
            assert ciclo()=='CONCLUÍDA: 0'
            assert modo('REAL')=='NEGADO'
            canal.executar(con)
            incremental('bnc001',marcas['bnc001'])
            assert ciclo()=='CONCLUÍDA: 0'
            assert modo('REAL')=='OK'
            assert ciclo()=='CONCLUÍDA: 2'
            assert canal.status('PRONTO')=='REAL'
            baixas=canal.solicitar('listar')['pendentes']
            assert len(baixas)==2 and all(x['tipo']=='baixa' for x in baixas)
            sql.executemany("""INSERT INTO armazem_quitacao_taxas
                (id,empresa_id,origem,CMCONTADOR,conta,data_prevista,valor)
                VALUES (%s,1,'TESTE',6,12,'2020-01-01',0.10)""", [(i,) for i in range(1000,1100)])
            taxas=[dict(tipo='taxa',id=i) for i in range(1000,1100)]
            esperado=[taxas[0],baixas[0],taxas[1],baixas[1]]+taxas[2:]
            for _ in range(2):
                assert canal.solicitar('listar')['pendentes']==esperado
            sql.execute("DELETE FROM armazem_quitacao_taxas WHERE origem='TESTE'")
            print('OK: taxas e baixas alternadas, fila desigual e listagem repetida sem duplicação')
            canal.executar(con)
            for tabela in ('cr001','cr003','bnc001'):
                retorno=incremental(tabela,marcas[tabela])
                if tabela=='cr003':
                    antigas=retorno
            assert ciclo()=='CONCLUÍDA: 0'
            canal.executar(con)
            incremental('bnc001',marcas['bnc001'])
            assert ciclo()=='CONCLUÍDA: 0'
            assert valor("SELECT COUNT(*) FROM armazem_quitacao_recebimentos WHERE estado='CONFIRMADA'")==3
            sql.execute("""SELECT q.CRCONTADOR,m.CMCONTADOR,m.CBCONTADOR FROM armazem_quitacao_recebimentos q
                JOIN armazem_bnc001 m ON m.EMPRESA=q.empresa_id AND m.MOVCONTADOR=q.movcontador ORDER BY 1""")
            assert sql.fetchall()==((89441,14,12),(89463,6,12),(89467,7,15))
            assert str(valor("SELECT SUM(valor) FROM armazem_quitacao_taxas WHERE estado='CONFIRMADA'"))=='0.40'
            assert php("quitacaoEstorno($p,1,'solicitar',77,'Teste em cópia','',$v,6);echo 'OK';")=='OK'
            canal.executar(con)
            incremental('cr001',marcas['cr001'],[89441])
            assert ciclo()=='CONCLUÍDA: 0'
            assert valor("SELECT estado FROM armazem_quitacao_recebimentos WHERE CRCONTADOR=89441")=='ESTORNADA_SD'
            entregar('cr003',antigas)
            assert valor("SELECT excluido_firebird FROM armazem_cr003 WHERE EMPRESA=1 AND CRCONTADOR=89441")=='S'
            assert str(valor("SELECT SUM(valor) FROM armazem_quitacao_taxas WHERE estado='CONFIRMADA'"))=='0.20'
            assert modo('PREVIA')=='OK'
            canal.executar(con)
            assert ciclo()=='PRÉVIA: 0'
            print('OK: prévia, CR 89441, pausa, versão, incremental, liberação de 2 CR, taxas e prévia')
    finally:
        srv.shutdown()
