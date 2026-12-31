"""Disputa entre duas conexões independentes na cópia descartável do ensaio."""
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier
from time import perf_counter
from unittest.mock import patch
import fdb
from quitacao_lj import CONTADORES, gravar, proximo, unico


def testar_reservas(conectar, banco):
    assert __debug__ and banco.name == 'SD_QUIT_TESTE.fdb'
    barreira = Barrier(2, timeout=30)

    def reservar(agente):
        con = conectar()
        try:
            c = con.cursor()
            nome, = unico(c, 'SELECT MON$DATABASE_NAME FROM MON$DATABASE')
            assert type(banco)(nome).resolve() == banco.resolve()
            ids = {t: [] for t in CONTADORES}
            for i in range(250):
                barreira.wait()
                for tabela, (_, proc, _) in CONTADORES.items():
                    if agente:
                        numero = proximo(c, tabela)
                    else:
                        numero = unico(c, 'EXECUTE PROCEDURE '+proc+'(1)')[0]+1
                    ids[tabela].append(numero)
                if i % 2:
                    con.commit()
                else:
                    con.rollback()
            return ids
        finally:
            con.close()

    with ThreadPoolExecutor(max_workers=2) as pool:
        lj, agente = pool.map(reservar, (False, True))
    for tabela in CONTADORES:
        ids = lj[tabela]+agente[tabela]
        assert len(set(ids)) == 500 and max(ids)-min(ids) == 499
        print(tabela, '500 reservas concorrentes únicas com commit e rollback')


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
    tabelas={'CR003':'ST_QTCRLANC','BNC001':'ST_MOVBANCARIO'}
    try:
        c=outro.cursor()
        c.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        assert type(banco)(c.fetchone()[0]).resolve()==banco.resolve()
        outro.rollback()
        def contador(proc):
            original(c,'EXECUTE PROCEDURE '+proc+'(1)')
            return c.fetchone()[0]+1

        class Reverter(Exception):
            pass

        def disputar(cur,sql,*args,**kwargs):
            for tabela,proc in tabelas.items():
                if not sql.startswith('INSERT INTO '+tabela):
                    continue
                if not lj_primeiro:
                    retorno=original(cur,sql,*args,**kwargs)
                    reservas[proc]=contador(proc)
                params=list(args[0])
                assert reservas[proc]==params[0]+(-1 if lj_primeiro else 1)
                pares[proc]=(reservas[proc],params[0])
                params[0]=reservas[proc]
                if tabela=='CR003':
                    params[1]=89463
                    params[-1]='TESTE CONCORRENCIA'
                else:
                    params[6]='TESTE CONCORRENCIA'
                    params[9]='89463'
                original(c,sql,tuple(params))
                assert c.rowcount==1
                if lj_primeiro:
                    retorno=original(cur,sql,*args,**kwargs)
                    if tabela=='BNC001':
                        raise Reverter()
                return retorno
            return original(cur,sql,*args,**kwargs)

        anteriores={}
        for lj_primeiro in (True,False):
            tpb=fdb.TPB()
            tpb.lock_resolution=fdb.isc_tpb_nowait
            outro.begin(tpb=tpb)
            reservas={p:contador(p) for p in tabelas.values()} if lj_primeiro else {}
            pares={}
            with patch.object(fdb.Cursor,'execute',disputar):
                try:
                    gravar(agente,banco,item,6)
                    assert not lj_primeiro
                except Reverter:
                    assert lj_primeiro and not agente.main_transaction.active
            assert len(pares)==2
            for proc,par in pares.items():
                assert min(par)>anteriores.get(proc,0)
                anteriores[proc]=max(par)
                print('OK:',proc,'LJ/agente',par,'sem colisão')
            outro.rollback()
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

        # Escritor que ignora a reserva: a PK ainda precisa proteger a operação.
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
