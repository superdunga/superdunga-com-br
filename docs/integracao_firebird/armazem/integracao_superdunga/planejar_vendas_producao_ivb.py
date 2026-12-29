"""Collect a manual sales plan using tenant-scoped read-only cursors."""

from collections import defaultdict
from datetime import datetime
from decimal import Decimal

from consultar_substitutos_ivb import sugerir
from gerar_previa_cadastros_ivb import codigo_empresa
from gravar_cadastros_producao_ivb import nome
from homologar_vendas_ivb import (
    VendaParaRevisar, completar_substituicoes_auxiliar, ler_origem, preparar_no_auxiliar,
)
from parametros_vendas_ivb import (
    consulta_recebimentos_vendas, consulta_vendas, grupos_recebimentos_vendas, janela_vendas_producao,
    parametros_vendas, tabela_leitura,
)
from plano_documentos_manual_ivb import preparar_vendas_aptas
from preparar_venda_ivb import linhas_ativas, tem_fracao


ROLE_LEITURA_VENDAS = 'SD_IVB_VENDAS_RO_E1'
COLUNAS_AUX_EST004 = 'EMPRESA CODPRODUTO DESCPRODUTO GRUPO PVENDA1 CFOPDENTRO CSOSNCF TRIBUTACAO PESADO UNIDADE NCM'


def atualizar_view_produtos_vendas():
    campos = ', '.join('E.' + coluna for coluna in COLUNAS_AUX_EST004.split())
    return (f'CREATE OR ALTER VIEW SD_IVB_VR_E1_EST004 AS SELECT {campos}, '
            'SD_IVB_VR_E1_SALDO(E.CODPRODUTO) AS SALDO FROM EST004 E WHERE E.EMPRESA = 1')


def role_leitura_vendas(empresa):
    return f'SD_IVB_VENDAS_RO_E{codigo_empresa(empresa)}'


def permissoes_leitura_vendas(lado, mapa, *, empresa=1, codigo_firebird=1):
    if lado not in ('principal', 'auxiliar'):
        raise ValueError('Lado invalido.')
    role = role_leitura_vendas(empresa)
    codigo = codigo_empresa(codigo_firebird)
    funcao = tabela_leitura('SALDO', empresa)
    yield f'CREATE ROLE {role}'
    cabecalho = 'EMPRESA VENDACONTADOR REGIMPORT REGDISAB REGSTAMP FINANCGERADO TIPOVENDA CMCONTADOR CANCELADO DTCANCELADO CLIENTE DTVENDA DTLANC TOTGERAL'
    itens = 'EMPRESA ITEMVENDACONTADOR VENDACONTA PRODUTO QTDE CANCELADO CFOPVENDA CSTITEM TRIBUTACAO'
    if lado == 'principal':
        def campos(secao, extras):
            return sorted(set(extras.split()) | {nome(r['campo_lido'].upper())
                          for r in mapa[secao]['ligacoes'].values() if r['tipo'] == 'leitura_jdbc'})
        tabelas = {'EST007': campos('cabecalho', cabecalho), 'EST008': campos('itens', itens),
                   'CR002': 'EMPRESA CLICONTADOR TIPOCLIENTE NOME CPF CGC'.split(),
                   'CR001': 'EMPRESA CRCONTADOR TIPODOCORIGEM NUMDOCORIGEM CMCONTADOR VLRPARCELA'.split()}
    else:
        yield f"""CREATE FUNCTION {funcao} (CODIGO TYPE OF COLUMN EST004.CODPRODUTO)
          RETURNS NUMERIC(18, 8) SQL SECURITY DEFINER AS DECLARE VARIABLE SALDO NUMERIC(18, 8);
          BEGIN
            SELECT S.ZTOTALESTOQUE FROM EST004 E
              JOIN SP_CALCESTOQUE_LOJA(E.EMPRESA, '01.01.3000', '01.01.1000', E.CODPRODUTO) S ON 1 = 1
              WHERE E.EMPRESA = {codigo} AND E.CODPRODUTO = :CODIGO INTO :SALDO;
            RETURN SALDO;
          END"""
        tabelas = {'EST007': 'EMPRESA VENDACONTADOR NUMDOC DOCORIGEMGERADO MODELO CLASSIFICACAO TIPOGERADO'.split(),
                   'EST008': 'EMPRESA ITEMVENDACONTADOR VENDACONTA PRODUTO QTDE CANCELADO'.split(),
                   'EST004': COLUNAS_AUX_EST004.split()}
    for tabela, colunas in tabelas.items():
        selecao = ', '.join('E.' + c for c in colunas)
        if tabela == 'EST004':
            selecao += f', {funcao}(E.CODPRODUTO) AS SALDO'
        view = tabela_leitura(tabela, empresa)
        filtro = " AND E.TIPODOCORIGEM = 'VENDA'" if tabela == 'CR001' else ''
        yield f'CREATE VIEW {view} AS SELECT {selecao} FROM {tabela} E WHERE E.EMPRESA = {codigo}{filtro}'
        yield f'GRANT SELECT ON {view} TO ROLE {role}'


def planejar_vendas(origem, auxiliar, mapa, contratos, fim, *, config, escolhas=None, leitura_producao=True,
                    empresa=1, origem_firebird=1, destino=1, relatorio=None, selecionadas=None,
                    detalhes=None, recebimentos=None, progresso=None, ao_analisar=None):
    """Read the configured candidates, never write or reserve a destination number."""
    empresa, origem_firebird, destino = map(codigo_empresa, (empresa, origem_firebird, destino))
    if any(str(config.get(k, 1)) != str(v) for k, v in (('EmpOrigem', origem_firebird), ('EmpDestino', destino))):
        raise ValueError('Codigos Firebird do pedido nao conferem com o perfil instalado.')
    leitura_producao = empresa if leitura_producao else False
    opcoes = parametros_vendas(config)
    if opcoes['VerificarEstoque'] != 'S':
        raise ValueError('O executor de producao exige verificacao de estoque.')
    janela = (origem_firebird, *janela_vendas_producao(fim, config | {'DataInicialVendas': opcoes['DataInicialVendas']}))
    por_minuto = isinstance(fim, datetime)
    if progresso:
        progresso('coleta')
    sql, binds = consulta_vendas(janela, opcoes, leitura_producao=leitura_producao, por_minuto=por_minuto,
                                 aplicar_filtro_cm=recebimentos is None)
    candidatos = {numero: data for numero, data, _ in origem.execute(sql, binds).fetchall()}
    elegiveis = {}
    if recebimentos is not None:
        sql, binds = consulta_recebimentos_vendas(janela, opcoes, leitura_producao=leitura_producao,
                                                 por_minuto=por_minuto)
        recebimentos.update(grupos_recebimentos_vendas(origem.execute(sql, binds).fetchall(), opcoes))
        elegiveis = {g['origem']: g for g in recebimentos.values() if g['motivo'] is None}
        candidatos = {numero: data for numero, data in candidatos.items() if numero in elegiveis}
        if relatorio is not None:
            relatorio.update(grupos_recebimento=len(recebimentos),
                             vendas_com_recebimento=len({g['origem'] for g in recebimentos.values()}))
    escolhas = escolhas or {}
    if selecionadas is not None:
        candidatos = {numero: data for numero, data in candidatos.items() if numero in selecionadas}
    elif set(escolhas) - set(candidatos):
        raise ValueError('Escolha fora das vendas pendentes.')
    if relatorio is not None:
        relatorio.update(etapa='planejamento', selecionadas=len(candidatos))
    consumo = defaultdict(Decimal)
    registros, stamps = [], {}
    tabela = tabela_leitura('EST007', leitura_producao)
    tabela_produtos = tabela_leitura('EST004', leitura_producao)
    descricoes = {}

    def descricao_original(codigo):
        if codigo not in descricoes:
            linha = auxiliar.execute(f'SELECT DESCPRODUTO FROM {tabela_produtos} WHERE EMPRESA=? AND CODPRODUTO=?',
                                      (destino, codigo)).fetchone()
            descricoes[codigo] = (linha[0] or '').strip() if linha else ''
        return descricoes[codigo]

    if candidatos and progresso:
        progresso('estoque')
    for numero, data in candidatos.items():
        if ao_analisar:
            ao_analisar(numero)
        entrada = None
        diagnostico = {} if detalhes is not None else None
        if detalhes is not None:
            detalhes[numero] = {'data_venda': data.isoformat(timespec='minutes')} if por_minuto and isinstance(data, datetime) else {}
        try:
            linha = origem.execute(
                f'SELECT REGSTAMP FROM {tabela} WHERE EMPRESA=? AND VENDACONTADOR=?', (origem_firebird, numero)
            ).fetchone()
            if not linha:
                raise VendaParaRevisar('venda_ausente_na_origem', 'Venda nao localizada.')
            marcada, entrada = ler_origem(origem, mapa, numero, escolhas.get(numero, {}), opcoes,
                                           leitura_producao=leitura_producao, origem=origem_firebird)
            if marcada:
                raise VendaParaRevisar('marcacao_origem_inconsistente', 'Venda ja marcada.')
            if numero in elegiveis:
                entrada['venda']['CMCONTADOR'] = elegiveis[numero]['cm']
            entrada = completar_substituicoes_auxiliar(auxiliar, entrada, opcoes, leitura_producao=leitura_producao,
                                                       destino=destino)
            _, plano, esperados, quantidades, saldos = preparar_no_auxiliar(
                auxiliar, mapa, entrada, False, consumo, parametros=opcoes, numero_provisorio=1,
                leitura_producao=leitura_producao, origem_firebird=origem_firebird, destino=destino,
                diagnostico=diagnostico,
            )
            if plano is None:
                raise VendaParaRevisar('ja_existe_no_auxiliar', 'Confira o vinculo da venda existente.')
        except VendaParaRevisar as erro:
            detalhe = dict(erro.detalhes)
            outros = detalhe.pop('outros_problemas', [])
            planejados = detalhe.pop('itens_planejados', {})
            if detalhes is not None:
                detalhes[numero]['itens'] = itens_previa(entrada, planejados, {}, diagnostico, descricao_original)
            opcoes_troca = escolhas.get(numero, {})
            detalhe.update(detalhar_estoque(auxiliar, entrada, opcoes_troca, erro, detalhe, leitura_producao,
                                            destino, detalhes is not None))
            if outros:
                detalhe['outros_produtos'] = [
                    dict(motivo=e.motivo, **detalhar_estoque(auxiliar, entrada, opcoes_troca, e, e.detalhes,
                                                           leitura_producao, destino, True))
                    for e in outros
                ]
            registros.append(dict(venda_origem=numero, situacao='pendente_revisao', motivo=erro.motivo, **detalhe))
            continue
        if detalhes is not None:
            detalhes[numero]['itens'] = itens_previa(entrada, esperados, saldos, diagnostico, descricao_original)
        stamps[numero] = linha[0]
        registros.append({**plano, 'situacao': 'apta'})
        for produto, quantidade in quantidades.items():
            consumo[produto] += quantidade
    if ao_analisar:
        ao_analisar(None)
    resultado = preparar_vendas_aptas(registros, contratos, stamps, empresa=empresa, empresa_destino=destino)
    por_numero = {r['venda_origem']: r for r in registros}
    for item in resultado['pendentes']:
        reg = por_numero[item['origem']]
        item.update({k: reg[k] for k in ('produto', 'quantidade', 'saldo', 'sugestao', 'itens_ajustaveis',
                                        'motivo_revisao', 'outros_produtos') if k in reg})
    return resultado


def detalhar_estoque(cursor, entrada, escolhas, erro, detalhe, leitura_producao, destino, listar_alternativas):
    detalhe = dict(detalhe)
    codigo = detalhe.get('produto')
    if not entrada or not codigo or erro.motivo not in (
        'saldo_insuficiente', 'produto_ausente', 'saldo_indisponivel', 'unidade_incompativel',
        'substituto_ausente', 'ajuste_quantidade_invalido', 'ajuste_quantidade_indisponivel',
    ):
        return detalhe
    linhas = linhas_ativas(entrada['itens'], codigo)
    if not linhas:
        codigo = next((orig for orig, t in escolhas.items() if t['codigo'] == codigo), codigo)
        linhas = linhas_ativas(entrada['itens'], codigo)
    if linhas:
        fracao = tem_fracao(linhas)
        quantidade = sum((Decimal(str(item['QTDE'])) for item in linhas), Decimal(0))
        sugestao = sugerir(cursor, codigo, quantidade, leitura_producao=leitura_producao, fracionado=fracao,
                           destino=destino, listar_alternativas=listar_alternativas)
        detalhe.update(produto=codigo, quantidade=format(quantidade, 'f'), sugestao=sugestao)
        if fracao and sugestao['situacao'] == 'sem_candidato':
            detalhe['itens_ajustaveis'] = [dict(item=item['VENDACONTA'], quantidade=format(Decimal(str(item['QTDE'])), 'f'))
                                          for item in linhas if tem_fracao([item])]
        if codigo in escolhas:
            detalhe['motivo_revisao'] = str(erro)
    return detalhe


def itens_previa(entrada, esperados, saldos, diagnostico=None, descricao_original=None):
    itens = []
    for item in (entrada or {}).get('itens', []):
        if (item.get('CANCELADO') or '').strip().upper() == 'S':
            continue
        codigo = (item.get('PRODUTO') or '').strip()
        qtd = Decimal(str(item.get('QTDE') or 0))
        alvo, qtd_alvo, _ = esperados.get(item['VENDACONTA'], (None, None, None))
        nome_aux, saldo = (diagnostico or {}).get(alvo, ('', saldos.get(alvo)))
        nome_original = (diagnostico or {}).get(codigo, (None, None))[0]
        if nome_original is None and descricao_original and codigo:
            nome_original = descricao_original(codigo)
        itens.append(dict(item=item['VENDACONTA'], produto=codigo, quantidade=format(qtd, 'f'),
                          descricao_original=nome_original or None,
                          produto_auxiliar=alvo, quantidade_auxiliar=None if qtd_alvo is None else format(qtd_alvo, 'f'),
                          descricao_auxiliar=nome_aux or None, saldo=None if saldo is None else format(saldo, 'f'),
                          produto_alterado=alvo is not None and alvo != codigo,
                          quantidade_alterada=qtd_alvo is not None and qtd_alvo != qtd))
    return itens
