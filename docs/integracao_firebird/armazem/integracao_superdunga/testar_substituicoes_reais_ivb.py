"""Run two approved substitutions only on previously isolated Armazem copies."""

import argparse
import json
from contextlib import closing
from decimal import Decimal
from pathlib import Path
from zipfile import ZipFile

from consultar_substitutos_ivb import ESTOQUE, SQL_ITENS, sugerir
from homologar_cadastros_ivb import caminhos_copias
from homologar_compras_ivb import conferir_isolamento
from homologar_vendas_ivb import confirmar_previa_teste, estoque, prever_aptas_teste
from mapear_vendas_ivb import mapear_vendas
from parametros_vendas_ivb import parametros_vendas


def manual(cursor, original, sugerido, quantidade):
    linha = cursor.execute(f"""
        SELECT FIRST 1 E.CODPRODUTO, E.DESCPRODUTO, {ESTOQUE}
        FROM EST004 E JOIN EST004 O ON O.EMPRESA = E.EMPRESA AND O.CODPRODUTO = ?
        WHERE E.EMPRESA = 1 AND E.CODPRODUTO NOT IN (?, ?) AND E.GRUPO = O.GRUPO
          AND E.PVENDA1 > O.PVENDA1 * 0.80 AND E.PVENDA1 < O.PVENDA1 * 1.10
          AND {ESTOQUE} >= ?
        ORDER BY 3 DESC, E.CODPRODUTO
    """, (original, original, sugerido, quantidade)).fetchone()
    return (linha[0].strip(), (linha[1] or '').strip()) if linha else (None, None)


def escolher(origem, destino, pendentes):
    casos = []
    usados = set()
    for item in pendentes:
        venda = item['venda_origem']
        ativos = origem.execute(SQL_ITENS, (1, venda)).fetchall()
        if len(ativos) != 1:
            continue
        original, quantidade = ativos[0]
        original = original.strip()
        if original in usados or original != item['produto'] or quantidade <= 0:
            continue
        sugerido = sugerir(destino, original, quantidade)
        if sugerido['situacao'] != 'encontrado':
            continue
        codigo, descricao = sugerido['codigo'], sugerido['descricao']
        if casos:
            codigo, descricao = manual(destino, original, codigo, quantidade)
        if not codigo or codigo in usados:
            continue
        desc_original, = destino.execute(
            'SELECT DESCPRODUTO FROM EST004 WHERE EMPRESA=1 AND CODPRODUTO=?', (original,)).fetchone()
        if not (desc_original or '').strip():
            continue
        casos.append(dict(venda=venda, original=original, descricao_original=desc_original.strip(),
                          substituto=codigo, descricao_substituto=descricao, quantidade=quantidade,
                          modo='manual' if casos else 'sugestao_ivb',
                          sugerido_ivb=sugerido['codigo'], criterio_ivb=sugerido['criterio']))
        usados.update((original, codigo))
        if len(casos) == 2:
            break
    if len(casos) != 2:
        raise RuntimeError('Nao foram encontrados dois casos simples com substitutos distintos.')
    return casos


def homologar(fdb, pasta, mapa, cfg, relatorio):
    pasta, (principal, auxiliar) = caminhos_copias(pasta)
    if auxiliar.name != 'auxiliar_teste.fdb' or relatorio.get('empresa') != 1 or relatorio.get('gravacao_producao') is not False:
        raise ValueError('Copia de vendas ou relatorio de empresa 1 invalido.')
    if parametros_vendas(cfg)['ManterNome'] != 'S':
        raise ValueError('Este teste exige ManterNome=S no perfil usado na previa.')
    pendentes = [v for v in relatorio['previa'] if v.get('motivo') == 'saldo_insuficiente']
    def abrir(p):
        return closing(fdb.connect(dsn=str(p), user='SYSDBA', charset='UTF8', no_db_triggers=True))

    def ler_estoque(con, codigos):
        con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        with closing(con.cursor()) as cursor:
            saldos = {codigo: estoque(cursor, codigo) for codigo in codigos}
        con.rollback()
        return saldos

    def itens(con, ids):
        con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        with closing(con.cursor()) as cursor:
            linhas = [cursor.execute("""
                SELECT V.VENDACONTADOR, I.PRODUTO, I.QTDE, I.USAR_OBSPROD, I.NOME_OBSPROD
                FROM EST007 V JOIN EST008 I ON I.EMPRESA=V.EMPRESA AND I.ITEMVENDACONTADOR=V.VENDACONTADOR
                WHERE V.EMPRESA=1 AND V.TIPOGERADO='IMP' AND V.DOCORIGEMGERADO=?
                  AND COALESCE(I.CANCELADO,'N') <> 'S'""", (i,)).fetchall() for i in ids]
        con.rollback()
        return linhas

    with abrir(principal) as origem, abrir(auxiliar) as destino:
        origem.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        destino.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        with closing(origem.cursor()) as fonte, closing(destino.cursor()) as alvo:
            conferir_isolamento(fonte, principal)
            conferir_isolamento(alvo, auxiliar)
            casos = escolher(fonte, alvo, pendentes)
        origem.rollback()
        destino.rollback()
        ids = [c['venda'] for c in casos]
        if any(itens(destino, ids)):
            raise RuntimeError('Venda selecionada ja presente no auxiliar antes do teste.')
        codigos = {c[k] for c in casos for k in ('original', 'substituto')}
        antes = ler_estoque(destino, codigos)
        escolhas = [{'venda_origem': c['venda'], 'substituicoes': {c['original']: {'codigo': c['substituto']}}}
                    for c in casos]
        sem_aprovacao = prever_aptas_teste(fdb, auxiliar, mapa, escolhas, parametros=cfg)
        if [p.get('motivo') for p in sem_aprovacao] != ['substituicao_nao_aprovada'] * 2:
            raise RuntimeError('A previa nao bloqueou as escolhas sem aprovacao.')
        aprovadas = [dict(s, substituicao_aprovada=True) for s in escolhas]
        previa = prever_aptas_teste(fdb, auxiliar, mapa, aprovadas, parametros=cfg)
        if [p['situacao'] for p in previa] != ['apta'] * 2:
            raise RuntimeError(f'Escolhas nao aptas; sem gravacao: {previa}')
        primeira = confirmar_previa_teste(fdb, auxiliar, mapa, aprovadas, previa, parametros=cfg)
        depois = ler_estoque(destino, codigos)
        gravados = itens(destino, ids)
        segunda = confirmar_previa_teste(fdb, auxiliar, mapa, aprovadas, previa, parametros=cfg)
        repeticao = ler_estoque(destino, codigos)
        duplicou = gravados != itens(destino, ids) or depois != repeticao
    for c, linhas in zip(casos, gravados, strict=True):
        esperado = (c['substituto'], c['quantidade'], 'S', c['descricao_original'])
        valor = tuple(x.strip() if isinstance(x, str) else x for x in linhas[0][1:]) if len(linhas) == 1 else None
        o, s = c['original'], c['substituto']
        c.update(venda_auxiliar=linhas[0][0] if len(linhas) == 1 else None,
                 saldo_original_antes=antes[o], saldo_original_depois=depois[o],
                 saldo_substituto_antes=antes[s], saldo_substituto_depois=depois[s],
                 descricao_gravada=valor[-1] if valor else None, item_confere=valor == esperado,
                 saldo_confere=antes[o] == depois[o] and antes[s] - depois[s] == Decimal(c['quantidade']))
    return dict(empresa=1, gravacao_producao=False, sem_aprovacao=sem_aprovacao, casos=casos,
                primeira=primeira, segunda=segunda, reexecucao_sem_duplicar=not duplicou)


def main():
    ap = argparse.ArgumentParser(description=__doc__)
    for nome in ('copias', 'jar', 'config', 'previa', 'saida'):
        ap.add_argument(nome, type=Path)
    args = ap.parse_args()
    if args.saida.exists():
        ap.error('O relatorio ja existe.')
    import fdb
    config = json.loads(args.config.read_text(encoding='utf-8-sig'))
    if config.get('empresa') != 1 or config.get('gravacao_producao') is not False:
        ap.error('Use somente o perfil de homologacao da empresa 1.')
    with ZipFile(args.jar) as original:
        mapa = mapear_vendas(original)
    previa = json.loads(args.previa.read_text(encoding='utf-8-sig'))
    resultado = homologar(fdb, args.copias, mapa, config['parametros'], previa)
    with args.saida.open('x', encoding='utf-8') as arquivo:
        json.dump(resultado, arquivo, default=str, indent=2)
    for c in resultado['casos']:
        print(' | '.join(str(c[k]) for k in ('modo', 'venda', 'original', 'substituto', 'quantidade',
              'saldo_substituto_antes', 'saldo_substituto_depois', 'item_confere', 'saldo_confere')))
    print('Execucoes:', [v['situacao'] for v in resultado['primeira']], [v['situacao'] for v in resultado['segunda']])
    print('Sem duplicar:', resultado['reexecucao_sem_duplicar'])
    print(args.saida)


if __name__ == '__main__':
    main()
