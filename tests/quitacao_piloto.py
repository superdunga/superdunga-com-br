"""Fluxo definitivo com CGI, chaves efêmeras, Firebird e MariaDB descartáveis."""
import re
import os
import shutil
from pathlib import Path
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
            pix=os.getenv('SD_PIX_DUP')=='1'
            assert sql.fetchall()==((89441,7 if pix else 14,12),(89463,7 if pix else 6,12),(89467,7,15))
            assert str(valor("SELECT SUM(valor) FROM armazem_quitacao_taxas WHERE estado='CONFIRMADA'"))=='0.40'
            if os.getenv('SD_TESTE_TRANSFERENCIAS')=='1':
                for arq in ('transferencias_recebiveis.php','conciliar_extrato_movimento.php','regras_creditos_recebiveis.php'):
                    shutil.copyfile(Path(__file__).resolve().parents[1]/'config'/arq,pasta/'config'/arq)
                if not pix:
                    sql.execute("INSERT INTO armazem_conciliacao_config_contas VALUES (1,'CIELO_API_OUTROS',7,12,29,1)")
                sql.execute("""INSERT INTO armazem_conciliacao_config_contas VALUES
                    (1,'CIELO_API_COMERCIAL',2,33,30,1),(1,'CIELO_API_COMERCIAL',3,33,30,1),
                    (1,'CIELO_API_COMERCIAL',12,33,30,1),
                    (1,'CIELO_API_OUTROS',6,12,29,1),(1,'ALELO_EDI_COMERCIAL',15,33,30,1),
                    (1,'BB_PIX_COMERCIAL',12,33,30,1),(1,'BB_PIX_OUTROS',7,12,29,1),
                    (1,'SIPAG_PIX_COMERCIAL',12,NULL,22,1),(1,'SIPAG_PIX_OUTROS',7,NULL,18,1)""")
                ddl('scripts/config_recebiveis_regras.sql')
                shutil.copyfile(Path(__file__).with_name('transferencias_regras.php'),pasta/'regras.php')
                assert php("require 'regras.php';")=='12 OK'
                print('OK: 12 regras ativas, data de captura, bandeiras, grupo parcial e duplicidade')
                ddl('scripts/transferencias_recebiveis_e1.sql')
                sql.execute("""ALTER TABLE armazem_conciliacao_recebimentos ADD bandeira VARCHAR(30),
                    ADD data_venda DATETIME, ADD id_transacao VARCHAR(50)""")
                sql.execute("""CREATE TABLE financeiro_extrato_bancario(id INT PRIMARY KEY,empresa_id INT,
                    cbcontador INT,data_movimento DATETIME,historico VARCHAR(100),documento VARCHAR(50),
                    valor DECIMAL(16,4),tipo CHAR(1) DEFAULT 'C',conciliado CHAR(1) DEFAULT 'N',
                    bnc001_empresa INT,bnc001_movcontador INT,recebimento_id INT)""")
                sql.execute("""CREATE TABLE financeiro_extrato_conciliacoes_log(empresa_id INT,
                    cbcontador INT,extrato_id INT,movcontador INT,tipo_match VARCHAR(30),usuario_id INT)""")
                sql.execute("""INSERT INTO financeiro_extrato_bancario
                    (id,empresa_id,cbcontador,data_movimento,historico,valor) VALUES
                    (101,1,29,'2026-12-24','Cielo Vendas Crédito',13.83),
                    (102,1,15,'2026-12-24','Pix recebido - teste',5.27),
                    (103,1,29,'2026-12-24','Cielo Vendas Crédito',13.83),
                    (104,2,29,'2026-12-24','Cielo Vendas Crédito',13.83)""")
                with patch.dict(os.environ,SD_TRANSFERENCIAS_E1_OPERADOR='77'):
                    if pix:
                        sql.execute("""UPDATE armazem_conciliacao_recebimentos
                            SET data_venda=IF(CRCONTADOR=89441,'2026-12-24 11:30:00','2026-12-24 12:30:00')""")
                        sql.execute("""UPDATE financeiro_extrato_bancario SET historico=IF(id=101,
                            '24/12 11:35 26732639000155 teste','24/12 12:35 26732639000155 teste') WHERE id IN (101,103)""")
                        canal.executar(con)
                        canal.executar(con)
                        assert valor("SELECT COUNT(*) FROM armazem_transferencias_recebiveis WHERE extrato_id=103")==0
                        incremental('bnc001',marcas['bnc001'])
                        canal.executar(con)
                        assert valor("SELECT conciliado FROM financeiro_extrato_bancario WHERE id=101")=='S'
                        assert valor("SELECT estado FROM armazem_transferencias_recebiveis WHERE extrato_id=103")=='ENVIANDO'
                        import json
                        import quitacao_lj
                        ordem=json.loads(php("""require 'config/transferencias_recebiveis.php';
                            $g=trLerPlano($p)[103];$pares=[];
                            if (trMovimentos($p,$g,$pares) || count($pares)!==1) throw new Exception('Par anterior');
                            $g['pares_confirmados']=$pares;
                            $p->beginTransaction();
                            $p->exec("UPDATE armazem_bnc001 SET HISTMOV='MANUAL' WHERE HISTMOV='SDX:101' AND TIPOES=179");
                            if (count(trMovimentos($p,$g))!==2) throw new Exception('Manual ignorado');
                            $p->rollBack();
                            echo json_encode($g);"""))
                        try:
                            quitacao_lj.transferir_recebiveis(con,banco,ordem,6)
                            raise AssertionError('Reenvio aceito')
                        except ValueError as exc:
                            assert 'anterior' in str(exc)
                        print('OK: bloqueio de movimento manual e reenvio da mesma ordem')
                        incremental('bnc001',marcas['bnc001'])
                        canal.executar(con)
                        canal.executar(con)
                        assert valor("SELECT COUNT(DISTINCT bnc001_movcontador) FROM financeiro_extrato_bancario WHERE id IN (101,103) AND conciliado='S'")==2
                        cursor=con.cursor()
                        cursor.execute("SELECT HISTMOV,COUNT(*) FROM BNC001 WHERE HISTMOV IN ('SDX:101','SDX:103') GROUP BY HISTMOV")
                        assert dict(cursor.fetchall())=={'SDX:101':2,'SDX:103':2}
                        con.rollback()
                        print('OK: dois PIX iguais, dois pares, incremental atrasada, sem duplicacao')
                        return
                    canal.executar(con)
                    assert valor("SELECT COUNT(*) FROM armazem_transferencias_recebiveis")==1
                    assert valor("SELECT conciliado FROM financeiro_extrato_bancario WHERE id=102")=='S'
                    sql.execute("UPDATE financeiro_extrato_bancario SET valor=13.82 WHERE id=103")
                    assert php("require 'config/transferencias_recebiveis.php';echo json_encode(array_keys(trLerPlano($p)));")=='[101]'
                    import json
                    import quitacao_lj
                    grupo=json.loads(php("require 'config/transferencias_recebiveis.php';echo json_encode(trLerPlano($p)[101]);"))
                    original=quitacao_lj.proximo
                    def falha_credito(cursor,tabela):
                        cursor.execute("SELECT COUNT(*) FROM BNC001 WHERE HISTMOV='SDX:101'")
                        if cursor.fetchone()[0]:
                            raise ValueError('Falha simulada no 179')
                        return original(cursor,tabela)
                    with patch.object(quitacao_lj,'proximo',falha_credito):
                        try:
                            quitacao_lj.transferir_recebiveis(con,banco,grupo,6)
                            raise AssertionError('Falha não detectada')
                        except ValueError as exc:
                            assert 'Falha simulada' in str(exc)
                    cursor=con.cursor()
                    cursor.execute("SELECT COUNT(*) FROM BNC001 WHERE HISTMOV='SDX:101'")
                    assert cursor.fetchone()[0]==0
                    con.rollback()
                    print('OK: falha no 179 reverteu o 143')
                    canal.executar(con)
                    assert valor("SELECT estado FROM armazem_transferencias_recebiveis WHERE extrato_id=101")=='ENVIANDO'
                    canal.executar(con)
                    assert valor("SELECT conciliado FROM financeiro_extrato_bancario WHERE id=101")=='N'
                    incremental('bnc001',marcas['bnc001'])
                    canal.executar(con)
                    canal.executar(con)
                    sql.execute("SELECT TIPOES,CBCONTADOR,VALORMOV,MOVCONTADOR,ORIGEMCPART FROM armazem_bnc001 WHERE HISTMOV='SDX:101' ORDER BY MOVCONTADOR")
                    par=sql.fetchall()
                    print('Par recebido:',par)
                    assert len(par)==2 and par[1][4]==par[0][3] and [m[:2] for m in par]==[(143,12),(179,29)]
                    assert valor("SELECT bnc001_movcontador FROM financeiro_extrato_bancario WHERE id=101")==par[1][3]
                    assert valor("SELECT COUNT(*) FROM financeiro_extrato_conciliacoes_log")==2
                    assert valor("SELECT COUNT(*) FROM financeiro_extrato_bancario WHERE conciliado='S'")==2
                    assert php("quitacaoEstorno($p,1,'solicitar',77,'Bloqueio','',$v,6);echo 'OK';")=='NEGADO'
                    print('OK: transferencia, PIX direto, ambiguidades, incremental, repeticao e isolamento')
                return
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
