"""Manutenção do principal SRVARM. Sem argumentos: somente diagnóstico."""
import argparse
import os
from pathlib import Path

import fdb
from quitacao_lj import CONTADORES, exigir, unico

BANCO = Path(r'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB')


def fonte(campo, tabela, seq=None):
    consulta = f'SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA = :PARAMEMPRESA INTO :ZULTIMO;'
    if not seq:
        return 'BEGIN /* Procedure Text */ ' + consulta + ' END'
    return f"""BEGIN
        IF (PARAMEMPRESA = 1) THEN
            ZULTIMO = (NEXT VALUE FOR {seq}) - 1;
        ELSE
            {consulta}
        END"""


def diagnosticar(c):
    estados = {}
    for tabela, (campo, proc, seq) in CONTADORES.items():
        sql, = unico(c, """SELECT RDB$PROCEDURE_SOURCE FROM RDB$PROCEDURES
            WHERE RDB$PROCEDURE_NAME=? AND RDB$PACKAGE_NAME IS NULL
            AND RDB$PROCEDURE_INPUTS=1 AND RDB$PROCEDURE_OUTPUTS=1
            AND ((RDB$PROCEDURE_TYPE=0 AND RDB$VALID_BLR IS NULL)
                 OR (RDB$PROCEDURE_TYPE=2 AND RDB$VALID_BLR=1))
            AND RDB$SQL_SECURITY IS NULL""", (proc,))
        c.execute("""SELECT TRIM(P.RDB$PARAMETER_NAME),P.RDB$PARAMETER_TYPE,
            F.RDB$FIELD_TYPE,F.RDB$FIELD_SCALE FROM RDB$PROCEDURE_PARAMETERS P
            JOIN RDB$FIELDS F ON F.RDB$FIELD_NAME=P.RDB$FIELD_SOURCE
            WHERE P.RDB$PROCEDURE_NAME=? AND P.RDB$PACKAGE_NAME IS NULL
            AND P.RDB$DEFAULT_SOURCE IS NULL AND COALESCE(P.RDB$NULL_FLAG,0)=0
            ORDER BY P.RDB$PARAMETER_TYPE""", (proc,))
        exigir(c.fetchall()==[('PARAMEMPRESA',0,8,0),('ZULTIMO',1,8,0)],
               'Assinatura inesperada: '+proc)
        exigir(not unico(c, """SELECT COUNT(*) FROM RDB$DEPENDENCIES
            WHERE RDB$DEPENDED_ON_TYPE=5 AND RDB$DEPENDED_ON_NAME=?""",(proc,))[0],
            'Revisar consumidores internos: '+proc)
        maior, = unico(c, f'SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA=1')
        exigir(maior and 0 < maior < 2147483647, 'Faixa inválida: '+tabela)
        c.execute("""SELECT RDB$INITIAL_VALUE,RDB$GENERATOR_INCREMENT FROM RDB$GENERATORS
            WHERE RDB$GENERATOR_NAME=?""",(seq,))
        gerador = c.fetchone()
        esperado = fonte(campo,tabela,seq if gerador else None)
        exigir((sql or '').upper().split()==esperado.upper().split(), 'Fonte inesperada: '+proc)
        atual = None
        if gerador:
            atual, = unico(c, f'SELECT GEN_ID({seq},0) FROM RDB$DATABASE')
            exigir(gerador[1]==1 and maior <= atual < 2147483647, 'Sequência inválida: '+seq)
            unico(c, """SELECT 1 FROM RDB$DEPENDENCIES WHERE RDB$DEPENDENT_NAME=?
                AND RDB$DEPENDENT_TYPE=5 AND RDB$DEPENDED_ON_NAME=? AND RDB$DEPENDED_ON_TYPE=14""",(proc,seq))
            unico(c, """SELECT DISTINCT 1 FROM RDB$USER_PRIVILEGES WHERE RDB$USER=?
                AND RDB$USER_TYPE=5 AND RDB$RELATION_NAME=? AND RDB$OBJECT_TYPE=14
                AND RDB$PRIVILEGE='G'""",(proc,seq))
        estados[tabela] = (maior, atual, gerador)
        print(tabela, proc, 'maior:', maior, 'reservado:', atual)
    exigir(len({v[1] is None for v in estados.values()})==1, 'Instalação parcial')
    return estados


def _ddl(con, estados, reverter):
    for tabela, (campo, proc, seq) in CONTADORES.items():
        maior, atual, gerador = estados[tabela]
        if reverter:
            exigir(gerador and atual==maior==gerador[0]-1, 'Reserva já utilizada: '+seq)
        else:
            exigir(not gerador, 'Já instalado: '+seq)
            con.execute_immediate(f'CREATE SEQUENCE {seq} START WITH {maior+1}')
        con.execute_immediate(f'ALTER PROCEDURE {proc} (PARAMEMPRESA INTEGER) '
                              'RETURNS (ZULTIMO INTEGER) AS '+fonte(campo,tabela,None if reverter else seq))
        if reverter:
            con.execute_immediate(f'DROP SEQUENCE {seq}')
        else:
            con.execute_immediate(f'GRANT USAGE ON SEQUENCE {seq} TO PROCEDURE {proc}')


def executar(con, banco, acao):
    exigir(not con.main_transaction.active, 'Exige conexão dedicada')
    try:
        if acao == 'diagnostico':
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        c = con.cursor()
        nome, modo, versao, usuario = unico(c, """SELECT MON$DATABASE_NAME, MON$SHUTDOWN_MODE,
            RDB$GET_CONTEXT('SYSTEM','ENGINE_VERSION'), CURRENT_USER FROM MON$DATABASE""")
        exigir(Path(nome).resolve()==banco and versao.startswith('4.') and usuario.strip()=='SYSDBA',
               'Banco, versão ou usuário inesperado')
        print(nome, versao, 'modo:', modo)
        estados = diagnosticar(c)
        if acao == 'diagnostico':
            return
        exigir(acao in ('instalar','reverter') and modo==2, 'Exige manutenção single-user')
        exigir(not unico(c, """SELECT COUNT(*) FROM MON$ATTACHMENTS WHERE MON$SYSTEM_FLAG=0
            AND MON$ATTACHMENT_ID<>CURRENT_CONNECTION""")[0], 'Conexões concorrentes')
        _ddl(con, estados, acao=='reverter')
        con.commit()
        print('COMMIT DDL. Conferindo antes da liberação.')
        final = diagnosticar(c)
        for tabela,(maior, atual, _) in final.items():
            exigir(maior==estados[tabela][0] and atual==(maior if acao=='instalar' else None),
                   'Não liberar: revisar '+tabela)
        print('Estrutura conferida. Nenhuma baixa executada.')
    finally:
        if con.main_transaction.active:
            con.rollback()


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('acao', nargs='?', default='diagnostico', choices=['diagnostico','instalar','reverter'])
    parser.add_argument('--janela-aprovada-com-backup', action='store_true')
    args = parser.parse_args()
    exigir(args.acao=='diagnostico' or args.janela_aprovada_com_backup, 'Falta confirmar janela e backup')
    exigir(os.environ.get('COMPUTERNAME','').upper()=='SRVARM' and BANCO.resolve()==BANCO
           and BANCO.stat().st_nlink==1, 'Somente principal SRVARM')
    senha = os.environ.pop('ISC_PASSWORD', None)
    exigir(senha, 'Credencial da sessão ausente')
    con = fdb.connect(dsn='localhost/3050:'+str(BANCO), user='SYSDBA', password=senha,
                      charset='WIN1252', no_db_triggers=True)
    try:
        executar(con,BANCO,args.acao)
    finally:
        con.close()
