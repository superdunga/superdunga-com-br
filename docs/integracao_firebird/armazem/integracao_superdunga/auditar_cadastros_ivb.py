"""Compare company 1 IVB catalog metadata without writing to either Firebird."""

import argparse
import getpass
import hashlib
import json
import os


# Catalog import flags enabled in the current Armazem IVB configuration.
TABELAS = (
    'EST002', 'EST003', 'EST017', 'EST004', 'EST021', 'EST038', 'EST018',
    'CR002', 'REP003', 'REP004', 'CP003', 'EST001', 'CR004', 'CP002',
)
TABELAS_OPCIONAIS = ('REP001', 'BNC003', 'BNC004', 'BNC002', 'BNC005', 'BNC008', 'BNC014')


def auditar(con, codigo, incluir_opcionais=False, somente_esquema=False):
    con.begin(tpb=_tpb_leitura())
    cursor = con.cursor()
    tabelas = {}
    for nome in TABELAS + (TABELAS_OPCIONAIS if incluir_opcionais else ()):
        cursor.execute('''
            SELECT TRIM(r.RDB$FIELD_NAME), f.RDB$FIELD_TYPE, f.RDB$FIELD_SUB_TYPE,
                   f.RDB$FIELD_LENGTH, f.RDB$CHARACTER_LENGTH, f.RDB$FIELD_PRECISION,
                   f.RDB$FIELD_SCALE, r.RDB$NULL_FLAG, f.RDB$NULL_FLAG
            FROM RDB$RELATION_FIELDS r
            JOIN RDB$FIELDS f ON f.RDB$FIELD_NAME = r.RDB$FIELD_SOURCE
            WHERE r.RDB$RELATION_NAME = ?
        ''', (nome,))
        colunas = {linha[0]: list(linha[1:]) for linha in cursor.fetchall()}
        if not colunas:
            tabelas[nome] = None
            continue
        cursor.execute('''
            SELECT TRIM(c.RDB$CONSTRAINT_TYPE), TRIM(c.RDB$CONSTRAINT_NAME),
                   TRIM(s.RDB$FIELD_NAME), TRIM(p.RDB$RELATION_NAME),
                   TRIM(ps.RDB$FIELD_NAME)
            FROM RDB$RELATION_CONSTRAINTS c
            JOIN RDB$INDEX_SEGMENTS s ON s.RDB$INDEX_NAME = c.RDB$INDEX_NAME
            LEFT JOIN RDB$REF_CONSTRAINTS ref ON ref.RDB$CONSTRAINT_NAME = c.RDB$CONSTRAINT_NAME
            LEFT JOIN RDB$RELATION_CONSTRAINTS p ON p.RDB$CONSTRAINT_NAME = ref.RDB$CONST_NAME_UQ
            LEFT JOIN RDB$INDEX_SEGMENTS ps ON ps.RDB$INDEX_NAME = p.RDB$INDEX_NAME
                AND ps.RDB$FIELD_POSITION = s.RDB$FIELD_POSITION
            WHERE c.RDB$RELATION_NAME = ?
              AND c.RDB$CONSTRAINT_TYPE IN ('PRIMARY KEY', 'UNIQUE', 'FOREIGN KEY')
            ORDER BY c.RDB$CONSTRAINT_NAME, s.RDB$FIELD_POSITION
        ''', (nome,))
        chaves = {}
        for tipo, restricao, campo, destino, campo_destino in cursor.fetchall():
            chaves.setdefault(restricao, (tipo, []))[1].append([campo, destino, campo_destino])
        tabelas[nome] = {
            'colunas': colunas,
            'chaves': sorted([tipo, campos] for tipo, campos in chaves.values()),
        }
        if somente_esquema:
            cursor.execute('''
                SELECT TRIM(RDB$TRIGGER_NAME), RDB$TRIGGER_TYPE, RDB$TRIGGER_SEQUENCE,
                       RDB$TRIGGER_INACTIVE, RDB$TRIGGER_SOURCE
                FROM RDB$TRIGGERS
                WHERE RDB$RELATION_NAME = ? AND COALESCE(RDB$SYSTEM_FLAG, 0) = 0
            ''', (nome,))
            tabelas[nome]['gatilhos'] = {
                gatilho: [tipo, ordem, bool(inativo),
                          hashlib.sha256(fonte.replace('\r\n', '\n').strip().encode('utf-8')).hexdigest()
                          if fonte is not None else None]
                for gatilho, tipo, ordem, inativo, fonte in cursor.fetchall()
            }
    produto = None
    est004 = tabelas['EST004']
    if not somente_esquema and est004 and {'EMPRESA', 'CODPRODUTO', 'DESCPRODUTO'} <= est004['colunas'].keys():
        cursor.execute('''
            SELECT TRIM(DESCPRODUTO) FROM EST004 WHERE EMPRESA = ? AND CODPRODUTO = ?
        ''', (1, codigo))
        produto = [linha[0] for linha in cursor.fetchall()]
    return {'empresa': 1, 'codigo_produto': codigo, 'produto': produto, 'tabelas': tabelas}


def _tpb_leitura():
    import fdb

    return fdb.ISOLATION_LEVEL_READ_COMMITED_RO


def comparar(principal, auxiliar):
    if principal['empresa'] != auxiliar['empresa'] or principal['codigo_produto'] != auxiliar['codigo_produto']:
        raise ValueError('As coletas devem usar a mesma empresa e o mesmo produto.')
    tabelas = {}
    nomes = principal['tabelas'].keys()
    if nomes != auxiliar['tabelas'].keys() or nomes not in (set(TABELAS), set(TABELAS + TABELAS_OPCIONAIS)):
        raise ValueError('As coletas devem usar o mesmo conjunto de tabelas do IVB.')
    for nome in nomes:
        origem = principal['tabelas'][nome]
        destino = auxiliar['tabelas'][nome]
        if origem is None or destino is None:
            tabelas[nome] = {'ausente_no_principal': origem is None, 'ausente_no_auxiliar': destino is None}
            continue
        a, b = origem['colunas'], destino['colunas']
        tabelas[nome] = {
            'somente_no_principal': sorted(a.keys() - b.keys()),
            'somente_no_auxiliar': sorted(b.keys() - a.keys()),
            'colunas_com_metadados_distintos': sorted(c for c in a.keys() & b.keys() if a[c] != b[c]),
            'chaves_iguais': origem['chaves'] == destino['chaves'],
        }
        if 'gatilhos' in origem and 'gatilhos' in destino:
            a, b = origem['gatilhos'], destino['gatilhos']
            tabelas[nome]['gatilhos'] = {
                'somente_no_principal': sorted(a.keys() - b.keys()),
                'somente_no_auxiliar': sorted(b.keys() - a.keys()),
                'divergentes_ou_sem_fonte': sorted(n for n in a.keys() & b.keys() if a[n] != b[n] or a[n][-1] is None),
            }
    return {
        'empresa': principal['empresa'],
        'produto': {
            'codigo': principal['codigo_produto'],
            'descricao_principal': principal['produto'],
            'descricao_auxiliar': auxiliar['produto'],
        },
        'tabelas': tabelas,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    comandos = parser.add_subparsers(dest='comando', required=True)
    coleta = comandos.add_parser('coletar')
    coleta.add_argument('--dsn', required=True)
    coleta.add_argument('--usuario', required=True)
    coleta.add_argument('--produto', default='000001')
    coleta.add_argument('--incluir-opcionais', action='store_true')
    coleta.add_argument('--somente-esquema', action='store_true')
    coleta.add_argument('--saida')
    diff = comandos.add_parser('comparar')
    diff.add_argument('principal')
    diff.add_argument('auxiliar')
    args = parser.parse_args()
    if args.comando == 'coletar':
        import fdb

        senha = os.environ.get('IVB_AUDITORIA_SENHA') or getpass.getpass('Senha Firebird: ')
        con = fdb.connect(dsn=args.dsn, user=args.usuario, password=senha, charset='UTF8')
        try:
            resultado = auditar(con, args.produto, args.incluir_opcionais, args.somente_esquema)
        finally:
            con.close()
    else:
        with open(args.principal, encoding='utf-8-sig') as p, open(args.auxiliar, encoding='utf-8-sig') as a:
            resultado = comparar(json.load(p), json.load(a))
    if args.comando == 'coletar' and args.saida:
        with open(args.saida, 'x', encoding='utf-8') as arquivo:
            json.dump(resultado, arquivo, indent=2)
        print(f'Coleta concluida: {args.saida}')
    else:
        print(json.dumps(resultado, indent=2))


if __name__ == '__main__':
    main()
