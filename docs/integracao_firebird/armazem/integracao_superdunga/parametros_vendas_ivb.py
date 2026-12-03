"""Eligibility settings shared by the IVB sales query and the payload builder."""

import re
from datetime import date

from validar_lote_ivb_armazem import INICIO_ACORDADO

PADRAO_VENDAS = {'TipoVenda': 'VE', 'FiltroReceb': 'S', 'TiposReceb': '2,3,12',
                 'SometeFinanceiroGerado': 'S', 'ImportarVBStatusCancelado': 'N',
                 'DataInicialVendas': INICIO_ACORDADO.isoformat(), 'DadosClienteNFCE': 'S', 'ManterNome': 'S',
                 'VerificarEstoque': 'S', 'SimplesNacional': 'N'}


def parametros_vendas(valores=None):
    valores = {} if valores is None else valores
    if not isinstance(valores, dict):
        raise ValueError('Parametros de vendas invalidos.')
    config = {chave: valores.get(chave, valor) for chave, valor in PADRAO_VENDAS.items()}
    data_inicial_vendas(config)
    if not isinstance(config['TipoVenda'], str) or not re.fullmatch(r'[A-Z0-9]{2}', config['TipoVenda']):
        raise ValueError('TipoVenda invalido.')
    for chave in ('FiltroReceb', 'SometeFinanceiroGerado', 'DadosClienteNFCE', 'ManterNome',
                  'VerificarEstoque', 'SimplesNacional'):
        if config[chave] not in ('S', 'N'):
            raise ValueError(f'{chave} invalido.')
    if config['ImportarVBStatusCancelado'] != 'N':
        raise ValueError('ImportarVBStatusCancelado deve permanecer N na homologacao de vendas.')
    tipos = config['TiposReceb']
    if (not isinstance(tipos, str) or len(tipos) > 255 or (tipos and
            not re.fullmatch(r'[0-9]{1,9}(?: *, *[0-9]{1,9})*', tipos)) or (not tipos and config['FiltroReceb'] == 'S')):
        raise ValueError('TiposReceb invalido.')
    config['TiposReceb'] = ','.join(map(str, sorted(set(map(int, tipos.split(',')))))) if tipos else ''
    return config


def data_inicial_vendas(config):
    valor = config['DataInicialVendas']
    if isinstance(valor, str) and re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2}', valor):
        try:
            return date.fromisoformat(valor)
        except ValueError:
            pass
    raise ValueError('DataInicialVendas invalida.')


def cms_validos(config):
    return tuple(map(int, config['TiposReceb'].split(','))) if config['FiltroReceb'] == 'S' else ()


def consulta_vendas(janela, config, *, somente_prontidao_empresa_1=False, leitura_producao=False):
    tabela = ('SD_IVB_VR_E1_EST007' if leitura_producao else
              'SD_IVB_E1_EST007' if somente_prontidao_empresa_1 else 'EST007')
    condicoes = ["TIPOVENDA = ?"]
    params = [*janela, config['TipoVenda']]
    cms = cms_validos(config)
    if cms:
        condicoes.append('CMCONTADOR IN (' + ', '.join('?' for _ in cms) + ')')
        params.extend(cms)
    if config['SometeFinanceiroGerado'] == 'S':
        condicoes.append("FINANCGERADO = 'S'")
    filtros = ' AND '.join(condicoes)
    return f"""SELECT VENDACONTADOR, DTVENDA, CMCONTADOR FROM {tabela}
        WHERE EMPRESA = ? AND DTVENDA >= ? AND DTVENDA < ? AND REGIMPORT = 'N'
          AND COALESCE(CANCELADO, 'N') <> 'S' AND DTCANCELADO IS NULL AND {filtros}
        ORDER BY VENDACONTADOR""", tuple(params)
