"""Build in-memory IVB payloads from fully supplied snapshots; never execute SQL."""

from planejar_carga_ivb import cadastros_da_carga
from parametros_entradas_ivb import FAMILIAS_COMPRAS, entradas_habilitadas
from validar_lote_ivb_armazem import chave_nfe_compra


def igual(a, b):
    return a is not None and b is not None and str(a).rstrip() == str(b).rstrip()


def pendente(linha, empresa):
    return igual(linha.get('EMPRESA'), empresa) and igual(linha.get('REGIMPORT'), 'N')


def registro(spec, origem, substituicoes):
    valores = {}
    for campo in spec['colunas_destino']:
        vinculo = spec['ligacoes'][campo]
        tipo = vinculo['tipo']
        if campo in substituicoes:
            if tipo in ('leitura_jdbc', 'literal_jdbc'):
                raise ValueError(f'{spec["tabela"]}.{campo}: substituicao conflita com o vinculo do IVB.')
            valores[campo] = substituicoes[campo]
        elif tipo == 'leitura_jdbc':
            campo_lido = vinculo['campo_lido'].upper()
            if campo_lido not in origem:
                raise ValueError(f'{spec["tabela"]}.{campo}: faltou {campo_lido} no snapshot.')
            valores[campo] = origem[campo_lido]
        elif tipo == 'literal_jdbc':
            valores[campo] = vinculo['valor']
        else:
            raise ValueError(f'{spec["tabela"]}.{campo}: valor calculado ainda nao mapeado.')
    return {'tabela': spec['tabela'], 'chave': spec['chave'], 'campos': valores}


def marca(tabela, **chave):
    return {'tabela': tabela, 'chave': chave, 'campos': {'REGIMPORT': 'S', 'REGDISAB': 'S'}}


def montar_fornecedor_pontual(mapa, linha, codigo_origem, cgc, empresa):
    if (not linha or not cgc or not igual(linha.get('EMPRESA'), empresa)
            or not igual(linha.get('FCONTADOR'), codigo_origem) or not igual(linha.get('CGC'), cgc)):
        return None
    spec = next((s for s in mapa.get('cadastros_pontuais_separados', []) if s['tabela'] == 'CP003'), None)
    if not spec:
        return None
    codigo = {'alocar_no_auxiliar': ['CP003', 'FCONTADOR', linha['FCONTADOR']]}
    atualizar = None
    if not (igual(linha.get('REGIMPORT'), 'S') and igual(linha.get('REGDISAB'), 'S')):
        atualizar = marca('CP003', EMPRESA=empresa, FCONTADOR=linha['FCONTADOR'])
        atualizar['regimport_esperado'] = linha.get('REGIMPORT')
    return {'tipo_registro': 'fornecedor_pontual', 'destino': registro(spec, linha, {'EMPRESA': empresa, 'FCONTADOR': codigo}),
            'marcar_origem_apos_destino': atualizar}


def montar_cadastros(mapa, dados, empresa=1):
    contratos = {c['tabela']: c for c in (*mapa['cadastros'], *mapa.get('cadastros_opcionais', []))}
    ordem = cadastros_da_carga(mapa)
    if set(dados) != {tabela for tabela, _, _ in ordem}:
        raise ValueError('Snapshot incompleto dos cadastros ativos.')
    lotes = []
    for tabela, chaves, marcar in ordem:
        vistos = set()
        for linha in dados[tabela]:
            if not igual(linha.get('EMPRESA'), empresa) or (marcar and not pendente(linha, empresa)):
                continue
            chave = {campo: linha.get(campo) for campo in chaves}
            identificador = tuple(str(v).rstrip() for v in chave.values())
            if any(v is None or not str(v).strip() for v in chave.values()) or identificador in vistos:
                raise ValueError(f'{tabela}: chave de origem vazia ou duplicada.')
            vistos.add(identificador)
            lotes.append({'destino': registro(contratos[tabela], linha, {'EMPRESA': empresa}),
                          'marcar_origem_apos_destino': marca(tabela, EMPRESA=empresa, **chave) if marcar else None})
    return lotes


def montar_financeiro(mapa, linhas, tipo_doc, id_origem, id_destino, empresa):
    if set(linhas) != {'CP001', 'BNC001'}:
        raise ValueError('Snapshot financeiro incompleto: CP001 e BNC001 devem ser informadas, mesmo vazias.')
    comandos = []
    alertas = []
    for tabela, chave in [('CP001', 'CPCONTADOR'), ('BNC001', 'MOVCONTADOR')]:
        vistos = set()
        for linha in linhas[tabela]:
            if not (igual(linha.get('EMPRESA'), empresa) and igual(linha.get('TIPODOCORIGEM'), tipo_doc)
                    and igual(linha.get('NUMDOCORIGEM'), id_origem)):
                raise ValueError(f'{tabela}: lancamento financeiro fora da compra ou frete de origem.')
            chave_origem = linha.get(chave)
            if chave_origem is None or str(chave_origem).rstrip() in vistos:
                raise ValueError(f'{tabela}: chave financeira ausente ou duplicada.')
            vistos.add(str(chave_origem).rstrip())
            especiais = {'EMPRESA': empresa, chave: {'alocar_no_auxiliar': [tabela, chave, chave_origem]}}
            if tabela == 'CP001':
                especiais['NUMDOCORIGEM'] = id_destino
            else:
                alertas.append('O IVB preserva NUMDOCORIGEM do principal em BNC001; conferir esse vinculo no auxiliar.')
            comandos.append(registro(mapa['financeiro_compra'][tabela], linha, especiais))
    return comandos, list(dict.fromkeys(alertas))


def identidade_compra(nota, tipos):
    return (tipos, str(nota.get('FORNECEDOR') or '').strip(), str(nota.get('NUMDOC') or '').rstrip())


def texto_chave_nfe(linha):
    return str(linha.get('CHAVENFE') or '').strip()


def classificar_compra_existente(nota, existentes, conflitos_chave, empresa, tipos):
    if not existentes:
        if conflitos_chave:
            return {'situacao': 'revisar', 'motivo': 'chave_nfe_ja_presente_no_auxiliar', 'ocorrencias': conflitos_chave}
        return None
    ids = [linha['COMPRACONTADOR'] for linha in existentes]
    if len(ids) != 1 or type(ids[0]) is not int or ids[0] <= 0:
        return {'situacao': 'revisar', 'motivo': 'compra_ambigua_no_auxiliar', 'ocorrencias': ids}
    origem, destino = texto_chave_nfe(nota), texto_chave_nfe(existentes[0])
    chave = chave_nfe_compra(origem)
    sem_chave = ('', '0' * 44)
    if not ((chave and chave == destino) or (origem in sem_chave and destino in sem_chave)) or (
            conflitos_chave and conflitos_chave != ids):
        return {'situacao': 'revisar', 'motivo': 'chave_nfe_conflitante_na_compra_existente', 'ocorrencias': ids}
    return {
        'situacao': 'ja_existe_no_auxiliar',
        'compra_auxiliar': ids[0],
        'conferir_compra_auxiliar': {'tipos': tipos, 'fornecedor': nota['FORNECEDOR'], 'documento': nota['NUMDOC'],
                                     'chave': destino, 'codigo': ids[0]},
        'marcar_origem_apos_conferencia': marca('EST005', EMPRESA=empresa, COMPRACONTADOR=nota['COMPRACONTADOR']),
    }


def montar_compra(mapa, nota, itens, fornecedores_auxiliar, cgc_origem, conflitos_chave_auxiliar,
                  financeiro, empresa=1, financ_nota_compra=True, verificar_fornecedor=True, existentes_auxiliar=()):
    tipo = str(nota.get('TIPONOTA', '')).rstrip()
    if tipo not in ('RV', 'SV', 'CS') or not pendente(nota, empresa) or not igual(nota.get('CLASSIFICACAO'), '1'):
        return {'situacao': 'fora_dos_criterios'}
    origem = nota.get('COMPRACONTADOR')
    if origem is None or not str(nota.get('NUMDOC') or '').strip():
        return {'situacao': 'revisar', 'motivo': 'identificacao_da_nota_incompleta'}
    tipos = ('RV',) if tipo == 'RV' else ('SV', 'CS')
    existente = classificar_compra_existente(nota, existentes_auxiliar, conflitos_chave_auxiliar, empresa, tipos)
    if existente:
        return existente
    fornecedor = nota.get('FORNECEDOR')
    if verificar_fornecedor:
        fornecedores = [f['FCONTADOR'] for f in fornecedores_auxiliar if f.get('FCONTADOR') is not None
                        and igual(f.get('EMPRESA'), empresa) and igual(f.get('CGC'), cgc_origem)] if cgc_origem else []
        if len(fornecedores) != 1:
            motivo = 'importador_pontual_de_fornecedor_necessario' if not fornecedores else 'fornecedor_ambiguo'
            return {'situacao': 'revisar', 'motivo': motivo}
        fornecedor = fornecedores[0]
    if not itens:
        return {'situacao': 'revisar', 'motivo': 'nota_sem_itens'}
    spec = next(e for e in mapa['compras'] if tipo in e['tipos'].split('/'))
    destino = {'alocar_no_auxiliar': ['EST005', 'COMPRACONTADOR', origem]}
    comandos = [registro(spec['cabecalho'], nota, {'EMPRESA': empresa, 'COMPRACONTADOR': destino,
                                                  'FORNECEDOR': fornecedor})]
    vistos = set()
    for item in itens:
        ordem = item.get('COMPRACONTA')
        if (not igual(item.get('EMPRESA'), empresa) or not igual(item.get('ITEMCOMPRACONTADOR'), origem)
                or ordem is None or str(ordem).rstrip() in vistos):
            raise ValueError('Item nao pertence ao cabecalho ou esta duplicado.')
        vistos.add(str(ordem).rstrip())
        comandos.append(registro(spec['itens'], item, {'EMPRESA': empresa, 'ITEMCOMPRACONTADOR': destino}))
    alertas = []
    if financ_nota_compra:
        lancamentos, alertas = montar_financeiro(mapa, financeiro, 'COMPR' if tipo == 'RV' else 'COMCS', origem, destino, empresa)
        comandos.extend(lancamentos)
    plano = {'situacao': 'montada_offline', 'destino': comandos, 'alertas': alertas,
             'marcar_origem_apos_destino': marca('EST005', EMPRESA=empresa, COMPRACONTADOR=origem)}
    if verificar_fornecedor:
        plano['conferir_fornecedor'] = {'cgc': cgc_origem, 'codigo': fornecedor}
    return plano


def montar_frete(mapa, frete, duplicatas_auxiliar, financeiro, empresa=1, financ_nota_compra=True):
    if not pendente(frete, empresa) or not igual(frete.get('CLASSIFICACAO'), '1'):
        return {'situacao': 'fora_dos_criterios'}
    origem = frete.get('FRETECONTADOR')
    if origem is None or not str(frete.get('TRANSPORTADORA') or '').strip() or not str(frete.get('NUMDOC') or '').strip():
        return {'situacao': 'revisar', 'motivo': 'identificacao_do_frete_incompleta'}
    if duplicatas_auxiliar:
        if len(duplicatas_auxiliar) == 1 and type(duplicatas_auxiliar[0]) is int and duplicatas_auxiliar[0] > 0:
            return {'situacao': 'ja_existe_no_auxiliar', 'frete_auxiliar': duplicatas_auxiliar[0],
                    'marcar_origem_apos_conferencia': marca('EST043', EMPRESA=empresa, FRETECONTADOR=origem)}
        return {'situacao': 'revisar', 'motivo': 'possivel_frete_duplicado_no_auxiliar', 'ocorrencias': duplicatas_auxiliar}
    destino = {'alocar_no_auxiliar': ['EST043', 'FRETECONTADOR', origem]}
    comandos = [registro(mapa['conhecimento_transporte'], frete, {'EMPRESA': empresa, 'FRETECONTADOR': destino})]
    alertas = []
    if financ_nota_compra:
        lancamentos, alertas = montar_financeiro(mapa, financeiro, 'FRETE', origem, destino, empresa)
        comandos.extend(lancamentos)
    return {'situacao': 'montada_offline', 'destino': comandos, 'alertas': alertas,
            'marcar_origem_apos_destino': marca('EST043', EMPRESA=empresa, FRETECONTADOR=origem)}


def montar_botao_cadastros(mapa, snapshot, empresa=1, *, parametros=None, empresa_destino=None):
    opcoes = entradas_habilitadas(parametros)
    cadastros = montar_cadastros(mapa, snapshot['cadastros'], empresa)
    fornecedores_auxiliar = {str(l['FCONTADOR']).rstrip(): l for l in snapshot['fornecedores_auxiliar']
                             if igual(l.get('EMPRESA'), empresa if empresa_destino is None else empresa_destino)}
    for cadastro in cadastros:
        destino = cadastro['destino']
        if destino['tabela'] == 'CP003':
            linha = destino['campos']
            fornecedores_auxiliar[str(linha['FCONTADOR']).rstrip()] = linha

    compras = []
    ids_compras = set()
    chaves_compras = set()
    documentos_compras = set()
    for chave_opcao, tipos in FAMILIAS_COMPRAS:
        if not opcoes[chave_opcao]:
            continue
        for entrada in snapshot['compras']:
            nota = entrada['nota']
            if not any(igual(nota.get('TIPONOTA'), tipo) for tipo in tipos):
                continue
            if pendente(nota, empresa) and nota.get('COMPRACONTADOR') is not None:
                chave = str(nota['COMPRACONTADOR']).rstrip()
                if chave in ids_compras:
                    raise ValueError('Compra duplicada no snapshot de origem.')
                ids_compras.add(chave)
                chave_nfe = chave_nfe_compra(nota.get('CHAVENFE'))
                if chave_nfe and chave_nfe in chaves_compras:
                    compras.append({'origem': nota['COMPRACONTADOR'], 'situacao': 'revisar',
                                    'motivo': 'chave_nfe_repetida_no_lote_de_origem'})
                    continue
                if chave_nfe:
                    chaves_compras.add(chave_nfe)
                identidade = identidade_compra(nota, tipos)
                if all(identidade[1:]):
                    if identidade in documentos_compras:
                        compras.append({'origem': nota['COMPRACONTADOR'], 'situacao': 'revisar',
                                        'motivo': 'documento_repetido_no_lote_de_origem'})
                        continue
                    documentos_compras.add(identidade)
            argumentos = (entrada['itens'], fornecedores_auxiliar.values(), entrada['cgc_origem'],
                          entrada['conflitos_chave_auxiliar'], entrada['financeiro'], empresa,
                          opcoes['FinancNotaCompra'], opcoes['VerificarFornecedor'], entrada.get('existentes_auxiliar', ()))
            resultado = montar_compra(mapa, nota, *argumentos)
            if resultado.get('motivo') == 'importador_pontual_de_fornecedor_necessario':
                pontual = montar_fornecedor_pontual(mapa, entrada.get('fornecedor_pontual'), nota.get('FORNECEDOR'),
                                                    entrada['cgc_origem'], empresa)
                if pontual:
                    chave = ('pontual', str(nota['FORNECEDOR']).rstrip())
                    fornecedores_auxiliar[chave] = pontual['destino']['campos']
                    compras.append(pontual)
                    resultado = montar_compra(mapa, nota, *argumentos)
            compras.append({'origem': nota.get('COMPRACONTADOR'), **resultado})
    fretes = [{'origem': entrada['frete']['FRETECONTADOR'], **montar_frete(
        mapa, entrada['frete'], entrada['duplicatas_auxiliar'], entrada['financeiro'], empresa, opcoes['FinancNotaCompra'],
    )} for entrada in snapshot['fretes']] if opcoes['ImportConhTransporte'] else []
    return {'gravacao_habilitada': False, 'etapas': [
        {'etapa': 'cadastros', 'registros': cadastros},
        {'etapa': 'compras', 'registros': compras},
        {'etapa': 'conhecimentos_transporte', 'registros': fretes},
    ]}
