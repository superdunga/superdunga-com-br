"""Purchase and CT-e switches shared by collection and planning."""

PARAMETROS_ENTRADAS = ('ImportNTRevenda', 'ImportNTConsumo', 'ImportConhTransporte',
                       'FinancNotaCompra', 'VerificarFornecedor')
FAMILIAS_COMPRAS = (('ImportNTRevenda', ('RV',)), ('ImportNTConsumo', ('SV', 'CS')))


def entradas_habilitadas(parametros=None):
    parametros = {} if parametros is None else parametros
    opcoes = {}
    for chave in PARAMETROS_ENTRADAS:
        valor = parametros.get(chave, 'S')
        if valor not in ('S', 'N'):
            raise ValueError(f'{chave} invalido.')
        opcoes[chave] = valor == 'S'
    return opcoes
