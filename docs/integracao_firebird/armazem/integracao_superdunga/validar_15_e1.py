"""Isolated E1 verification. No HTTP, queue or catalog DML."""
import json
import os
import sys
import ntpath
import re
from decimal import Decimal
from contextlib import ExitStack, closing
from pathlib import Path
from hashlib import sha256


def identidade(cur, lado, caminho):
    cur.execute('SELECT MON$DATABASE_NAME, CAST(MON$CREATION_DATE AS VARCHAR(80)), '
                'MON$ODS_MAJOR, MON$ODS_MINOR FROM MON$DATABASE')
    path, criado, major, minor = cur.fetchone()
    path = ntpath.normcase(ntpath.normpath(path.strip()))
    if path != ntpath.normcase(ntpath.normpath(caminho)):
        raise SystemExit('Arquivo inesperado: ' + lado)
    return sha256(f'{lado}|{path}|{criado.strip()}|{major}.{minor}'.encode()).hexdigest()


def normalizar(v):
    if isinstance(v, str):
        return v.rstrip(' ')
    if isinstance(v, float):
        return Decimal(str(v))
    return v


def ler(cur, cols, codigo, fonte='EST004'):
    if fonte not in ('EST004', 'SD_IVB_CONF_E1_EST004'):
        raise ValueError('Fonte inesperada.')
    cur.execute('SELECT ' + ', '.join(cols) +
                ' FROM ' + fonte + ' WHERE EMPRESA=? AND CODPRODUTO=?', (1, codigo))
    return [dict(zip(cols, row, strict=True)) for row in cur.fetchall()]


def comparar(a, b, spec, produtos, fonte='EST004'):
    cols = tuple(c for c in spec['colunas_destino'] if c not in ('REGIMPORT','REGSTAMP','REGDISAB'))
    if len(cols)!=255 or len(set(cols))!=255 or not all(re.fullmatch('[A-Z][A-Z0-9_]*', c) for c in cols):
        raise SystemExit('Lista de campos inesperada.')
    fontes = (*cols, 'REGIMPORT')
    erros = []
    bons = marcas = total = 0
    for codigo, ncm in sorted(produtos.items()):
        orig, dest = ler(a, fontes, codigo, fonte), ler(b, cols, codigo, fonte)
        if len(orig)!=1 or len(dest)!=1:
            print(codigo,'CHAVE principal/auxiliar',len(orig),len(dest))
            continue
        p, q = orig[0], dest[0]
        pn, qn = normalizar(p['NCM']), normalizar(q['NCM'])
        bons += pn==qn==ncm
        marcas += normalizar(p['REGIMPORT'])=='S'
        print(codigo,'esperado',ncm,'principal',pn,p['REGIMPORT'],'auxiliar',qn)
        for campo in cols:
            if normalizar(p[campo]) != normalizar(q[campo]):
                erros.append((codigo,campo))
            total += 1
    for codigo,campo in erros:
        print('DIVERGENTE',codigo,campo)
    print('NCM corretos:',bons,'/15 | S:',marcas,'/15 | campos comparados:',total,
          '| iguais:',total-len(erros),'| divergencias:',len(erros))
    return 2 if total!=3825 else int(bool(erros) or bons!=15 or marcas!=15)


def rastrear(cur, lado, produtos):
    view = 'SD_IVB_L_E1_EST004' if lado == 'principal' else 'SD_IVB_G_E1_EST004'
    cur.execute("""SELECT TRIM(v.RDB$RELATION_NAME), TRIM(f.RDB$BASE_FIELD)
        FROM RDB$RELATION_FIELDS f LEFT JOIN RDB$VIEW_RELATIONS v
        ON v.RDB$VIEW_NAME=f.RDB$RELATION_NAME AND v.RDB$VIEW_CONTEXT=f.RDB$VIEW_CONTEXT
        WHERE f.RDB$RELATION_NAME=? AND f.RDB$FIELD_NAME='NCM'""", (view,))
    print(view, 'origem NCM:', cur.fetchall())
    cur.execute("""SELECT LOCALTIMESTAMP, MON$SERVER_PID, MON$REMOTE_ADDRESS
        FROM MON$ATTACHMENTS WHERE MON$ATTACHMENT_ID=CURRENT_CONNECTION""")
    print('Relogio, PID e cliente:', *cur.fetchone())
    print('CODIGO | NCM BASE | NCM VIEW | MARCA | REGSTAMP')
    for codigo in sorted(produtos):
        cur.execute(f"""SELECT p.NCM, v.NCM, p.REGIMPORT, p.REGSTAMP, v.EMPRESA
            FROM EST004 p LEFT JOIN {view} v
            ON p.EMPRESA=v.EMPRESA AND p.CODPRODUTO=v.CODPRODUTO
            WHERE p.EMPRESA=1 AND p.CODPRODUTO=?""", (codigo,))
        rows = cur.fetchall()
        if len(rows)!=1:
            print(codigo,'linhas:',len(rows))
            continue
        base, lido, marca, stamp, empresa = rows[0]
        print(codigo, base, lido if empresa else 'fora', marca, stamp)


def main():
    if os.environ.get('COMPUTERNAME', '').upper() != 'SRVARM':
        raise SystemExit('Somente SRVARM.')
    root = Path(os.environ['ProgramFiles']) / 'SuperDungaIVBCadastrosE1Principal'
    import fdb
    raw = (root / 'ivb_mapa_campos.json').read_bytes()
    if sha256(raw).hexdigest() != '39c021bd1daff53ccdd61b1b1dacf036f8c6fe9fdd6b78e4df8521badf368a99':
        raise SystemExit('Mapa diferente do conferido.')
    spec = next(s for s in json.loads(raw.decode('utf-8-sig'))['cadastros'] if s['tabela']=='EST004')
    chaves = tuple(spec['chave'])
    cols = tuple(spec['colunas_destino'])
    if chaves != ('EMPRESA','CODPRODUTO') or len(cols)!=258 or 'NCM' not in cols:
        raise SystemExit('Contrato inesperado.')
    # Configuracao operacional fora do repositorio e do ZIP multiempresa.
    arquivo = Path(os.environ.get('IVB_CONF_E1_JSON') or
                   Path(os.environ['LOCALAPPDATA']) / 'IVB-conferencia-E1-local.json')
    config = json.loads(arquivo.read_text(encoding='utf-8-sig'))
    produtos, bancos = config['produtos'], config['bancos']
    if (len(produtos) != 15 or not all(re.fullmatch('[0-9]{6}', c) and
            re.fullmatch('[0-9]{8}', n) for c, n in produtos.items()) or
            [b[0] for b in bancos] != ['principal', 'auxiliar'] or
            not all(re.fullmatch('[a-f0-9]{64}', b[2]) for b in bancos)):
        raise SystemExit('Configuracao de conferencia invalida.')
    if sys.argv[1:] == ['--instalar-e1']:
        from instalar_conf_e1 import instalar_principal
        return instalar_principal(fdb, root, json.loads(raw.decode('utf-8-sig')), bancos, produtos, comparar)
    with ExitStack() as stack:
        cursores = []
        senha = sys.stdin.readline().strip()
        for lado, dsn, esperado in bancos:
            con = stack.enter_context(closing(fdb.connect(dsn=dsn,user='SYSDBA',password=senha,charset='UTF8')))
            con.begin(tpb=bytes((fdb.isc_tpb_version3,fdb.isc_tpb_read,fdb.isc_tpb_concurrency,fdb.isc_tpb_nowait)))
            stack.callback(con.rollback)
            cur = stack.enter_context(closing(con.cursor()))
            if identidade(cur,lado,dsn.split(':',1)[1]) != esperado:
                raise SystemExit('Identidade divergente: '+lado)
            cur.execute('SELECT MON$READ_ONLY FROM MON$TRANSACTIONS WHERE MON$TRANSACTION_ID=CURRENT_TRANSACTION')
            if cur.fetchone() != (1,):
                raise SystemExit('Transacao sem garantia de leitura.')
            print(lado, 'identidade OK | somente leitura')
            cursores.append(cur)
        if sys.argv[1:] == ['--rastrear']:
            for cur, (lado, _, _) in zip(cursores, bancos):
                rastrear(cur, lado, produtos)
            return 0
        return comparar(*cursores, spec, produtos)


if __name__ == '__main__':
    sys.exit(main())
