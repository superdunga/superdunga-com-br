"""Generate reviewed, sales-only Firebird DDL; never connect to a database."""

import argparse
from pathlib import Path
from zipfile import ZipFile

from gravar_documentos_producao_ivb import FASES, contratos_documentos, permissoes_documentos
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from planejar_vendas_producao_ivb import atualizar_view_produtos_vendas, permissoes_leitura_vendas


def instrucoes(lado, vendas, contratos, *, empresa=1, codigo_firebird=1):
    if lado not in ('principal', 'auxiliar'):
        raise ValueError('Servidor invalido.')
    somente_vendas = {t: contratos[t] for t in FASES['vendas_aptas']}
    escopo = dict(empresa=empresa, codigo_firebird=codigo_firebird)
    return (*permissoes_leitura_vendas(lado, vendas, **escopo), *permissoes_documentos(lado, somente_vendas, **escopo))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('jar', type=Path)
    parser.add_argument('lado', choices=('principal', 'auxiliar'))
    parser.add_argument('saida', type=Path)
    parser.add_argument('--atualizar-view-produtos', action='store_true')
    args = parser.parse_args()
    if args.atualizar_view_produtos:
        if args.lado != 'auxiliar':
            parser.error('A view de produtos de vendas existe somente no auxiliar.')
        sql = (atualizar_view_produtos_vendas(),)
    else:
        with ZipFile(args.jar) as jar:
            vendas = mapear_vendas(jar)
            contratos = contratos_documentos(mapear(jar), vendas)
        sql = instrucoes(args.lado, vendas, contratos)
    with args.saida.open('x', encoding='ascii', newline='\n') as arquivo:
        arquivo.write(f'-- IVB Vendas | empresa 1 | {args.lado}\n')
        arquivo.write('SET BAIL ON;\nSET AUTODDL OFF;\nSET TERM ^ ;\n')
        arquivo.writelines(f'{stmt}^\n' for stmt in sql)
        arquivo.write('SET TERM ; ^\nCOMMIT;\n')


if __name__ == '__main__':
    main()
