"""Disputa entre duas conexões independentes na cópia descartável do ensaio."""
from time import perf_counter
from unittest.mock import patch
import fdb
from quitacao_lj import gravar


def testar_vinculo(conectar, agente, banco, item):
    assert __debug__ and banco.name == 'SD_QUIT_TESTE.fdb'
    outro=conectar()
    try:
        c=outro.cursor()
        c.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        assert type(banco)(c.fetchone()[0]).resolve()==banco.resolve()
        if item['tipo']=='taxa':
            c.execute("UPDATE CR003 SET JUROS=JUROS WHERE EMPRESA=1 AND QTCRCONTADOR=?",
                      (int(item['itens'][0]['qtcrcontador']),))
        else:
            c.execute("UPDATE BNC001 SET VALORMOV=VALORMOV WHERE EMPRESA=1 AND MOVCONTADOR=?",
                      (int(item['despesa']['movcontador']),))
        assert c.rowcount==1
        try:
            gravar(agente,banco,item,6)
        except fdb.DatabaseError as erro:
            assert erro.args[1]==-913 and erro.args[2] in (335544336,335544345,335544451)
            assert not agente.main_transaction.active
            print('OK: conflito em',item['tipo'],'sem commit')
        else:
            raise AssertionError('Vínculo ocupado não bloqueou a operação')
    finally:
        outro.rollback()
        outro.close()


def testar_agente_primeiro(conectar, agente, banco, item):
    """Substitui a primeira baixa do ensaio; só o agente confirma na cópia."""
    assert __debug__ and banco.name=='SD_QUIT_TESTE.fdb'
    outro=conectar()
    original=fdb.Cursor.execute
    testes={}
    try:
        c=outro.cursor()
        c.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        assert type(banco)(c.fetchone()[0]).resolve()==banco.resolve()
        outro.rollback()
        def contador(proc):
            original(c,'EXECUTE PROCEDURE '+proc+'(1)')
            return c.fetchone()[0]+1

        def disputar(cur,sql,*args,**kwargs):
            retorno=original(cur,sql,*args,**kwargs)
            for tabela,proc in (('CR003','ST_QTCRLANC'),('BNC001','ST_MOVBANCARIO')):
                if not sql.startswith('INSERT INTO '+tabela):
                    continue
                tpb=fdb.TPB()
                tpb.lock_resolution=fdb.isc_tpb_nowait
                outro.begin(tpb=tpb)
                params=list(args[0])
                assert contador(proc)==params[0]
                # Outro título, mesmo contador calculado pela procedure do LJ.
                if tabela=='CR003':
                    params[1]=89463
                    params[-1]='TESTE CONCORRENCIA'
                else:
                    params[6]='TESTE CONCORRENCIA'
                    params[9]='89463'
                try:
                    original(c,sql,tuple(params))
                except fdb.DatabaseError as erro:
                    assert erro.args[1:3]==(-803,335544665),erro
                    testes[proc]=(sql,params)
                else:
                    raise AssertionError('Contador duplicado em '+tabela)
                finally:
                    outro.rollback()
            return retorno

        with patch.object(fdb.Cursor,'execute',disputar):
            gravar(agente,banco,item,6)
        assert len(testes)==2
        for proc,(sql,params) in testes.items():
            novo=contador(proc)
            assert novo==params[0]+1
            params[0]=novo
            c.execute(sql,tuple(params))
            assert c.rowcount==1
            outro.rollback()
            print('OK:',proc,'colisao -803; nova consulta apos commit aceitou o proximo contador')
    finally:
        outro.close()


def testar(conectar, agente, banco, item):
    assert __debug__ and banco.name == 'SD_QUIT_TESTE.fdb'
    outro = conectar()
    try:
        def iniciar():
            tpb = fdb.TPB()
            tpb.lock_resolution = fdb.isc_tpb_nowait
            outro.begin(tpb=tpb)
            c = outro.cursor()
            c.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
            if type(banco)(c.fetchone()[0]).resolve() != banco.resolve():
                raise RuntimeError('Copia divergente')
            return c

        tabelas = {'CR001':'CRCONTADOR','CR003':'QTCRCONTADOR','BNC001':'MOVCONTADOR'}
        def foto():
            c = iniciar()
            c.execute('SELECT STATUS,VLRPAGO,VLRRESTANTE,REGSTAMP FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=?',
                      (int(item['CRCONTADOR']),))
            resultado = [c.fetchone()]
            for tab in ('CR003','BNC001'):
                c.execute('SELECT COUNT(*), MAX('+tabelas[tab]+') FROM '+tab+' WHERE EMPRESA=1')
                resultado.append(c.fetchone())
            outro.rollback()
            return resultado

        def conflito(fn, contexto):
            inicio = perf_counter()
            try:
                fn()
            except fdb.DatabaseError as e:
                print(contexto, e.args[1:], round((perf_counter()-inicio)*1000,1),'ms')
                if not any(x in str(e).lower() for x in ('lock conflict','deadlock','concurrent','unique','primary key')):
                    raise
            else:
                raise AssertionError('Sem bloqueio: '+contexto)

        antes = foto()
        def tentar():
            gravar(agente,banco,item,6)

        cr=int(item['CRCONTADOR'])
        c=iniciar()
        c.execute('UPDATE CR001 SET STATUS=STATUS WHERE EMPRESA=1 AND CRCONTADOR=?',(cr,))
        conflito(tentar,'Mesmo título ocupado')
        outro.rollback()
        assert foto()==antes and not agente.main_transaction.active

        original = fdb.Cursor.execute
        class Reverter(Exception):
            pass

        def independentes(c):
            for tab,pk in tabelas.items():
                original(c,'SELECT FIRST 1 '+pk+' FROM '+tab+' WHERE EMPRESA=1 AND '+pk+'<>? ORDER BY '+pk,(cr,))
                chave=c.fetchone()[0]
                original(c,'UPDATE '+tab+' SET '+pk+'='+pk+' WHERE EMPRESA=1 AND '+pk+'=?',(chave,))
                assert c.rowcount==1
                print(tab,'escrita em outro registro OK')

        def durante(c,sql,*args,**kwargs):
            ret = original(c,sql,*args,**kwargs)
            if sql.startswith('INSERT INTO BNC001'):
                if not outro.main_transaction.active:
                    independentes(iniciar())
                    outro.rollback()
                    escritor=iniciar()
                    conflito(lambda: original(escritor,'UPDATE CR001 SET STATUS=STATUS WHERE EMPRESA=1 AND CRCONTADOR=?',(cr,)),
                             'Agente mantém só o título em uso')
                    outro.rollback()
                raise Reverter()
            return ret

        for outro_primeiro in (True,False):
            if outro_primeiro:
                independentes(iniciar())
            with patch.object(fdb.Cursor,'execute',durante):
                try:
                    tentar()
                except Reverter:
                    pass
                else:
                    raise AssertionError('Ponto de disputa nao atingido')
            if outro.main_transaction.active:
                outro.rollback()
            assert foto()==antes and not agente.main_transaction.active

        # A outra conexão ganha a PK entre o MAX+1 e o INSERT do agente.
        for tabela in ('CR003','BNC001'):
            escritor=iniciar()
            def ocupar(cur,sql,*args,**kwargs):
                if sql.startswith('INSERT INTO '+tabela):
                    original(escritor,sql,*args,**kwargs)
                    assert escritor.rowcount==1
                return original(cur,sql,*args,**kwargs)
            with patch.object(fdb.Cursor,'execute',ocupar):
                conflito(tentar,'Colisão de contador '+tabela)
            outro.rollback()
            assert foto()==antes and not agente.main_transaction.active
        print('OK: rollback apos disputa e estado original preservado')
    finally:
        outro.close()
