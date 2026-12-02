"""Run CADASTROS before preparing VENDAS on the same two local test copies."""

from contextlib import closing
from datetime import date, datetime, time, timedelta

from controle_lote_vendas_ivb import registrar_previa_teste
from homologar_cadastros_ivb import executar_nas_copias
from homologar_vendas_ivb import caminho_teste
from parametros_vendas_ivb import consulta_vendas, data_inicial_vendas, parametros_vendas
from planejar_carga_ivb import selecionar_cadastros_opcionais


def janela_vendas_teste(fim, parametros=None):
    inicio = data_inicial_vendas(parametros_vendas(parametros))
    if type(fim) is not date or not inicio <= fim < date.max:
        raise ValueError('A data final deve ser igual ou posterior a data inicial configurada.')
    return (1, datetime.combine(inicio, time.min), datetime.combine(fim + timedelta(days=1), time.min))


def selecionar_vendas_teste(fdb, auxiliar, fim, *, parametros=None):
    janela = janela_vendas_teste(fim, parametros)
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    principal = caminho_teste(arquivo.with_name('principal_teste.fdb'), 'principal_teste.fdb')
    if principal.samefile(arquivo):
        raise ValueError('As copias de origem e destino devem ser distintas.')
    with closing(fdb.connect(dsn=str(principal), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as origem:
        origem.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        with closing(origem.cursor()) as cursor:
            sql, binds = consulta_vendas(janela, parametros_vendas(parametros))
            cursor.execute(sql, binds)
            return [{'venda_origem': codigo} for codigo, _, _ in cursor]


def preparar_fluxo_teste(fdb, auxiliar, mapa_cadastros, mapa_vendas, selecao=None, *, fim=None, parametros=None):
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    config = parametros_vendas(parametros)
    if selecao is None:
        janela_vendas_teste(fim, config)
    elif fim is not None:
        raise ValueError('Informe a selecao manual ou a data final da selecao automatica, nao ambas.')
    mapa_selecionado = selecionar_cadastros_opcionais(mapa_cadastros, parametros or {})
    cadastros = executar_nas_copias(fdb, arquivo.parent, mapa_selecionado, parametros=parametros)
    if cadastros['situacao'] != 'concluida_em_homologacao':
        return {'situacao': 'entradas_pendentes', 'cadastros': cadastros, 'previa_vendas': None}
    if selecao is None:
        selecao = selecionar_vendas_teste(fdb, arquivo, fim, parametros=config)
    if not selecao:
        return {'situacao': 'sem_vendas_pendentes', 'cadastros': cadastros, 'previa_vendas': None}
    previa = registrar_previa_teste(fdb, arquivo, mapa_vendas, selecao, parametros=config)
    situacao = ('aguardando_confirmacao_das_vendas' if any(v['situacao'] == 'apta' for v in previa['vendas'])
                else 'sem_vendas_aptas')
    return {'situacao': situacao, 'cadastros': cadastros, 'previa_vendas': previa}
