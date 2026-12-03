"""Eligibility settings shared by the IVB sales query and the payload builder."""

import re
from datetime import date, datetime, time, timedelta

from validar_lote_ivb_armazem import INICIO_ACORDADO
from gerar_previa_cadastros_ivb import codigo_empresa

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


def janela_vendas_producao(fim, config):
    inicio = data_inicial_vendas(config)
    if type(fim) is date and 'HoraInicialVendas' not in config and inicio <= fim < date.max:
        return datetime.combine(inicio, time.min), datetime.combine(fim + timedelta(days=1), time.min)
    hora = config.get('HoraInicialVendas')
    if (type(fim) is datetime and fim.tzinfo is None and fim.second == fim.microsecond == 0
            and isinstance(hora, str) and re.fullmatch(r'[0-9]{2}:[0-9]{2}', hora)):
        primeiro = datetime.combine(inicio, time.fromisoformat(hora))
        if primeiro <= fim:
            # Half-open range includes all seconds in the final selected minute.
            return primeiro, fim + timedelta(minutes=1)
    raise ValueError('Intervalo de vendas invalido.')


def cms_validos(config):
    return tuple(map(int, config['TiposReceb'].split(','))) if config['FiltroReceb'] == 'S' else ()


def tabela_leitura(tabela, leitura_producao):
    if tabela not in ('EST004', 'EST007', 'EST008', 'CR002', 'SALDO', 'EMPRESA'):
        raise ValueError('Objeto de leitura de vendas invalido.')
    if not leitura_producao:
        return tabela
    empresa = codigo_empresa(1 if leitura_producao is True else leitura_producao)
    return f'SD_IVB_VR_E{empresa}_{tabela}'


def consulta_vendas(janela, config, *, somente_prontidao_empresa_1=False, leitura_producao=False, por_minuto=False):
    tabela = ('SD_IVB_E1_EST007' if somente_prontidao_empresa_1 and not leitura_producao
              else tabela_leitura('EST007', leitura_producao))
    condicoes = ["TIPOVENDA = ?"]
    params = [*janela, config['TipoVenda']]
    cms = cms_validos(config)
    if cms:
        condicoes.append('CMCONTADOR IN (' + ', '.join('?' for _ in cms) + ')')
        params.extend(cms)
    if config['SometeFinanceiroGerado'] == 'S':
        condicoes.append("FINANCGERADO = 'S'")
    filtros = ' AND '.join(condicoes)
    data_venda = 'DTLANC' if por_minuto else 'DTVENDA'
    return f"""SELECT VENDACONTADOR, {data_venda}, CMCONTADOR FROM {tabela}
        WHERE EMPRESA = ? AND {data_venda} >= ? AND {data_venda} < ? AND REGIMPORT = 'N'
          AND COALESCE(CANCELADO, 'N') <> 'S' AND DTCANCELADO IS NULL AND {filtros}
        ORDER BY VENDACONTADOR""", tuple(params)
