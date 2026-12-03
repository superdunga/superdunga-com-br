"""Collect a manual sales plan using read-only cursors for the company 1 pilot."""

from collections import defaultdict
from decimal import Decimal

from consultar_substitutos_ivb import sugerir
from gravar_cadastros_producao_ivb import nome
from homologar_fluxo_ivb import janela_vendas_teste
from homologar_vendas_ivb import (
    VendaParaRevisar, completar_substituicoes_auxiliar, ler_origem, preparar_no_auxiliar,
)
from parametros_vendas_ivb import consulta_vendas, parametros_vendas
from plano_documentos_manual_ivb import preparar_vendas_aptas
from preparar_venda_ivb import linhas_ativas, tem_fracao


ROLE_LEITURA_VENDAS = 'SD_IVB_VENDAS_RO_E1'
COLUNAS_AUX_EST004 = 'EMPRESA CODPRODUTO DESCPRODUTO GRUPO PVENDA1 CFOPDENTRO CSOSNCF TRIBUTACAO PESADO UNIDADE'


def atualizar_view_produtos_vendas():
    campos = ', '.join('E.' + coluna for coluna in COLUNAS_AUX_EST004.split())
    return (f'CREATE OR ALTER VIEW SD_IVB_VR_E1_EST004 AS SELECT {campos}, '
            'SD_IVB_VR_E1_SALDO(E.CODPRODUTO) AS SALDO FROM EST004 E WHERE E.EMPRESA = 1')


def permissoes_leitura_vendas(lado, mapa):
    if lado not in ('principal', 'auxiliar'):
        raise ValueError('Lado invalido.')
    yield f'CREATE ROLE {ROLE_LEITURA_VENDAS}'
    cabecalho = 'EMPRESA VENDACONTADOR REGIMPORT REGDISAB REGSTAMP FINANCGERADO TIPOVENDA CMCONTADOR CANCELADO DTCANCELADO CLIENTE DTVENDA'
    itens = 'EMPRESA ITEMVENDACONTADOR VENDACONTA PRODUTO QTDE CANCELADO CFOPVENDA CSTITEM TRIBUTACAO'
    if lado == 'principal':
        def campos(secao, extras):
            return sorted(set(extras.split()) | {nome(r['campo_lido'].upper())
                          for r in mapa[secao]['ligacoes'].values() if r['tipo'] == 'leitura_jdbc'})
        tabelas = {'EST007': campos('cabecalho', cabecalho), 'EST008': campos('itens', itens),
                   'CR002': 'EMPRESA CLICONTADOR TIPOCLIENTE NOME CPF CGC'.split()}
    else:
        yield """CREATE FUNCTION SD_IVB_VR_E1_SALDO (CODIGO TYPE OF COLUMN EST004.CODPRODUTO)
          RETURNS NUMERIC(18, 8) SQL SECURITY DEFINER AS DECLARE VARIABLE SALDO NUMERIC(18, 8);
          BEGIN
            SELECT S.ZTOTALESTOQUE FROM EST004 E
              JOIN SP_CALCESTOQUE_LOJA(E.EMPRESA, '01.01.3000', '01.01.1000', E.CODPRODUTO) S ON 1 = 1
              WHERE E.EMPRESA = 1 AND E.CODPRODUTO = :CODIGO INTO :SALDO;
            RETURN SALDO;
          END"""
        tabelas = {'EST007': 'EMPRESA VENDACONTADOR NUMDOC DOCORIGEMGERADO MODELO CLASSIFICACAO TIPOGERADO'.split(),
                   'EST008': 'EMPRESA ITEMVENDACONTADOR VENDACONTA PRODUTO QTDE CANCELADO'.split(),
                   'EST004': COLUNAS_AUX_EST004.split()}
    for tabela, colunas in tabelas.items():
        selecao = ', '.join('E.' + c for c in colunas)
        if tabela == 'EST004':
            selecao += ', SD_IVB_VR_E1_SALDO(E.CODPRODUTO) AS SALDO'
        view = 'SD_IVB_VR_E1_' + tabela
        yield f'CREATE VIEW {view} AS SELECT {selecao} FROM {tabela} E WHERE E.EMPRESA = 1'
        yield f'GRANT SELECT ON {view} TO ROLE {ROLE_LEITURA_VENDAS}'


def planejar_vendas(origem, auxiliar, mapa, contratos, fim, *, config, escolhas=None, leitura_producao=True):
    """Read the configured candidates, never write or reserve a destination number."""
    if any(str(config.get(c, 1)) != '1' for c in ('EmpOrigem', 'EmpDestino')):
        raise ValueError('Esta coleta esta limitada ao piloto da empresa 1.')
    opcoes = parametros_vendas(config)
    if opcoes['VerificarEstoque'] != 'S':
        raise ValueError('O executor de producao exige verificacao de estoque.')
    sql, binds = consulta_vendas(janela_vendas_teste(fim, opcoes), opcoes, leitura_producao=leitura_producao)
    candidatos = [linha[0] for linha in origem.execute(sql, binds).fetchall()]
    escolhas = escolhas or {}
    if set(escolhas) - set(candidatos):
        raise ValueError('Escolha fora das vendas pendentes.')
    if escolhas:
        candidatos = [numero for numero in candidatos if numero in escolhas]
    consumo = defaultdict(Decimal)
    registros, stamps = [], {}
    tabela = 'SD_IVB_VR_E1_EST007' if leitura_producao else 'EST007'
    for numero in candidatos:
        entrada = None
        try:
            linha = origem.execute(
                f'SELECT REGSTAMP FROM {tabela} WHERE EMPRESA=1 AND VENDACONTADOR=?', (numero,)
            ).fetchone()
            if not linha:
                raise VendaParaRevisar('venda_ausente_na_origem', 'Venda nao localizada.')
            marcada, entrada = ler_origem(origem, mapa, numero, escolhas.get(numero, {}), opcoes,
                                           leitura_producao=leitura_producao)
            if marcada:
                raise VendaParaRevisar('marcacao_origem_inconsistente', 'Venda ja marcada.')
            entrada = completar_substituicoes_auxiliar(auxiliar, entrada, opcoes, leitura_producao=leitura_producao)
            _, plano, _, quantidades, _ = preparar_no_auxiliar(
                auxiliar, mapa, entrada, False, consumo, parametros=opcoes, numero_provisorio=1,
                leitura_producao=leitura_producao,
            )
            if plano is None:
                raise VendaParaRevisar('ja_existe_no_auxiliar', 'Confira o vinculo da venda existente.')
        except VendaParaRevisar as erro:
            detalhe = dict(erro.detalhes)
            if entrada and detalhe.get('produto'):
                produto = detalhe['produto']
                troca = escolhas.get(numero, {}).get(produto)
                linhas = linhas_ativas(entrada['itens'], produto)
                if erro.motivo in ('saldo_insuficiente', 'produto_ausente', 'saldo_indisponivel', 'unidade_incompativel',
                                   'substituto_ausente', 'ajuste_quantidade_invalido', 'ajuste_quantidade_indisponivel'):
                    if not linhas and escolhas.get(numero):
                        # The stock check may report the proposed code, not the original.
                        atual = next(((orig, t) for orig, t in escolhas[numero].items() if t['codigo'] == produto), None)
                        if atual:
                            produto, troca = atual
                            linhas = linhas_ativas(entrada['itens'], produto)
                    if linhas:
                        fracao = tem_fracao(linhas)
                        quantidade = sum((Decimal(str(item['QTDE'])) for item in linhas), Decimal(0))
                        sugestao = sugerir(auxiliar, produto, quantidade, leitura_producao=leitura_producao,
                                           fracionado=fracao)
                        detalhe.update(produto=produto, quantidade=format(quantidade, 'f'), sugestao=sugestao)
                        if fracao and sugestao['situacao'] == 'sem_candidato':
                            detalhe['itens_ajustaveis'] = [dict(item=item['VENDACONTA'],
                                quantidade=format(Decimal(str(item['QTDE'])), 'f')) for item in linhas if tem_fracao([item])]
                        if troca:
                            detalhe['motivo_revisao'] = str(erro)
            registros.append(dict(venda_origem=numero, situacao='pendente_revisao', motivo=erro.motivo, **detalhe))
            continue
        stamps[numero] = linha[0]
        registros.append({**plano, 'situacao': 'apta'})
        for produto, quantidade in quantidades.items():
            consumo[produto] += quantidade
    resultado = preparar_vendas_aptas(registros, contratos, stamps)
    por_numero = {r['venda_origem']: r for r in registros}
    for item in resultado['pendentes']:
        reg = por_numero[item['origem']]
        item.update({k: reg[k] for k in ('produto', 'quantidade', 'saldo', 'sugestao', 'itens_ajustaveis', 'motivo_revisao') if k in reg})
    return resultado
