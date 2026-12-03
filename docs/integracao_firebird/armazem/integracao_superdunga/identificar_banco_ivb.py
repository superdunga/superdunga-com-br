"""Read the exact Firebird path and fingerprint; never create or modify a database."""

import argparse
from contextlib import closing
import getpass
from pathlib import Path
import re
import json

from gravar_cadastros_producao_ivb import identidade


def main():
    import fdb

    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('lado', choices=('principal', 'auxiliar'))
    parser.add_argument('host')
    parser.add_argument('caminho')
    parser.add_argument('fbclient', type=Path)
    parser.add_argument('usuario')
    args = parser.parse_args()
    if (not re.fullmatch(r'[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?', args.host)
            or not re.fullmatch(r'[A-Za-z]:\\[^"\r\n]+\.FDB', args.caminho, re.I)):
        parser.error('Informe o host e o caminho absoluto .FDB.')
    fdb.load_api(str(args.fbclient.resolve(strict=True)))
    with closing(fdb.connect(dsn=f'{args.host}/3050:{args.caminho}', user=args.usuario, charset='UTF8',
                             password=getpass.getpass('Senha da conta autorizada: '))) as con:
        con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        try:
            with closing(con.cursor()) as cur:
                resultado = identidade(cur, args.lado, args.caminho)
        finally:
            con.rollback()
    print(json.dumps(dict(lado=args.lado, host=args.host, caminho=args.caminho, identidade=resultado)))


if __name__ == '__main__':
    main()
