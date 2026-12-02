"""Audit the original NFCE batch bindings without executing the JAR or Firebird."""

import argparse
import json
from pathlib import Path
from zipfile import ZipFile

from mapear_campos_ivb import ler_metodos, ligacoes
from planejar_carga_ivb import CONTRATO


CLASSE = 'ivb_nfce/INFCE.class'
CLASSE_AUTOMATICA = 'ivb_nfce/INFCE$8.class'
CABECALHO = 'importarcab()V'
POR_CODIGO = 'importarcabCodigo(Ljava/lang/String;)V'
ITENS = 'ImportarItem(Ljava/lang/String;Ljava/lang/String;)V'


def extrair_contrato(classe, tabela, metodo):
    comandos = [m for m in CONTRATO.finditer(classe) if m[2].decode().upper() == tabela]
    if len(comandos) != 1:
        raise ValueError(f'{tabela}: esperado um SQL de gravacao no IVB.')
    op, _, nomes, parametros, chave = comandos[0].groups()
    campos = [nome.strip().upper() for nome in nomes.decode().split(',')]
    if op != b'INSERT' or chave or parametros.count(b'?') != len(campos) or len(set(campos)) != len(campos):
        raise ValueError(f'{tabela}: contrato de gravacao inesperado.')
    mapa = ligacoes(classe, tabela, campos, metodo)
    if not all(info['evidencias_jdbc'] for info in mapa.values()):
        raise ValueError(f'{tabela}: ha parametros JDBC sem evidencia no metodo {metodo}.')
    return {'tabela': tabela, 'colunas_destino': campos, 'chave': [], 'metodo': metodo, 'ligacoes': mapa}


def chamadas_financeiras(classe, metodos):
    return [{'metodo': metodo, 'offset': offset, 'importador': valor[0]}
            for metodo, ins in ler_metodos(classe) if metodo in metodos
            for offset, op, valor in ins if op in (182, 183, 184, 185) and isinstance(valor, tuple)
            and valor[0] in ('Imports/ImportCR', 'Imports/ImportCP', 'Imports/ImportCX')]


def mapear_vendas(jar):
    principal = jar.read(CLASSE)
    automatica = jar.read(CLASSE_AUTOMATICA)
    cabecalho = extrair_contrato(principal, 'EST007', CABECALHO)
    itens = extrair_contrato(principal, 'EST008', ITENS)
    if (cabecalho['ligacoes']['FINANCGERADO'].get('valor') != 'N'
            or cabecalho['ligacoes']['CLASSIFICACAO'].get('valor') != 'I'
            or cabecalho['ligacoes']['TIPOGERADO'].get('valor') != 'IMP'
            or cabecalho['ligacoes']['DOCORIGEMGERADO'].get('campo_lido') != 'VENDACONTADOR'):
        raise ValueError('O JAR nao corresponde ao fluxo NFCE revisado do Armazem.')
    return {
        'formato': 'superdunga-ivb-mapa-vendas-v1', 'gravacao_habilitada': False,
        'cabecalho': cabecalho, 'itens': itens,
        'chamadas_financeiras_diretas': (chamadas_financeiras(principal, (CABECALHO, POR_CODIGO, ITENS))
                                         + chamadas_financeiras(automatica, ('run()V',))),
        'conferencia_antes_de_habilitar': [
            'Reler saldo e conferir os vinculos de vendas ja integradas imediatamente antes de gravar.',
            'Reservar VENDACONTADOR no auxiliar e vincular todos os itens ao novo cabecalho.',
            'Copiar itens cancelados como historico, sem considera-los no saldo da venda.',
            'Com SimplesNacional=N, preservar CFOP, CST e tributacao do item, inclusive ao substituir produto.',
            'Com ManterNome=S, manter descricao original consultada no auxiliar apenas na substituicao.',
            'Manter FINANCGERADO=N; nao incluir lancamentos financeiros ou emitir NFC-e neste comando.',
            'Marcar a origem apenas depois de confirmar a venda completa no auxiliar.',
        ],
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('jar', type=Path)
    args = parser.parse_args()
    with ZipFile(args.jar) as jar:
        print(json.dumps(mapear_vendas(jar), indent=2))


if __name__ == '__main__':
    main()
