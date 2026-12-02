"""Audit a selected purchase batch and its replay on two isolated Firebird copies."""

import argparse
import json
import re
from collections import Counter
from contextlib import ExitStack, closing
from decimal import Decimal
from pathlib import Path

from coletar_carga_ivb import coletar_em_transacao
from consultar_estoque_ivb_auxiliar import consultar_estoque
from homologar_cadastros_ivb import caminhos_copias, executar_nas_copias
from montar_carga_ivb import montar_botao_cadastros
from planejar_carga_ivb import selecionar_cadastros_opcionais
from planejar_reservas_ivb import descrever_consultas, numerar_para_teste


TABELAS = ('EST005', 'EST006', 'EST022', 'EST043', 'CP001', 'BNC001')
CAMPOS_CP = ('NUMPARCELA', 'PARCELA', 'DTVENC', 'VALORCOMPRA', 'VLRPARCELA',
             'VLRRESTANTE', 'VLRPAGO', 'DTPAGTO', 'STATUS')


def ler(cursor, sql, binds=()):
    return cursor.execute(sql, binds).fetchall()


def conferir_isolamento(cursor, caminho):
    nome, = ler(cursor, "SELECT RDB$GET_CONTEXT('SYSTEM','DB_NAME') FROM RDB$DATABASE")[0]
    if Path(nome).resolve(strict=True) != caminho:
        raise RuntimeError('Conexao nao aponta para a copia esperada.')
    for tabela, coluna in (('RDB$TRIGGERS', 'RDB$TRIGGER'), ('RDB$PROCEDURES', 'RDB$PROCEDURE'),
                           ('RDB$FUNCTIONS', 'RDB$FUNCTION'), ('RDB$PACKAGES', 'RDB$PACKAGE')):
        fonte = coluna + ('_BODY_SOURCE' if tabela == 'RDB$PACKAGES' else '_SOURCE')
        registros = ler(cursor, f'SELECT {coluna}_NAME, {fonte} FROM {tabela} WHERE COALESCE(RDB$SYSTEM_FLAG, 0) = 0')
        externos = [nome.strip() for nome, sql in registros if sql and re.search(
            r'\bON\s+EXTERNAL\b|\bEXTERNAL\s+NAME\b', sql, re.I)]
        if externos:
            raise RuntimeError(f'Rotinas externas na copia exigem revisao: {tabela}: {externos}')
    if ler(cursor, 'SELECT RDB$RELATION_NAME FROM RDB$RELATIONS WHERE RDB$EXTERNAL_FILE IS NOT NULL'):
        raise RuntimeError('Copia possui tabelas externas.')


def estado(cursor, notas):
    contagens = {t: ler(cursor, f'SELECT COUNT(*) FROM {t} WHERE EMPRESA = 1')[0][0] for t in TABELAS}
    linhas = {}
    for nota in notas:
        id_nota = nota['auxiliar']
        cabecalho = ler(cursor, 'SELECT NUMDOC, FORNECEDOR, CHAVENFE FROM EST005 WHERE EMPRESA = 1 AND COMPRACONTADOR = ?', (id_nota,))
        itens = ler(cursor, 'SELECT COMPRACONTA, PRODUTO, QTDE FROM EST006 WHERE EMPRESA = 1 AND ITEMCOMPRACONTADOR = ? ORDER BY COMPRACONTA', (id_nota,))
        cp = ler(cursor, f"SELECT CPCONTADOR, FCONTADOR, {', '.join(CAMPOS_CP)} FROM CP001 "
                 "WHERE EMPRESA = 1 AND TIPODOCORIGEM = 'COMPR' AND NUMDOCORIGEM = ? ORDER BY CPCONTADOR", (id_nota,))
        linhas[id_nota] = (cabecalho, itens, cp)
    return contagens, linhas


def homologar(fdb, pasta, mapa, config, ids):
    pasta, caminhos = caminhos_copias(pasta)
    executar = lambda: executar_nas_copias(fdb, pasta, mapa, parametros=config, somente_compras=ids)
    with ExitStack() as pilha:
        principal, auxiliar = [pilha.enter_context(closing(fdb.connect(
            dsn=str(c), user='SYSDBA', charset='UTF8', no_db_triggers=True))) for c in caminhos]
        origem, destino = [pilha.enter_context(closing(c.cursor())) for c in (principal, auxiliar)]
        for c in (principal, auxiliar):
            c.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        conferir_isolamento(origem, caminhos[0])
        conferir_isolamento(destino, caminhos[1])
        snapshot = coletar_em_transacao(origem, destino, mapa, parametros=config, somente_compras=ids)
        compras = {e['nota']['COMPRACONTADOR']: e for e in snapshot['compras']}
        plano = montar_botao_cadastros(mapa, snapshot, parametros=config)
        registros = [r for r in plano['etapas'][1]['registros'] if r.get('tipo_registro') != 'fornecedor_pontual']
        if (set(compras) != set(ids) or {r['origem'] for r in registros} != set(ids)
                or any(r['situacao'] != 'montada_offline' for r in registros)):
            raise RuntimeError(f'Lote nas copias difere da previa: {[(r["origem"], r["situacao"], r.get("motivo")) for r in registros]}')
        numeracao = descrever_consultas(plano)
        maximos = {t: ler(destino, q['sql'], q['parametros'])[0][0] for t, q in numeracao['consultas'].items()}
        reservas = numerar_para_teste(plano, maximos)
        notas = [{'origem': i, 'auxiliar': reservas['EST005', 'COMPRACONTADOR', i],
                  'documento': compras[i]['nota']['NUMDOC'].strip()} for i in ids]
        quantidades = Counter()
        for e in compras.values():
            for item in e['itens']:
                quantidades[item['PRODUTO'].strip()] += item['QTDE']
        antes, registros_antes = estado(destino, notas)
        if any(any(linhas) for linhas in registros_antes.values()):
            raise RuntimeError('Numeracao proposta tem registros preexistentes; nenhuma nota gravada.')
        principal.rollback()
        auxiliar.rollback()
        def saldos():
            return {p['codigo']: p['estoque_ivb'] for p in consultar_estoque(auxiliar, quantidades)['produtos']}
        estoque_antes = saldos()
        if any(s is None for s in estoque_antes.values()):
            raise RuntimeError(f'Produtos sem saldo consultavel: {[p for p, s in estoque_antes.items() if s is None]}')
        primeira = executar()
        if primeira['situacao'] != 'concluida_em_homologacao':
            raise RuntimeError(primeira)
        estoque_depois = saldos()
        auxiliar.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        depois, primeira_leitura = estado(destino, notas)
        auxiliar.rollback()
        segunda = executar()
        estoque_reexecucao = saldos()
        auxiliar.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        fim, segunda_leitura = estado(destino, notas)
        auxiliar.rollback()
        principal.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        marcacoes = {i: ler(origem, 'SELECT REGIMPORT, REGDISAB FROM EST005 WHERE EMPRESA = 1 AND COMPRACONTADOR = ?', (i,))
                     for i in ids}
        principal.rollback()
    estoque = []
    for cod, qtd in sorted(quantidades.items()):
        a, d, r = (s[cod] for s in (estoque_antes, estoque_depois, estoque_reexecucao))
        delta = Decimal(d) - Decimal(a) if d is not None else None
        estoque.append({'produto': cod, 'antes': a, 'depois': d, 'reexecucao': r, 'quantidade_notas': qtd,
                        'variacao': delta, 'confere': delta == qtd})
    for nota in notas:
        compra = compras[nota['origem']]
        cabecalho, itens, cp = primeira_leitura[nota['auxiliar']]
        esperado = [(r['COMPRACONTA'], r['PRODUTO'], r['QTDE']) for r in compra['itens']]
        titulos = compra['financeiro'].get('CP001', [])
        nota['itens'] = len(itens)
        nota['itens_conferem'] = itens == esperado
        nota['cabecalho_confere'] = (len(cabecalho) == 1 and cabecalho[0][0].strip() == nota['documento']
                                    and cabecalho[0][2] == compra['nota']['CHAVENFE'])
        nota['contas_pagar'] = [{'origem': fonte['CPCONTADOR'], 'auxiliar': alvo[0],
                                 'valor': alvo[6], 'vencimento': alvo[4],
                                 'confere': tuple(fonte[c] for c in CAMPOS_CP) == alvo[2:]
                                 and alvo[1] == cabecalho[0][1]}
                                for fonte, alvo in zip(titulos, cp)]
        nota['contas_conferem'] = len(cp) == len(titulos) and all(t['confere'] for t in nota['contas_pagar'])
    return {
        'empresa': 1, 'gravacao_producao': False, 'primeira': primeira, 'segunda': segunda,
        'incrementos': {t: depois[t] - antes[t] for t in TABELAS},
        'notas': notas, 'estoque': estoque,
        'sem_duplicidade': depois == fim and primeira_leitura == segunda_leitura and estoque_depois == estoque_reexecucao
        and segunda['situacao'] == 'concluida_em_homologacao' and segunda['marcacoes_origem'] == 0
        and all(total['gravados'] == 0 and total.get('fornecedores_pontuais', 0) == 0 for total in segunda['totais'].values()),
        'origem_marcada_na_copia': all(v == [('S', 'S')] for v in marcacoes.values()),
    }


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('pasta', type=Path)
    ap.add_argument('mapa', type=Path)
    ap.add_argument('config', type=Path)
    ap.add_argument('saida', type=Path)
    ap.add_argument('ids', nargs='+', type=int)
    args = ap.parse_args()
    cfg = json.loads(args.config.read_text(encoding='utf-8-sig'))
    if cfg.get('formato') != 'superdunga-ivb-config-homologacao-v1' or cfg.get('empresa') != 1:
        ap.error('Configuracao esperada da empresa 1.')
    if len(set(args.ids)) != len(args.ids) or args.saida.exists():
        ap.error('IDs duplicados ou relatorio ja existe.')
    config = cfg['parametros']
    mapa = selecionar_cadastros_opcionais(json.loads(args.mapa.read_text(encoding='utf-8-sig')), config)
    import fdb
    resultado = homologar(fdb, args.pasta, mapa, config, tuple(sorted(args.ids)))
    with args.saida.open('x', encoding='utf-8') as arq:
        json.dump(resultado, arq, indent=2, default=str)
    print(json.dumps({k: v for k, v in resultado.items() if k not in ('notas', 'estoque')}, default=str))
    print(f"Estoque: {sum(p['confere'] for p in resultado['estoque'])}/{len(resultado['estoque'])}")
    print(f"Notas e financeiro conferidos: {sum(n['cabecalho_confere'] and n['itens_conferem'] and n['contas_conferem'] for n in resultado['notas'])}/{len(resultado['notas'])}")
    print(f'Relatorio: {args.saida}')


if __name__ == '__main__':
    main()
