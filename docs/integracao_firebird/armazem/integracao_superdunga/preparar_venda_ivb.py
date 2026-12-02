"""Prepare sale records for the configured NFCE batch. No database writes."""

from decimal import Decimal

from gerar_previa_cadastros_ivb import codigo_empresa
from montar_carga_ivb import igual, registro
from parametros_vendas_ivb import cms_validos, parametros_vendas


def preparar_venda(mapa, venda, itens, numero_auxiliar, substituicoes, cliente_origem=None, *,
                   parametros=None, empresa_origem=1, empresa_destino=1):
    empresa_origem, empresa_destino = map(codigo_empresa, (empresa_origem, empresa_destino))
    if mapa.get('formato') != 'superdunga-ivb-mapa-vendas-v1' or mapa.get('gravacao_habilitada') is not False:
        raise ValueError('Mapa NFCE de homologacao invalido.')
    config = parametros_vendas(parametros)
    if config['VerificarEstoque'] == 'N' and substituicoes:
        raise ValueError('Substituicao desativada com VerificarEstoque=N.')
    origem = venda.get('VENDACONTADOR')
    if (type(origem) is not int or origem <= 0 or type(numero_auxiliar) is not int or not 0 < numero_auxiliar <= 2147483647
            or not igual(venda.get('EMPRESA'), empresa_origem) or not igual(venda.get('REGIMPORT'), 'N')
            or not igual(venda.get('TIPOVENDA'), config['TipoVenda'])
            or (config['SometeFinanceiroGerado'] == 'S' and not igual(venda.get('FINANCGERADO'), 'S'))
            or (config['FiltroReceb'] == 'S' and not any(igual(venda.get('CMCONTADOR'), cm) for cm in cms_validos(config)))
            or igual(venda.get('CANCELADO'), 'S') or venda.get('DTCANCELADO') is not None):
        raise ValueError('Venda ou numeracao fora do escopo NFCE da empresa.')

    cliente = venda.get('CLIENTE')
    cadastro = (cliente_origem or {}) if config['DadosClienteNFCE'] == 'S' else {}
    if cadastro and (not igual(cadastro.get('EMPRESA'), empresa_origem) or not igual(cadastro.get('CLICONTADOR'), cliente)):
        raise ValueError('Cliente divergente do codigo usado pelo IVB.')
    cabecalho = registro(mapa['cabecalho'], venda, {
        'EMPRESA': empresa_destino, 'VENDACONTADOR': numero_auxiliar, 'NUMDOC': f'I{origem}', 'CANCELADO': 'N',
        'NOMENFCE': cadastro.get('NOME'), 'DOCNFCE': cadastro.get('CPF' if igual(cadastro.get('TIPOCLIENTE'), 'F') else 'CGC'),
    })

    itens_destino = []
    sequencias = set()
    usadas = set()
    ativos = 0
    for item in itens:
        sequencia = item.get('VENDACONTA')
        if sequencia is None or sequencia in sequencias or not igual(item.get('EMPRESA'), empresa_origem) or not igual(item.get('ITEMVENDACONTADOR'), origem):
            raise ValueError('Item duplicado ou fora da venda de origem.')
        sequencias.add(sequencia)
        codigo = str(item.get('PRODUTO') or '').strip()
        cancelado = igual(item.get('CANCELADO'), 'S')
        if not cancelado:
            quantidade = Decimal(str(item.get('QTDE') or '0'))
            if not codigo or not quantidade.is_finite() or quantidade <= 0:
                raise ValueError('Item ativo com produto ou quantidade invalida.')
            ativos += 1
        troca = substituicoes.get(codigo) if not cancelado else None
        escolhido, descricao = item.get('PRODUTO'), ''
        tributacao = {campo: item.get(campo) for campo in ('CFOPVENDA', 'CSTITEM', 'TRIBUTACAO')}
        if troca is not None:
            escolhido = str(troca.get('codigo') or '').strip()
            if config['ManterNome'] == 'S':
                descricao = str(troca.get('descricao_original_auxiliar') or '').strip()
                if not descricao:
                    raise ValueError('Substituicao sem descricao original do auxiliar.')
            if not escolhido or escolhido == codigo:
                raise ValueError('Substituicao sem codigo novo.')
            if config['SimplesNacional'] == 'S':
                fiscal = troca.get('tributacao_substituto')
                if not isinstance(fiscal, dict) or fiscal.keys() != tributacao.keys():
                    raise ValueError('Substituicao sem tributacao do produto no auxiliar.')
                tributacao = fiscal
            usadas.add(codigo)
        itens_destino.append(registro(mapa['itens'], item, {
            'EMPRESA': empresa_destino, 'ITEMVENDACONTADOR': numero_auxiliar, 'PRODUTO': escolhido,
            **tributacao,
            'USAR_OBSPROD': 'S' if descricao else 'N', 'NOME_OBSPROD': descricao, 'USERLANC': 1,
        }))
    if not ativos or usadas != substituicoes.keys():
        raise ValueError('Venda sem itens ativos ou substituicao sem item correspondente.')
    return {'gravacao_habilitada': False, 'venda_origem': origem, 'venda_auxiliar_teste': numero_auxiliar,
            'cabecalho': cabecalho, 'itens': itens_destino, 'financeiro_copiado': False}
