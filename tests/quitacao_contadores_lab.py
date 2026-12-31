"""Somente na cópia recém-criada pelo ensaio, antes de conectar outros clientes."""
from pathlib import Path
from quitacao_lj import CONTADORES, exigir, unico


def instalar(con, banco):
    exigir(not con.main_transaction.active and banco.name in ('SD_QUIT_TESTE.fdb','SD_QUIT_ARM.fdb')
           and not banco.is_symlink() and banco.stat().st_nlink == 1, 'Cópia inválida')
    c = con.cursor()
    try:
        nome, = unico(c, 'SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        exigir(Path(nome).resolve() == banco.resolve(), 'Destino inesperado')
        for tabela, (campo, proc, seq) in CONTADORES.items():
            fonte, = unico(c, 'SELECT RDB$PROCEDURE_SOURCE FROM RDB$PROCEDURES WHERE RDB$PROCEDURE_NAME=?', (proc,))
            original = f"""begin /* Procedure Text */ select max({campo}) from {tabela}
                where Empresa = :ParamEmpresa into :zUltimo; end"""
            exigir((fonte or '').upper().split() == original.upper().split(), 'Procedure não reconhecida: '+proc)
            maior, = unico(c, f'SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA=1')
            exigir(maior and 0 < maior < 2147483647, 'Faixa inválida')
            # CREATE, nunca RESTART: uma segunda instalação não pode rebobinar IDs.
            con.execute_immediate(f'CREATE SEQUENCE {seq} START WITH {maior + 1}')
            con.execute_immediate(f"""ALTER PROCEDURE {proc} (PARAMEMPRESA INTEGER)
                RETURNS (ZULTIMO INTEGER) AS
                BEGIN
                  IF (PARAMEMPRESA = 1) THEN
                    ZULTIMO = (NEXT VALUE FOR {seq}) - 1;
                  ELSE
                    SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA = :PARAMEMPRESA INTO :ZULTIMO;
                END""")
            con.execute_immediate(f'GRANT USAGE ON SEQUENCE {seq} TO PROCEDURE {proc}')
        con.commit()
    except Exception:
        con.rollback()
        raise
