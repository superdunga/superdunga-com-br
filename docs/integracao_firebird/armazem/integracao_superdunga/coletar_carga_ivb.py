"""Read the inputs for the IVB CADASTROS plan using supplied Firebird connections."""

import re
from contextlib import closing
from gerar_previa_cadastros_ivb import codigo_empresa

from montar_carga_ivb import igual, montar_botao_cadastros
from parametros_entradas_ivb import FAMILIAS_COMPRAS, entradas_habilitadas
from planejar_carga_ivb import cadastros_da_carga
from validar_lote_ivb_armazem import compras_com_chave_nfe


def colunas_origem(spec, *extras):
    diretas = {info['campo_lido'].upper() for info in spec['ligacoes'].values()
               if info['tipo'] == 'leitura_jdbc'}
    colunas = tuple(sorted(diretas | set(extras)))
    if any(not re.fullmatch(r'[A-Z][A-Z0-9_]*', x) for x in colunas):
        raise ValueError('Nome de coluna invalido no mapa do IVB.')
    return colunas


def linhas(cursor, tabela, colunas, filtro, parametros, ordem=()):
    # Table, filter and sort expressions come from the fixed queries below.
    ordenar = ' ORDER BY ' + ', '.join(ordem) if ordem else ''
    cursor.execute(f'SELECT {", ".join(colunas)} FROM {tabela} WHERE {filtro}{ordenar}', parametros)
    return [dict(zip(colunas, linha, strict=True)) for linha in cursor]


def consultar_financeiro(origem, mapa, empresa, tipo_doc, numero):
    return {
        tabela: linhas(origem, tabela, colunas_origem(mapa[tabela], 'EMPRESA', chave, 'TIPODOCORIGEM', 'NUMDOCORIGEM'),
                      'EMPRESA = ? AND TIPODOCORIGEM = ? AND NUMDOCORIGEM = ?', (empresa, tipo_doc, numero), (chave,))
        for tabela, chave in (('CP001', 'CPCONTADOR'), ('BNC001', 'MOVCONTADOR'))
    }


def compras_por_documento(cursor, empresa, fornecedor, documento, tipos):
    filtro = 'TIPONOTA IN (' + ', '.join('?' for _ in tipos) + ')'
    return linhas(cursor, 'EST005', ('COMPRACONTADOR', 'CHAVENFE'),
                  f'EMPRESA = ? AND FORNECEDOR = ? AND NUMDOC = ? AND {filtro}',
                  (empresa, fornecedor, documento, *tipos), ('COMPRACONTADOR',))


def coletar_compras(origem, destino, mapa, empresa, fornecedores_planejados, opcoes, ids=None, *, empresa_destino=None):
    empresa_destino = empresa if empresa_destino is None else empresa_destino
    compras = []
    for etapa, (chave, tipos), tabela_itens, tipo_doc in zip(mapa['compras'], FAMILIAS_COMPRAS, ('EST006', 'EST022'),
                                                   ('COMPR', 'COMCS'), strict=True):
        if (tuple(etapa['tipos'].split('/')) != tipos or etapa['cabecalho']['tabela'] != 'EST005'
                or etapa['itens']['tabela'] != tabela_itens):
            raise ValueError('Mapa de compras fora da ordem ou das tabelas esperadas.')
        if not opcoes[chave]:
            continue
        filtro_tipo = 'TIPONOTA IN (' + ', '.join('?' for _ in tipos) + ')'
        filtro_ids = '' if ids is None else ' AND COMPRACONTADOR IN (' + ', '.join('?' for _ in ids) + ')'
        notas = linhas(origem, 'EST005', colunas_origem(etapa['cabecalho'], 'EMPRESA', 'COMPRACONTADOR', 'FORNECEDOR',
                                                        'NUMDOC', 'TIPONOTA', 'CLASSIFICACAO', 'REGIMPORT', 'CHAVENFE'),
                       f"EMPRESA = ? AND CLASSIFICACAO = '1' AND REGIMPORT = 'N' AND {filtro_tipo}{filtro_ids}",
                       (empresa, *tipos, *(ids or ())), ('COMPRACONTADOR',))
        for nota in notas:
            codigo = nota['COMPRACONTADOR']
            existentes = compras_por_documento(destino, empresa_destino, nota['FORNECEDOR'], nota['NUMDOC'], tipos)
            conflitos = compras_com_chave_nfe(destino, empresa_destino, nota['CHAVENFE'])
            entrada = {'nota': nota, 'existentes_auxiliar': existentes, 'conflitos_chave_auxiliar': conflitos}
            if existentes or conflitos:
                compras.append({**entrada, 'itens': [], 'cgc_origem': None, 'financeiro': {}})
                continue
            itens = linhas(origem, tabela_itens, colunas_origem(etapa['itens'], 'EMPRESA', 'ITEMCOMPRACONTADOR', 'COMPRACONTA'),
                           'EMPRESA = ? AND ITEMCOMPRACONTADOR = ?', (empresa, codigo), ('COMPRACONTA',))
            cgc = (linhas(origem, 'CP003', ('CGC',), 'EMPRESA = ? AND FCONTADOR = ?', (empresa, nota['FORNECEDOR']))
                   if opcoes['VerificarFornecedor'] else [])
            cgc_origem = cgc[0]['CGC'] if len(cgc) == 1 else None
            fornecedores = [f['FCONTADOR'] for f in fornecedores_planejados if igual(f['CGC'], cgc_origem)]
            fornecedor_pontual = None
            if cgc_origem and not fornecedores:
                spec = next((s for s in mapa.get('cadastros_pontuais_separados', []) if s['tabela'] == 'CP003'), None)
                if spec:
                    registros = linhas(origem, 'CP003', colunas_origem(spec, 'EMPRESA', 'FCONTADOR', 'CGC', 'REGIMPORT', 'REGDISAB'),
                                       'EMPRESA = ? AND FCONTADOR = ?', (empresa, nota['FORNECEDOR']))
                    fornecedor_pontual = registros[0] if len(registros) == 1 else None
            compras.append({**entrada, 'itens': itens, 'cgc_origem': cgc_origem,
                            'fornecedor_pontual': fornecedor_pontual,
                            'financeiro': (consultar_financeiro(origem, mapa['financeiro_compra'], empresa, tipo_doc, codigo)
                                           if opcoes['FinancNotaCompra'] else {})})
    return compras


def coletar_fretes(origem, destino, mapa, empresa, opcoes, *, empresa_destino=None):
    empresa_destino = empresa if empresa_destino is None else empresa_destino
    if not opcoes['ImportConhTransporte']:
        return []
    spec = mapa['conhecimento_transporte']
    if spec['tabela'] != 'EST043':
        raise ValueError('Mapa de frete fora da tabela esperada.')
    fretes = linhas(origem, 'EST043', colunas_origem(spec, 'EMPRESA', 'FRETECONTADOR', 'CLASSIFICACAO', 'REGIMPORT',
                                                    'NUMDOC', 'TRANSPORTADORA'),
                    "EMPRESA = ? AND CLASSIFICACAO = '1' AND REGIMPORT = 'N'", (empresa,), ('FRETECONTADOR',))
    resultado = []
    for frete in fretes:
        duplicatas = linhas(destino, 'EST043', ('FRETECONTADOR',), 'EMPRESA = ? AND TRANSPORTADORA = ? AND NUMDOC = ?',
                            (empresa_destino, frete['TRANSPORTADORA'], frete['NUMDOC']), ('FRETECONTADOR',))
        resultado.append({'frete': frete, 'duplicatas_auxiliar': [f['FRETECONTADOR'] for f in duplicatas],
                          'financeiro': (consultar_financeiro(origem, mapa['financeiro_compra'], empresa,
                                                            'FRETE', frete['FRETECONTADOR'])
                                         if opcoes['FinancNotaCompra'] else {})})
    return resultado


def coletar_em_transacao(origem, destino, mapa, empresa=1, *, parametros=None, somente_compras=None, empresa_destino=None):
    empresa = codigo_empresa(empresa)
    empresa_destino = empresa if empresa_destino is None else codigo_empresa(empresa_destino)
    if not mapa.get('somente_leitura') or mapa.get('gravacao_habilitada') is not False:
        raise ValueError('Mapa de leitura invalido.')
    opcoes = entradas_habilitadas(parametros)
    if somente_compras is not None and (not somente_compras or any(type(i) is not int or i <= 0 for i in somente_compras)):
        raise ValueError('Informe IDs positivos para a selecao de compras.')
    contratos = {c['tabela']: c for c in (*mapa['cadastros'], *mapa.get('cadastros_opcionais', []))}
    cadastros = {t: [] if somente_compras is not None else linhas(origem, t, colunas_origem(contratos[t], 'EMPRESA', *chaves, *(['REGIMPORT'] if marcar else [])),
                          "EMPRESA = ? AND REGIMPORT = 'N'" if marcar else 'EMPRESA = ?', (empresa,), chaves)
                for t, chaves, marcar in cadastros_da_carga(mapa)}
    fornecedores = (linhas(destino, 'CP003', ('EMPRESA', 'FCONTADOR', 'CGC'), 'EMPRESA = ?', (empresa_destino,))
                    if opcoes['VerificarFornecedor'] and any(opcoes[chave] for chave, _ in FAMILIAS_COMPRAS) else [])
    projetados = {str(f['FCONTADOR']).rstrip(): f for f in (*fornecedores, *cadastros['CP003'])}
    compras = coletar_compras(origem, destino, mapa, empresa, projetados.values(), opcoes, somente_compras,
                              empresa_destino=empresa_destino)
    fretes = [] if somente_compras is not None else coletar_fretes(origem, destino, mapa, empresa, opcoes,
                                                                   empresa_destino=empresa_destino)
    return {'cadastros': cadastros, 'fornecedores_auxiliar': fornecedores, 'compras': compras, 'fretes': fretes}


def produtos_auxiliar_compras(destino, compras, empresa):
    produtos = sorted({str(item['PRODUTO']).strip() for entrada in compras
                       if igual(entrada['nota'].get('TIPONOTA'), 'RV')
                       for item in entrada['itens'] if item.get('PRODUTO') is not None
                       and str(item['PRODUTO']).strip()})
    encontrados = set()
    for inicio in range(0, len(produtos), 500):
        lote = produtos[inicio:inicio + 500]
        filtro = 'EMPRESA = ? AND CODPRODUTO IN (' + ', '.join('?' for _ in lote) + ')'
        encontrados.update(str(r['CODPRODUTO']).strip()
                           for r in linhas(destino, 'EST004', ('CODPRODUTO',), filtro, (empresa, *lote)))
    return encontrados


def coletar_carga_ivb(principal, auxiliar, mapa, empresa=1, *, parametros=None, auditar_produtos=False, empresa_destino=None):
    from fdb.ibase import isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait

    tpb = bytes((isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait))
    principal.begin(tpb=tpb)
    try:
        auxiliar.begin(tpb=tpb)
        try:
            with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                snapshot = coletar_em_transacao(origem, destino, mapa, empresa, parametros=parametros,
                                                empresa_destino=empresa_destino)
                if auditar_produtos:
                    snapshot['produtos_auxiliar_compras'] = produtos_auxiliar_compras(destino, snapshot['compras'],
                        codigo_empresa(empresa if empresa_destino is None else empresa_destino))
                return snapshot
        finally:
            auxiliar.rollback()
    finally:
        principal.rollback()


def preparar_previa_cadastros_compras(principal, auxiliar, mapa, *, parametros=None, empresa_origem=1, empresa_destino=None):
    snapshot = coletar_carga_ivb(principal, auxiliar, mapa, empresa_origem, parametros=parametros,
                                empresa_destino=empresa_destino)
    return montar_botao_cadastros(mapa, snapshot, empresa_origem, parametros=parametros, empresa_destino=empresa_destino)
