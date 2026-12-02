"""Audit one complete company 1 batch and its replay on restored local copies."""

import json
import sys
from contextlib import ExitStack, closing
from datetime import date, datetime, timedelta, timezone
from hashlib import sha256
from pathlib import Path
from zipfile import ZipFile

from coletar_carga_ivb import coletar_em_transacao
from consultar_estoque_ivb_auxiliar import SQL_ESTOQUE_IVB
from consultar_substitutos_ivb import SQL_ITENS
from disparar_ivb_teste import confirmar_execucao_teste, disparar_fluxo_teste
from homologar_cadastros_ivb import caminhos_copias
from homologar_compras_ivb import conferir_isolamento
from homologar_fluxo_ivb import selecionar_vendas_teste
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from planejar_carga_ivb import selecionar_cadastros_opcionais


TABELAS = ('EST005', 'EST006', 'EST022', 'EST043', 'CP001', 'BNC001', 'EST007', 'EST008', 'CR001')


def medir_saldo(cursor, codigo):
    linha = cursor.execute(SQL_ESTOQUE_IVB, (1, codigo)).fetchone()
    return 'produto_ausente' if linha is None else 'saldo_indisponivel' if linha[1] is None else str(linha[1])


def testar(fdb, pasta, jar, perfil, fim):
    _, (principal, auxiliar) = caminhos_copias(pasta)
    if (auxiliar.name != 'auxiliar_teste.fdb' or perfil.get('empresa') != 1
            or perfil.get('gravacao_producao') is not False):
        raise ValueError('Perfil fora de homologacao.')
    config = perfil['parametros']
    with ZipFile(jar) as ivb:
        mapa = mapear(ivb, incluir_opcionais=True)
        vendas = mapear_vendas(ivb)
    selecionado = selecionar_cadastros_opcionais(mapa, config)
    instante = datetime.now(timezone(timedelta(hours=-3)))
    relatorio = {'empresa': 1, 'gravacao_producao': False, 'ate': fim.isoformat()}
    produtos = set()

    def ler(caminho):
        con = fdb.connect(dsn=str(caminho), user='SYSDBA', charset='UTF8', no_db_triggers=True)
        with closing(con.cursor()) as cur:
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            conferir_isolamento(cur, caminho)
        return con

    def medir():
        with closing(ler(auxiliar)) as con, closing(con.cursor()) as cur:
            return {
                'contagens': {t: cur.execute(f'SELECT COUNT(*) FROM {t} WHERE EMPRESA=1').fetchone()[0]
                              for t in TABELAS},
                'cp': str(cur.execute("SELECT CAST(SUM(VLRPARCELA) AS NUMERIC(18,2)) FROM CP001 WHERE EMPRESA=1").fetchone()[0]),
                'estoque': {p: medir_saldo(cur, p) for p in sorted(produtos)},
            }

    def assinatura_diretos():
        with closing(ler(auxiliar)) as con, closing(con.cursor()) as cur:
            retorno = {}
            for tabela, chave, campos, condicao in (
                ('EST005', 'COMPRACONTADOR', 'NUMDOC, CHAVENFE, FORNECEDOR, TIPONOTA', 'COMPRACONTADOR <= ?'),
                ('EST007', 'VENDACONTADOR', 'NUMDOC, CHAVENFCE, DOCORIGEMGERADO, TOTGERAL',
                 "VENDACONTADOR <= ? AND COALESCE(TIPOGERADO,'') <> 'IMP'"),
            ):
                limite = maximos[tabela]
                h = sha256()
                for linha in cur.execute(f'SELECT {chave}, {campos} FROM {tabela} '
                                         f'WHERE EMPRESA=1 AND {condicao} ORDER BY {chave}', (limite,)):
                    h.update((repr(linha) + '\n').encode('utf-8'))
                retorno[tabela] = h.hexdigest()
            return retorno

    candidatas = selecionar_vendas_teste(fdb, auxiliar, fim, parametros=config)
    with ExitStack() as pilha:
        co, ca = (pilha.enter_context(closing(ler(c))) for c in (principal, auxiliar))
        fonte, alvo = (pilha.enter_context(closing(c.cursor())) for c in (co, ca))
        carga = coletar_em_transacao(fonte, alvo, selecionado, parametros=config)
        relatorio['origens_compras'] = [c['nota']['COMPRACONTADOR'] for c in carga['compras']]
        relatorio['origens_cte'] = [c['frete']['FRETECONTADOR'] for c in carga['fretes']]
        for entrada in carga['compras']:
            if entrada['nota']['TIPONOTA'].strip() == 'RV':
                produtos.update(str(i['PRODUTO']).strip() for i in entrada['itens'] if i.get('PRODUTO'))
        for venda in candidatas:
            produtos.update(p.strip() for p, _ in fonte.execute(SQL_ITENS, (1, venda['venda_origem'])) if p)
        maximos = {t: alvo.execute(f'SELECT COALESCE(MAX({chave}),0) FROM {t} WHERE EMPRESA=1').fetchone()[0]
                   for t, chave in [('EST005', 'COMPRACONTADOR'), ('EST007', 'VENDACONTADOR')]}
    relatorio['antes'] = medir()
    diretos = assinatura_diretos()

    def executar(tempo):
        return disparar_fluxo_teste(fdb, auxiliar, mapa, vendas, modo='manual', instante=tempo,
                                   fim=fim, parametros=config, publicar_pendencias=True)

    primeira = executar(instante)
    relatorio['primeira'] = primeira
    relatorio['apos_entradas'] = medir()
    if primeira['situacao'] == 'aguardando_confirmacao_das_vendas':
        previa = primeira['previa_vendas']
        relatorio['confirmacao'] = confirmar_execucao_teste(fdb, auxiliar, vendas, previa['lote_id'], parametros=config)
        relatorio['apos_vendas'] = medir()
        relatorio['confirmacao_repetida_igual'] = (
            confirmar_execucao_teste(fdb, auxiliar, vendas, previa['lote_id'], parametros=config)
            == relatorio['confirmacao'] and medir() == relatorio['apos_vendas'])
    else:
        relatorio['apos_vendas'] = relatorio['apos_entradas']
    if primeira['situacao'] in ('aguardando_confirmacao_das_vendas', 'sem_vendas_aptas', 'sem_vendas_pendentes'):
        relatorio['reexecucao'] = executar(instante + timedelta(seconds=1))
        relatorio['reexecucao_sem_alteracoes'] = medir() == relatorio['apos_vendas']
    relatorio['diretos_preservados'] = assinatura_diretos() == diretos
    return relatorio


if __name__ == '__main__':
    import fdb

    pasta, jar, config, destino = map(Path, sys.argv[1:5])
    if destino.exists():
        raise ValueError('O relatorio ja existe.')
    resultado = testar(fdb, pasta, jar, json.loads(config.read_text(encoding='utf-8-sig')),
                       date.fromisoformat(sys.argv[5]))
    with destino.open('x', encoding='utf-8') as arq:
        json.dump(resultado, arq, indent=2)
    primeira = resultado['primeira']
    print('ENTRADAS', primeira['situacao'], primeira['cadastros'])
    print('VENDAS', resultado.get('confirmacao', {}).get('totais'))
    print('PENDENTES', [(v['venda_origem'], v.get('motivo')) for v in
                        (primeira.get('previa_vendas') or {}).get('vendas', []) if v['situacao'] == 'pendente_revisao'])
    print('REEXECUCAO', resultado.get('reexecucao_sem_alteracoes'), 'DIRETOS', resultado['diretos_preservados'])
    print('RELATORIO', destino)
