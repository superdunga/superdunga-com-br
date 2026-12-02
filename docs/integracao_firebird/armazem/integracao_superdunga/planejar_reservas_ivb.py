"""Prepare IVB number allocation for an isolated test. Does not access Firebird."""

from compilar_carga_ivb import NOVOS_IDS


LIMITE_INTEGER = 2147483647


def referencias(plano):
    if plano.get('gravacao_habilitada') is not False:
        raise ValueError('A numeracao so pode ser planejada offline.')
    proprietarios = {}
    dependencias = set()
    for etapa in plano['etapas']:
        for registro in etapa['registros']:
            destinos = registro.get('destino', [])
            for destino in destinos if isinstance(destinos, list) else [destinos]:
                tabela = destino['tabela']
                if destino['campos'].get('EMPRESA') != 1:
                    raise ValueError('Numeracao limitada a empresa 1 do Armazem.')
                for campo, valor in destino['campos'].items():
                    if not isinstance(valor, dict):
                        continue
                    ref = valor.get('alocar_no_auxiliar')
                    if not isinstance(ref, list) or len(ref) != 3 or NOVOS_IDS.get(ref[0]) != ref[1] or ref[2] is None:
                        raise ValueError('Referencia de numeracao invalida.')
                    ref = tuple(ref)
                    if (tabela, campo) == ref[:2]:
                        if ref in proprietarios.setdefault(tabela, {}):
                            raise ValueError('Mais de um registro pretende usar a mesma numeracao de origem.')
                        proprietarios[tabela][ref] = None
                    else:
                        dependencias.add(ref)
    if dependencias - {ref for refs in proprietarios.values() for ref in refs}:
        raise ValueError('Item ou financeiro sem cabecalho para numerar.')
    return {tabela: tuple(proprietarios[tabela]) for tabela in sorted(proprietarios)}


def descrever_consultas(plano):
    tabelas = referencias(plano)
    return {
        'gravacao_habilitada': False,
        'tabelas_a_reservar': tuple(tabelas),
        'consultas': {tabela: {'sql': f'SELECT COALESCE(MAX({NOVOS_IDS[tabela]}), 0) FROM {tabela} WHERE EMPRESA = ?',
                               'parametros': (1,)} for tabela in tabelas},
    }


def numerar_para_teste(plano, maximos):
    """Calculate the IVB numbers from simulated maxima, never from an unlocked snapshot."""
    tabelas = referencias(plano)
    if set(tabelas) != set(maximos):
        raise ValueError('Maximos de teste incompletos ou inesperados.')
    resultado = {}
    for tabela, refs in tabelas.items():
        maximo = maximos[tabela]
        if type(maximo) is not int or maximo < 0:
            raise ValueError(f'{tabela}: maximo de origem invalido.')
        if tabela == 'CP003':
            fixos = [r['destino']['campos']['FCONTADOR'] for r in plano['etapas'][0]['registros']
                     if r.get('destino', {}).get('tabela') == 'CP003']
            maximo = max((maximo, *(int(n) for n in fixos)))
        if maximo + len(refs) > LIMITE_INTEGER:
            raise ValueError(f'{tabela}: numeracao fora do limite da coluna INTEGER.')
        resultado.update(zip(refs, range(maximo + 1, maximo + 1 + len(refs)), strict=True))
    return resultado
