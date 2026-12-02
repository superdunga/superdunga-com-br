"""Coordinate one phase against authenticated adapters. Does not open database connections."""

from copy import deepcopy

from controle_producao_ivb import FASES_COM_GRAVACAO


def executar_fase(controle, lote, fase, *, identidades, auxiliar, principal=None):
    grava = fase in FASES_COM_GRAVACAO
    if grava != (principal is not None):
        raise ValueError('Conectores incompativeis com a fase.')
    tentativa = controle.iniciar(lote, fase, identidades=identidades)
    pedido = {'empresa': 1, 'lote': lote, 'fase': fase, 'tentativa': tentativa}
    integrados, pendentes = [], []
    etapa = 'retorno_auxiliar'
    try:
        resposta = auxiliar(pedido.copy())
        validar_recibo(resposta, pedido, 'auxiliar')
        integrados, pendentes = resposta['integrados'], resposta['pendentes']
        if grava:
            etapa = 'diario_auxiliar'
            controle.registrar_auxiliar(lote, tentativa, operacoes=integrados)
            etapa = 'confirmacao_principal'
            recibo = principal(pedido.copy(), deepcopy(integrados))
            validar_recibo(recibo, pedido, 'principal')
            if recibo['integrados'] != integrados or recibo['pendentes']:
                raise ValueError('Marcacao da origem nao corresponde ao auxiliar.')
    except Exception as erro:
        resultado = {'situacao': 'inconclusivo', 'etapa': etapa, 'diagnostico': type(erro).__name__,
                     'integrados': integrados, 'pendentes': pendentes}
    else:
        resultado = {'situacao': 'confirmado', 'integrados': integrados, 'pendentes': pendentes}
    controle.concluir(lote, tentativa, resultado=resultado)
    return controle.relatorio(lote)


def validar_recibo(resposta, pedido, lado):
    if (not isinstance(resposta, dict) or resposta.get('lado') != lado
            or any(resposta.get(k) != v for k, v in pedido.items())
            or resposta.get('situacao') != 'confirmado'
            or not isinstance(resposta.get('integrados'), list)
            or not isinstance(resposta.get('pendentes'), list)):
        raise ValueError('Comprovante invalido ou de outra tentativa.')
