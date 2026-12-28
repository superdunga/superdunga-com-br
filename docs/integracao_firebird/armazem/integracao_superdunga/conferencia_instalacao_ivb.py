"""Provision restricted readers for new multi-company Cadastros installations."""
from contextlib import ExitStack, closing
from getpass import getpass
import json
import os
from pathlib import Path
import re
import secrets
import sys

from coletar_carga_ivb import colunas_origem
from gerar_previa_cadastros_ivb import codigo_empresa
from gravar_cadastros_producao_ivb import (
    CONTROLES_AUTOMATICOS, contratos, identidade, nome)


def definir(empresa, perfil, mapa):
    if codigo_empresa(empresa) <= 1 or perfil['empresa'] != empresa:
        raise ValueError('Empresa fora do instalador multiempresa.')
    contrato = contratos(mapa, perfil['tabelas_cadastros'])
    if not contrato or 'BNC014' in contrato:
        raise ValueError('Selecao de tabelas invalida.')
    specs = {s['tabela']: s for s in mapa['cadastros'] + mapa.get('cadastros_opcionais', [])}
    dados = {}
    for lado in ('principal', 'auxiliar'):
        banco = perfil['bancos'][lado]
        host, caminho = banco['host'], banco['caminho']
        if (not re.fullmatch(r'[a-zA-Z0-9][a-zA-Z0-9.-]*', host)
                or not re.fullmatch(r'[A-Za-z]:\\[^"\r\n]+\.fdb', caminho, re.I)
                or not re.fullmatch('[a-f0-9]{64}', banco['identidade'])):
            raise ValueError('Banco invalido.')
        colunas = {}
        for tabela, (chaves, campos) in contrato.items():
            cols = (colunas_origem(specs[tabela], *chaves, 'REGSTAMP', 'REGIMPORT')
                    if lado == 'principal' else [c for c in campos if c not in CONTROLES_AUTOMATICOS])
            colunas[nome(tabela)] = ', '.join(nome(c) for c in cols)
        dados[lado] = dict(DSN=f'{host}/3050:{caminho}', CAMINHO=caminho,
                           IDENTIDADE=banco['identidade'], CODIGO=codigo_empresa(banco['codigo_empresa']),
                           USUARIO=f'SD_IVB_E{empresa}_{lado[0].upper()}_CONF', COLUNAS=colunas)
    if dados['principal']['DSN'].lower() == dados['auxiliar']['DSN'].lower():
        raise ValueError('Bancos repetidos.')
    return dados


def conferir_escopo(cur, empresa, lado, cfg):
    if identidade(cur, lado, cfg['CAMINHO']) != cfg['IDENTIDADE']:
        raise ValueError('Identidade divergente.')
    cur.execute(f'SELECT EMPRESA FROM SD_IVB_VR_E{empresa}_EMPRESA')
    if cur.fetchall() != [(cfg['CODIGO'],)]:
        raise ValueError('Empresa Firebird divergente.')


def validar(fdb, empresa, dados):
    for lado, cfg in dados.items():
        with closing(fdb.connect(dsn=cfg['DSN'], user=cfg['USUARIO'],
                                 password=cfg['SENHA'], charset='UTF8')) as con:
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            try:
                cur = con.cursor()
                cur.execute('SELECT CURRENT_USER, CURRENT_ROLE, MON$READ_ONLY FROM MON$TRANSACTIONS '
                            'WHERE MON$TRANSACTION_ID=CURRENT_TRANSACTION')
                usr, role, ro = cur.fetchone()
                if (usr.strip(), role.strip(), ro) != (cfg['USUARIO'], 'NONE', 1):
                    raise ValueError('Sessao inesperada.')
                conferir_escopo(cur, empresa, lado, cfg)
                for tabela, cols in cfg['COLUNAS'].items():
                    cur.execute(f'SELECT {cols} FROM SD_IVB_CONF_E{empresa}_{tabela} WHERE 1=0').fetchall()
            finally:
                con.rollback()
        print(f"OK | {lado} | empresa Firebird {cfg['CODIGO']} | {len(cfg['COLUNAS'])} views somente leitura")


def instalar(fdb, empresa, dados, arquivo, dpapi):
    prefixo = f'SD_IVB_CONF_E{empresa}_'
    retomar = arquivo.exists()
    if retomar:
        salvo = json.loads(dpapi(arquivo.read_bytes(), False))
        for lado, cfg in dados.items():
            senha = salvo[lado].pop('SENHA')
            if salvo[lado] != cfg or not re.fullmatch('[0-9a-f]{30}', senha):
                raise ValueError('Perfil diferente da instalacao anterior.')
            cfg['SENHA'] = senha
    if not sys.stdin.isatty():
        raise ValueError('Requer console interativo.')
    with ExitStack() as stack:
        pendentes = []
        # Preflight both identities and namespaces before committing either side.
        for lado, cfg in dados.items():
            senha = getpass(f"Senha SYSDBA {lado} ({cfg['DSN']}): ")
            if not senha:
                raise ValueError('Senha administrativa vazia.')
            con = stack.enter_context(closing(fdb.connect(
                dsn=cfg['DSN'], user='SYSDBA', password=senha, charset='UTF8')))
            del senha
            cur = con.cursor()
            conferir_escopo(cur, empresa, lado, cfg)
            for tabela, cols in cfg['COLUNAS'].items():
                cur.execute(f'SELECT {cols} FROM {tabela} WHERE EMPRESA=? AND 1=0', (cfg['CODIGO'],))
                cur.fetchall()
            usr = cfg['USUARIO']
            cur.execute('SELECT SEC$USER_NAME FROM SEC$USERS WHERE SEC$USER_NAME=?', (usr,))
            existe = bool(cur.fetchall())
            cur.execute('SELECT RDB$RELATION_NAME, RDB$VIEW_SOURCE FROM RDB$RELATIONS WHERE RDB$RELATION_NAME STARTING WITH ?', (prefixo,))
            views = {r[0].strip(): ' '.join((r[1] or '').upper().split()) for r in cur.fetchall()}
            cur.execute('SELECT RDB$PRIVILEGE, RDB$RELATION_NAME FROM RDB$USER_PRIVILEGES WHERE RDB$USER=?', (usr,))
            grants = [(p.strip(), v.strip()) for p, v in cur.fetchall()]
            con.rollback()
            if existe or views or grants:
                esperadas = {prefixo + t: f"SELECT {cols} FROM {t} WHERE EMPRESA={cfg['CODIGO']}"
                             for t, cols in cfg['COLUNAS'].items()}
                if (not retomar or not existe or views != esperadas or
                        sorted(grants) != sorted(('S', v) for v in set(esperadas) | {f'SD_IVB_VR_E{empresa}_EMPRESA'})):
                    raise ValueError('Conta, views ou permissoes em conflito.')
                validar(fdb, empresa, {lado: cfg})
                continue
            if not retomar:
                cfg['SENHA'] = secrets.token_hex(15)
            pendentes.append((con, cfg))
        if not retomar:
            with arquivo.open('xb') as out:
                out.write(dpapi(json.dumps(dados).encode(), True, maquina=True))
        for con, cfg in pendentes:
            usr = cfg['USUARIO']
            try:
                con.execute_immediate(f"CREATE USER {usr} PASSWORD '{cfg['SENHA']}'")
                con.execute_immediate(f'GRANT SELECT ON SD_IVB_VR_E{empresa}_EMPRESA TO USER {usr}')
                for tabela, cols in cfg['COLUNAS'].items():
                    view = prefixo + tabela
                    con.execute_immediate(f"CREATE VIEW {view} AS SELECT {cols} FROM {tabela} WHERE EMPRESA={cfg['CODIGO']}")
                    con.execute_immediate(f'GRANT SELECT ON {view} TO USER {usr}')
                con.commit()
            except Exception:
                con.rollback()
                raise
    validar(fdb, empresa, dados)


if __name__ == '__main__':
    import fdb
    from agente_cadastros_periodico import dpapi
    empresa, pre, dll = int(sys.argv[1]), Path(sys.argv[2]), sys.argv[3]
    arquivo = Path(os.environ['ProgramData']) / f'SuperDungaIVBCadastrosE{empresa}Principal-Secrets' / 'conferencia-v1.dpapi'
    try:
        perfil = json.loads((pre / 'perfil.json').read_text(encoding='utf-8-sig'))
        mapa = json.loads((pre / 'mapa-cadastros.json').read_text(encoding='utf-8-sig'))
        fdb.load_api(dll)
        instalar(fdb, empresa, definir(empresa, perfil, mapa), arquivo, dpapi)
    except Exception as exc:
        # Firebird exceptions may include the CREATE USER statement.
        erro = str(exc) if type(exc) is ValueError else type(exc).__name__
        sys.exit('Conferencia nao instalada: ' + erro)
