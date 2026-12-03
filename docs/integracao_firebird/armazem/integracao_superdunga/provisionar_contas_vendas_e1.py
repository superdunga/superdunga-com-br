"""Provision dedicated sales accounts, never run sales or modify business data."""

from contextlib import closing, ExitStack
import json
import os
from pathlib import Path
import re
import sys

from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import role_documentos
from planejar_vendas_producao_ivb import ROLE_LEITURA_VENDAS
from servico_vendas_ivb import ARQUIVOS_OFICIAIS, conferir_bancos, configurar_conexoes


def provisionar(fdb, perfil):
    contadores = []
    with ExitStack() as pilha:
        for lado, dados in perfil['bancos'].items():
            con = pilha.enter_context(closing(fdb.connect(
                dsn=f"{dados['host']}/3050:{dados['caminho']}", user='SYSDBA',
                password=os.environ['IVB_ADMIN_FIREBIRD'], charset='UTF8')))
            cur = pilha.enter_context(closing(con.cursor()))
            if identidade(cur, lado, dados['caminho']) != dados['identidade']:
                raise ValueError(f'{lado}: identidade divergente')
            for tipo, role in (('leitura', ROLE_LEITURA_VENDAS), ('escrita', role_documentos(lado, 1))):
                u = dados['usuario_' + tipo]
                if cur.execute('SELECT 1 FROM SEC$USERS WHERE SEC$USER_NAME = ?', (u,)).fetchone():
                    raise ValueError(f'{lado}: conta {u} ja existe; nenhuma substituicao permitida')
                if not cur.execute('SELECT 1 FROM RDB$ROLES WHERE RDB$ROLE_NAME = ?', (role,)).fetchone():
                    raise ValueError(f'{lado}: role {role} nao encontrada')
            contadores.append((lado, dados, con, cur))

        for lado, dados, con, cur in contadores:
            for tipo, sufixo, role in (('leitura', 'RO', ROLE_LEITURA_VENDAS),
                                      ('escrita', 'RW', role_documentos(lado, 1))):
                u = dados['usuario_' + tipo]
                senha = os.environ[f'IVB_VENDAS_{lado.upper()}_{sufixo}']
                if not re.fullmatch(r'[0-9a-f]{48}', senha):
                    raise ValueError('Credencial fora do formato do instalador')
                try:
                    cur.execute(f"CREATE USER {u} PASSWORD '{senha}' USING PLUGIN Srp")
                    cur.execute(f'GRANT {role} TO USER {u}')
                except fdb.DatabaseError:
                    raise RuntimeError(f'{lado}: Firebird recusou a criacao ou o grant de {u}') from None
            con.commit()
            print(f'{lado}: contas criadas e roles vinculadas', flush=True)


def main():
    import fdb

    if os.environ.get('COMPUTERNAME', '').upper() != 'SRVARM' or len(sys.argv) != 5:
        raise ValueError('Provisionamento exclusivo do SRVARM')
    etapa, dll, jar, arquivo = sys.argv[1:]
    perfil = dict(empresa=1, fbclient=str(Path(dll).resolve(strict=True)), jar=str(Path(jar).resolve(strict=True)),
                  url='https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_producao_agente.php', bancos={})
    fdb.load_api(perfil['fbclient'])
    for lado, host, sigla in (('principal', 'localhost', 'P'), ('auxiliar', '192.168.2.140', 'A')):
        caminho = ARQUIVOS_OFICIAIS[lado]
        with closing(fdb.connect(dsn=f'{host}/3050:{caminho}', user='SYSDBA',
                                 password=os.environ['IVB_ADMIN_FIREBIRD'], charset='UTF8')) as con:
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            with closing(con.cursor()) as cur:
                perfil['bancos'][lado] = dict(host=host, caminho=caminho, identidade=identidade(cur, lado, caminho),
                    usuario_leitura=f'SD_IVB_VE1_{sigla}_RO', usuario_escrita=f'SD_IVB_VE1_{sigla}_RW')
            con.rollback()
    if etapa != 'aplicar':
        raise ValueError('Etapa invalida')
    with Path(arquivo).open('x', encoding='utf-8') as saida:
        json.dump(perfil, saida, indent=2)
    provisionar(fdb, perfil)
    print(json.dumps(conferir_bancos(fdb, configurar_conexoes(fdb, perfil))))


if __name__ == '__main__':
    main()
