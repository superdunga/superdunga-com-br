"""Read the Armazem auxiliary stock used in an IVB preview."""

import argparse
import getpass
import json
import os
import sys
from contextlib import closing


DSN_AUXILIAR_ARMAZEM = r'192.168.2.140:C:\Administrativo\data\ESTOQUE.FDB'
EMPRESA_FIREBIRD = 1

# Match the IVB lookup, not the general stock screen (which subtracts reserves).
SQL_ESTOQUE_IVB = """
    SELECT E.DESCPRODUTO, (
        SELECT S.ZTOTALESTOQUE
        FROM SP_CALCESTOQUE_LOJA(E.EMPRESA, '01.01.3000', '01.01.1000', E.CODPRODUTO) S
    )
    FROM EST004 E
    WHERE E.EMPRESA = ? AND E.CODPRODUTO = ?
"""


def consultar_estoque(con, codigos):
    import fdb

    codigos = list(dict.fromkeys(codigo.strip() for codigo in codigos))
    if not codigos or not all(codigos):
        raise ValueError('Informe pelo menos um codigo de produto nao vazio.')

    con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
    cursor = con.cursor()
    try:
        produtos = []
        for codigo in codigos:
            cursor.execute(SQL_ESTOQUE_IVB, (EMPRESA_FIREBIRD, codigo))
            linha = cursor.fetchone()
            descricao, estoque = linha if linha is not None else (None, None)
            if linha is None:
                situacao = 'produto_nao_encontrado'
            elif estoque is None:
                situacao = 'saldo_indisponivel'
            else:
                situacao = 'consultado'
            produtos.append({
                'codigo': codigo,
                'descricao': descricao.rstrip() if descricao is not None else None,
                'estoque_ivb': format(estoque, 'f') if estoque is not None else None,
                'situacao': situacao,
            })
        return {'empresa_firebird': EMPRESA_FIREBIRD, 'origem': 'auxiliar_armazem', 'produtos': produtos}
    finally:
        try:
            cursor.close()
        finally:
            con.rollback()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--usuario', required=True, help='Usuario do Firebird auxiliar')
    parser.add_argument('codigos', nargs='+', help='Codigos dos produtos, incluindo zeros iniciais')
    args = parser.parse_args()

    import fdb

    senha = os.environ.get('IVB_FIREBIRD_AUXILIAR_SENHA') or getpass.getpass('Senha Firebird auxiliar: ')
    try:
        with closing(fdb.connect(dsn=DSN_AUXILIAR_ARMAZEM, user=args.usuario,
                                 password=senha, charset='UTF8')) as con:
            resultado = consultar_estoque(con, args.codigos)
    except (fdb.DatabaseError, ValueError) as erro:
        print(f'Falha na consulta de estoque do auxiliar: {erro}', file=sys.stderr)
        return 1
    print(json.dumps(resultado, indent=2))
    return 0


if __name__ == '__main__':
    sys.exit(main())
