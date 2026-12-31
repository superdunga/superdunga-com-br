"""Ensaio interativo offline. Empacotar com os módulos de laboratório."""
import os
import sys
import time
from pathlib import Path

import fdb
from rastrear_lj_copia import BANCO, credencial, conexoes
from quitacao_lj import CONTADORES, exigir, gravar, unico
from quitacao_contadores_lab import instalar


def conferir(c, banco, lj_preparado=False):
    nome, = unico(c, 'SELECT MON$DATABASE_NAME FROM MON$DATABASE')
    exigir(Path(nome).resolve() == banco, 'Banco incorreto')
    falhas = []
    for cr, titulo, valor, chave in [(89441,'P137426/A','14.03','44921'),
                                      (89463,'P137455/A','32.86','44922')]:
        c.execute("""SELECT TITULO,VLRRESTANTE,STATUS,CMCONTADOR,CHAVEINTEGRACAO,DTVENC,
            CASE WHEN TITULO=? THEN 1 ELSE 0 END,
            CASE WHEN VLRRESTANTE=? THEN 1 ELSE 0 END,
            CASE WHEN STATUS='AB' THEN 1 ELSE 0 END,
            CASE WHEN CMCONTADOR=14 THEN 1 ELSE 0 END,
            CASE WHEN CHAVEINTEGRACAO=? THEN 1 ELSE 0 END,
            CASE WHEN DTVENC=DATE '2026-12-24' THEN 1 ELSE 0 END
            FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=?""", (titulo,valor,chave,cr))
        linhas = c.fetchall()
        erros = []
        if len(linhas) != 1:
            erros.append('CR001: %d registros' % len(linhas))
        else:
            campos = ('TITULO','VLRRESTANTE','STATUS','CMCONTADOR','CHAVEINTEGRACAO','DTVENC')
            esperado = (titulo,valor,'AB',14,chave,'2026-12-24')
            for campo, atual, alvo, ok in zip(campos, linhas[0][:6], esperado, linhas[0][6:]):
                if lj_preparado and cr == 89463 and campo == 'STATUS' and atual == 'EP':
                    print('CR 89463 STATUS=EP | reservado ao LJ de teste')
                    continue
                if not ok:
                    erros.append(f'{campo}={atual!r} esperado={alvo}')
        c.execute('SELECT COUNT(*) FROM CR003 WHERE EMPRESA=1 AND CRCONTADOR=?',(cr,))
        baixas, = c.fetchone()
        if baixas:
            erros.append(f'CR003: {baixas} baixas existentes')
        print('CR', cr, ' | '.join(erros) or 'OK', flush=True)
        if erros:
            falhas.append(str(cr))
    exigir(not falhas, 'Ensaio bloqueado: ' + ', '.join(falhas))


def preparar(con, banco):
    c = con.cursor()
    conferir(c,banco)
    exigir(unico(c, """SELECT COUNT(*) FROM MON$ATTACHMENTS WHERE MON$SYSTEM_FLAG=0
        AND MON$ATTACHMENT_ID<>CURRENT_CONNECTION""")[0] == 0,
        'Feche apenas o LJ de teste e aguarde o fim do Trace da copia.')
    n, = unico(c, """SELECT COUNT(*) FROM RDB$GENERATORS
        WHERE RDB$GENERATOR_NAME IN ('SD_QUIT_E1_QTCR','SD_QUIT_E1_MOV')""")
    con.rollback()
    if not n:
        instalar(con,banco)
    validar_contadores(con)


def validar_contadores(con):
    c = con.cursor()
    for tabela,(campo,proc,seq) in CONTADORES.items():
        unico(c, """SELECT DISTINCT 1 FROM RDB$DEPENDENCIES WHERE RDB$DEPENDENT_TYPE=5
            AND RDB$DEPENDENT_NAME=? AND RDB$DEPENDED_ON_TYPE=14 AND RDB$DEPENDED_ON_NAME=?""",
            (proc,seq))
        print(tabela, proc, seq, 'OK')
    con.rollback()


def disputar(con, banco, aguardar, lj_preparado=False):
    c = con.cursor()
    conferir(c,banco,lj_preparado)
    stamp, = unico(c,'SELECT REGSTAMP FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=89441')
    con.rollback()
    item = dict(tipo='baixa',empresa_id=1,origem='CIELO_API_OUTROS',CMCONTADOR=14,
                CRCONTADOR=89441,recebimento_id=44921,id=89441,estado='ENVIANDO',
                data_prevista='2026-12-24',conta_credito=12,containterm=12,
                bruto='14.03',taxa='0.11',liquido='13.92',regstamp=stamp.isoformat())

    class TransacaoEnsaio:
        # Intercepta somente o commit final do agente. Nunca confirma a baixa dele.
        def __getattr__(self, nome):
            return getattr(con,nome)

        def commit(self):
            try:
                q,m = unico(c, """SELECT B.QTCRCONTADOR,M.MOVCONTADOR FROM CR003 B
                    JOIN BNC001 M ON M.EMPRESA=B.EMPRESA AND M.HISTMOV=B.OBSBAIXA
                    WHERE B.EMPRESA=1 AND B.CRCONTADOR=89441 AND B.OBSBAIXA='SDQ:89441'""")
                print('AGENTE ABERTO CR 89441 | CR003',q,'BNC001',m,flush=True)
                aguardar(c,q,m)
            finally:
                con.rollback()
                print('ROLLBACK AGENTE')

    gravar(TransacaoEnsaio(),banco,item,6)
    unico(c,"""SELECT 1 FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=89441
        AND STATUS='AB' AND VLRRESTANTE=14.03 AND REGSTAMP=?
        AND NOT EXISTS(SELECT 1 FROM CR003 WHERE EMPRESA=1 AND CRCONTADOR=89441)
        AND NOT EXISTS(SELECT 1 FROM BNC001 WHERE EMPRESA=1 AND HISTMOV='SDQ:89441')""",(stamp,))
    print('CR 89441 restaurado e conferido')


def aguardar_lj(c,q,m):
    print('Ate 900 segundos para o LJ de teste baixar apenas P137455/A, R$ 32,86, conta 12.', flush=True)
    for _ in range(900):
        time.sleep(1)
        c.execute("""SELECT B.QTCRCONTADOR,M.MOVCONTADOR FROM CR001 R
            JOIN CR003 B ON B.EMPRESA=R.EMPRESA AND B.CRCONTADOR=R.CRCONTADOR
            JOIN BNC001 M ON M.EMPRESA=B.EMPRESA AND M.NUMDOCORIGEM='89463'
            WHERE R.EMPRESA=1 AND R.CRCONTADOR=89463 AND R.STATUS='QT'
            AND R.VLRRESTANTE=0 AND R.VLRPAGO=32.86 AND B.VLRRECEBIDO=32.86
            AND B.CONTACAIXA=12 AND M.CBCONTADOR=12 AND M.VALORMOV=32.86
            AND M.TIPOMOV='C' AND M.TIPODOCORIGEM='RECEB'""")
        rows=c.fetchall()
        if rows:
            print('LJ CR 89463 | CR003 e BNC001:',rows)
            exigir(len(rows)==1 and rows[0][0]>q and rows[0][1]>m,'Revisar identificadores')
            return
    raise RuntimeError('Sem confirmacao completa do LJ. Conferir antes de repetir.')


def main():
    exigir(os.environ.get('COMPUTERNAME','').upper()=='SRVARM' and BANCO.resolve()==BANCO
           and BANCO.stat().st_nlink==1 and not BANCO.samefile(BANCO.with_name('ESTOQUE.FDB')),
           'Destino recusado')
    def abrir():
        return fdb.connect(dsn='localhost/3050:'+str(BANCO),user='SYSDBA',
                           password=credencial(),charset='WIN1252',no_db_triggers=True)
    exigir(sys.argv[1:] in ([], ['--retomar']), 'Opcao invalida')
    if not sys.argv[1:]:
        con=abrir()
        try:
            preparar(con,BANCO)
        finally:
            con.close()
        input('Abra o LJ_TESTE, login, localize P137455/A SEM baixar. Enter para iniciar o agente: ')
    con=abrir()
    try:
        c = con.cursor()
        pid, ids = conexoes(c,mostrar=True)
        if sys.argv[1:]:
            exigir((pid,ids)==(11492,{3288432,3288433}), 'Sessao do LJ mudou; revalidar')
            c.execute("""SELECT COUNT(*) FROM BNC001 WHERE EMPRESA=1 AND
                (HISTMOV='SDQ:89441' OR (TIPODOCORIGEM='RECEB' AND NUMDOCORIGEM IN ('89441','89463')))""")
            exigir(c.fetchone()[0]==0,'Movimento existente na BNC001; revisar')
        conferir(c,BANCO,lj_preparado=bool(sys.argv[1:]))
        con.rollback()
        validar_contadores(con)
        disputar(con,BANCO,aguardar_lj,lj_preparado=bool(sys.argv[1:]))
    finally:
        con.close()


if __name__=='__main__':
    main()
