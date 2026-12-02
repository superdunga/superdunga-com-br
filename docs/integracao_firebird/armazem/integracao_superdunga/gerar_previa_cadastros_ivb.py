"""Export the company 1 IVB catalog preview without writing to Firebird."""

import argparse
from contextlib import closing, redirect_stdout
from datetime import datetime, timezone
import getpass
import io
import json
import os
import re

from consultar_estoque_ivb_auxiliar import DSN_AUXILIAR_ARMAZEM, EMPRESA_FIREBIRD


# Keys come from the MATCHING clauses of the active IVB catalog importers.
CADASTROS = {
    'EST002': (('GRUPOCONTADOR',), 'DESCGRUPO'),
    'EST003': (('GRUPOCONTA', 'SUBGCONTADOR'), 'DESCSUBG'),
    'EST017': (('MARCACONTADOR',), 'DESCMARCA'),
    'EST004': (('CODPRODUTO',), 'DESCPRODUTO'),
    'EST021': (('PRODCONTADOR',), 'DESCPRODUTO'),
    'EST038': (('TRIBCONTADOR',), 'DESCTRIB'),
    'EST018': (('CFOPCONTADOR',), 'CFOPDESC'),
    'CR002': (('CLICONTADOR',), 'NOME'),
    'REP003': (('PLANOPAGCONTADOR',), 'DESCPLANOPAG'),
    'REP004': (('CIDCONTADOR',), 'DESCCID'),
    'CP003': (('FCONTADOR',), 'NOME'),
    'EST001': (('VENDCONTADOR',), 'NOMEVENDEDOR'),
    'CR004': (('CMCONTADOR',), 'DESCCM'),
    'CP002': (('TPCONTADOR',), 'DESCTP'),
}


def texto(valor):
    return None if valor is None else str(valor).rstrip()


def codigo_empresa(valor):
    if type(valor) not in (int, str) or not re.fullmatch(r'[0-9]{1,9}', str(valor)) or int(valor) < 1:
        raise ValueError('Codigo de empresa invalido.')
    return int(valor)


def gerar_previa(principal, auxiliar, ignorar=(), *, empresa=1,
                 codigo_origem=EMPRESA_FIREBIRD, codigo_destino=EMPRESA_FIREBIRD):
    from fdb.ibase import isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait

    # Snapshot keeps each database's view stable for the duration of the report.
    tpb = bytes((isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait))
    tabelas = {}
    principal.begin(tpb=tpb)
    try:
        auxiliar.begin(tpb=tpb)
        try:
            with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                for tabela, (chaves, descricao) in CADASTROS.items():
                    if tabela in ignorar:
                        tabelas[tabela] = []
                        continue
                    campos = ', '.join(chaves)
                    correspondencia = ' AND '.join(f'{chave} = ?' for chave in chaves)
                    origem.execute(
                        f"SELECT {campos}, {descricao}, REGSTAMP FROM {tabela} "
                        f"WHERE EMPRESA = ? AND REGIMPORT = 'N' ORDER BY {campos}",
                        (codigo_origem,),
                    )
                    registros = []
                    for linha in origem:
                        valores = linha[:-2]
                        destino.execute(
                            f'SELECT {descricao} FROM {tabela} WHERE EMPRESA = ? AND {correspondencia}',
                            (codigo_destino, *valores),
                        )
                        atual = destino.fetchone()
                        registros.append({
                            'chave': {campo: texto(valor) for campo, valor in zip(chaves, valores)},
                            'acao': 'atualizar' if atual is not None else 'incluir',
                            'descricao_principal': texto(linha[-2]),
                            'regstamp_origem': texto(linha[-1]),
                            'descricao_auxiliar': texto(atual[0]) if atual is not None else None,
                        })
                    tabelas[tabela] = registros
        finally:
            auxiliar.rollback()
    finally:
        principal.rollback()
    return {
        'formato': 'superdunga-ivb-cadastros-v1',
        'empresa': empresa,
        'gerado_em': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'tabelas': tabelas,
        'tabelas_ignoradas': list(ignorar),
    }


def main():
    import fdb

    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--usuario-auxiliar', required=True)
    args = parser.parse_args()

    with redirect_stdout(io.StringIO()):
        from firebird_teste import conectar

    senha = os.environ.get('IVB_FIREBIRD_AUXILIAR_SENHA') or getpass.getpass('Senha Firebird auxiliar: ')
    with closing(conectar()) as principal:
        with closing(fdb.connect(dsn=DSN_AUXILIAR_ARMAZEM, user=args.usuario_auxiliar,
                                 password=senha, charset='UTF8')) as auxiliar:
            resultado = gerar_previa(principal, auxiliar)
    print(json.dumps(resultado, separators=(',', ':')))


if __name__ == '__main__':
    main()
