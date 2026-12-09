"""Eligibility settings shared by the IVB sales query and the payload builder."""

import re
from collections import defaultdict
from datetime import date, datetime, time, timedelta
from decimal import Decimal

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
    if 'VendaPrincipal' in valores:
        numero = valores['VendaPrincipal']
        if type(numero) is not int or not 1 <= numero <= 2147483647:
            raise ValueError('Numero de venda invalido.')
        config['VendaPrincipal'] = numero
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
    if tabela not in ('EST004', 'EST007', 'EST008', 'CR001', 'CR002', 'SALDO', 'EMPRESA'):
        raise ValueError('Objeto de leitura de vendas invalido.')
    if not leitura_producao:
        return tabela
    empresa = codigo_empresa(1 if leitura_producao is True else leitura_producao)
    return f'SD_IVB_VR_E{empresa}_{tabela}'


def consulta_vendas(janela, config, *, somente_prontidao_empresa_1=False, leitura_producao=False, por_minuto=False,
                    aplicar_filtro_cm=True):
    tabela = ('SD_IVB_E1_EST007' if somente_prontidao_empresa_1 and not leitura_producao
              else tabela_leitura('EST007', leitura_producao))
    condicoes = ["TIPOVENDA = ?"]
    params = [*janela, config['TipoVenda']]
    if 'VendaPrincipal' in config:
        condicoes.append('VENDACONTADOR = ?')
        params.append(config['VendaPrincipal'])
    cms = cms_validos(config) if aplicar_filtro_cm else ()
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


def consulta_recebimentos_vendas(janela, config, *, leitura_producao=False, por_minuto=False):
    cabecalhos, params = consulta_vendas(janela, config, leitura_producao=leitura_producao,
                                        por_minuto=por_minuto, aplicar_filtro_cm=False)
    tabela = tabela_leitura('EST007', leitura_producao)
    cr = tabela_leitura('CR001', leitura_producao)
    candidatos = cabecalhos.rsplit('ORDER BY VENDACONTADOR', 1)[0]
    # Firebird can widen SUM to INT128, which the legacy fdb driver cannot fetch.
    return f"""WITH CANDIDATOS AS ({candidatos})
        SELECT V.VENDACONTADOR, V.CMCONTADOR, V.TOTGERAL,
               C.CMCONTADOR, CAST(SUM(C.VLRPARCELA) AS NUMERIC(18, 8)),
               COUNT(C.CRCONTADOR), COUNT(C.VLRPARCELA)
        FROM CANDIDATOS P
        JOIN {tabela} V ON V.EMPRESA = ? AND V.VENDACONTADOR = P.VENDACONTADOR
        LEFT JOIN {cr} C ON C.EMPRESA = V.EMPRESA AND C.NUMDOCORIGEM = V.VENDACONTADOR
                         AND C.TIPODOCORIGEM = 'VENDA'
        GROUP BY V.VENDACONTADOR, V.CMCONTADOR, V.TOTGERAL, C.CMCONTADOR
        ORDER BY V.VENDACONTADOR, C.CMCONTADOR""", (*params, janela[0])


def grupos_recebimentos_vendas(linhas, config):
    por_venda = defaultdict(dict)
    cms = cms_validos(config)
    for venda, cm_original, total, cm, valor, parcelas, parcelas_com_valor in linhas:
        if not parcelas:
            if cm_original != 1:
                continue
            cm, valor = 1, total
        if cm in por_venda[venda]:
            raise ValueError('Grupo de recebimento duplicado.')
        valor = Decimal(str(valor)) if valor is not None else None
        por_venda[venda][cm] = (cm_original, total, valor, parcelas, parcelas_com_valor)

    grupos = {}
    for venda, recebimentos in por_venda.items():
        validos = [cm for cm in recebimentos if cm is not None and (not cms or cm in cms)]
        for cm in validos:
            cm_original, total, valor, parcelas, parcelas_com_valor = recebimentos[cm]
            outros_cms = []
            incompleto = valor is None or parcelas != parcelas_com_valor
            if len(validos) == 1 and len(recebimentos) > 1:
                # Keep one sale and one set of stock movements when only this CM passes the filter.
                incompleto = any(c is None or v is None or p != qtd_valores
                                 for c, (_, _, v, p, qtd_valores) in recebimentos.items())
                valor = None if incompleto else sum(r[2] for r in recebimentos.values())
                parcelas = sum(r[3] for r in recebimentos.values())
                outros_cms = sorted(c for c in recebimentos if c is not None and c != cm)
            if incompleto or valor is None or valor <= 0:
                motivo = 'valor_invalido'
            elif len(validos) > 1:
                motivo = 'multiplos_cms'
            elif total is None or valor != Decimal(str(total)):
                motivo = 'recebimento_diferente_da_venda'
            else:
                motivo = None
            chave = f'{venda}:{cm}'
            grupos[chave] = dict(chave=chave, origem=venda, cm=cm, cm_original=cm_original,
                                 valor=None if valor is None else format(valor, 'f'), parcelas=parcelas, motivo=motivo,
                                 total_principal=None if total is None else str(total))
            if outros_cms:
                grupos[chave]['cms_somados'] = outros_cms
    return grupos
