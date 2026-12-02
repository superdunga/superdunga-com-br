"""Compile the CADASTROS plan to parameterized statements, without running them."""

import re

from gerar_previa_cadastros_ivb import CADASTROS
from planejar_carga_ivb import CADASTROS_OPCIONAIS, cadastros_da_carga


NOVOS_IDS = {'EST005': 'COMPRACONTADOR', 'EST043': 'FRETECONTADOR', 'CP001': 'CPCONTADOR', 'BNC001': 'MOVCONTADOR',
             'CP003': 'FCONTADOR'}
CHAVES_ORIGEM = {t: chaves for t, (chaves, _) in CADASTROS.items()}
CHAVES_ORIGEM.update(EST005=('COMPRACONTADOR',), EST043=('FRETECONTADOR',))
CHAVES_ORIGEM.update({t: (chave,) for _, _, t, chave in CADASTROS_OPCIONAIS if t != 'BNC014'})


def resolver(valor, reservas):
    if not isinstance(valor, dict):
        return valor
    ref = valor.get('alocar_no_auxiliar')
    if not isinstance(ref, list) or len(ref) != 3 or NOVOS_IDS.get(ref[0]) != ref[1]:
        raise ValueError('Referencia de numeracao desconhecida.')
    numero = reservas.get(tuple(ref))
    if type(numero) is not int or numero <= 0:
        raise ValueError(f'Numero no auxiliar ainda nao reservado: {ref[0]}.{ref[1]}.')
    return numero


def comando_destino(registro, contrato, reservas, empresa):
    tabela = registro['tabela']
    colunas, chaves = contrato['colunas_destino'], contrato['chave']
    campos = registro['campos']
    if (registro['chave'] != chaves or set(campos) != set(colunas) or campos.get('EMPRESA') != empresa
            or not all(re.fullmatch(r'[A-Z][A-Z0-9_]*', campo) for campo in colunas)
            or not set(chaves) <= set(colunas)):
        raise ValueError(f'{tabela}: registro nao corresponde ao contrato da empresa.')
    colunas_sql = ', '.join(colunas)
    parametros_sql = ', '.join('?' for _ in colunas)
    operacao = 'UPDATE OR INSERT' if chaves else 'INSERT'
    matching = f' MATCHING ({", ".join(chaves)})' if chaves else ''
    return {'sql': f'{operacao} INTO {tabela} ({colunas_sql}) VALUES ({parametros_sql}){matching}',
            'parametros': tuple(resolver(campos[campo], reservas) for campo in colunas)}


def comando_marca(registro, empresa):
    tabela = registro['tabela']
    chaves = ('EMPRESA', *CHAVES_ORIGEM[tabela])
    valores = registro['chave']
    if (set(valores) != set(chaves) or valores['EMPRESA'] != empresa
            or registro['campos'] != {'REGIMPORT': 'S', 'REGDISAB': 'S'}):
        raise ValueError(f'{tabela}: marcacao de origem fora do plano.')
    condicoes = ' AND '.join(f'{campo} = ?' for campo in chaves)
    comparacao = 'IS NOT DISTINCT FROM' if 'regimport_esperado' in registro else '='
    return {'sql': f"UPDATE {tabela} SET REGIMPORT = ?, REGDISAB = ? WHERE {condicoes} AND REGIMPORT {comparacao} ?",
            'parametros': ('S', 'S', *(valores[campo] for campo in chaves), registro.get('regimport_esperado', 'N'))}


def compilar(mapa, plano, reservas, empresa=1):
    if empresa != 1 or plano.get('gravacao_habilitada') is not False:
        raise ValueError('Compilacao offline limitada a empresa 1.')
    cadastros_da_carga(mapa)
    destinos = [*mapa['cadastros'], *mapa.get('cadastros_opcionais', []),
                *mapa['financeiro_compra'].values(), mapa['conhecimento_transporte']]
    destinos.extend(e[k] for e in mapa['compras'] for k in ('cabecalho', 'itens'))
    contratos = {item['tabela']: item for item in destinos}
    for item in destinos:
        if item['colunas_destino'] != contratos[item['tabela']]['colunas_destino'] or item['chave'] != contratos[item['tabela']]['chave']:
            raise ValueError(f'Importadores de {item["tabela"]} tem contratos distintos.')
    usadas = set()
    for ref, numero in reservas.items():
        if not isinstance(ref, tuple) or len(ref) != 3 or NOVOS_IDS.get(ref[0]) != ref[1] or type(numero) is not int or numero <= 0:
            raise ValueError('Reserva de numeracao invalida.')
        if (ref[0], numero) in usadas:
            raise ValueError('Numeracao duplicada no auxiliar.')
        usadas.add((ref[0], numero))

    etapas = []
    ordem = ('cadastros', 'compras', 'conhecimentos_transporte')
    if tuple(e['etapa'] for e in plano['etapas']) != ordem:
        raise ValueError('Ordem do plano diferente do IVB.')
    for etapa in plano['etapas']:
        lote = []
        for registro in etapa['registros']:
            if 'destino' not in registro:
                preparacao = {k: v for k, v in registro.items() if k != 'marcar_origem_apos_conferencia'}
                if 'marcar_origem_apos_conferencia' in registro:
                    preparacao['origem_apos_revalidar_vinculo'] = comando_marca(registro['marcar_origem_apos_conferencia'], empresa)
                lote.append(preparacao)
                continue
            destinos_registro = registro['destino'] if isinstance(registro['destino'], list) else [registro['destino']]
            preparado = {'auxiliar': [comando_destino(d, contratos[d['tabela']], reservas, empresa) for d in destinos_registro],
                         'alertas': registro.get('alertas', [])}
            if registro.get('marcar_origem_apos_destino'):
                preparado['origem_apos_commit_auxiliar'] = comando_marca(registro['marcar_origem_apos_destino'], empresa)
            if registro.get('tipo_registro') == 'fornecedor_pontual':
                preparado['tipo_registro'] = 'fornecedor_pontual'
            if 'conferir_fornecedor' in registro:
                fornecedor = registro['conferir_fornecedor']
                preparado['conferir_fornecedor'] = {'cgc': fornecedor['cgc'], 'codigo': resolver(fornecedor['codigo'], reservas)}
            lote.append(preparado)
        etapas.append({'etapa': etapa['etapa'], 'registros': lote})
    return {'gravacao_habilitada': False, 'etapas': etapas}
