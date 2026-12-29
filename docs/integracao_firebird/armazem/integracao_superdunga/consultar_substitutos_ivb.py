"""Enrich an IVB audit snapshot with read-only auxiliary stock suggestions."""

import argparse
from contextlib import closing, redirect_stdout
from datetime import date, datetime, time, timedelta, timezone
from decimal import Decimal
import getpass
import io
import json
import os

from consultar_estoque_ivb_auxiliar import DSN_AUXILIAR_ARMAZEM, EMPRESA_FIREBIRD
from validar_lote_ivb_armazem import SQL_VENDAS
from parametros_vendas_ivb import tabela_leitura


ESTOQUE = "(SELECT S.ZTOTALESTOQUE FROM SP_CALCESTOQUE_LOJA(E.EMPRESA, '01.01.3000', '01.01.1000', E.CODPRODUTO) S)"
SQL_ITENS = '''
    SELECT PRODUTO, QTDE FROM EST008
    WHERE EMPRESA = ? AND ITEMVENDACONTADOR = ? AND COALESCE(CANCELADO, 'N') <> 'S'
    ORDER BY VENDACONTA
'''


def ler_itens_lote(lote, tpb):
    with redirect_stdout(io.StringIO()):
        from firebird_teste import conectar

    inicio = datetime.combine(date.fromisoformat(lote['inicio']), time.min)
    fim = datetime.combine(date.fromisoformat(lote['fim']) + timedelta(days=1), time.min)
    resultado = {}
    with closing(conectar()) as con:
        con.begin(tpb=tpb)
        try:
            with closing(con.cursor()) as cursor:
                cursor.execute(SQL_VENDAS, (EMPRESA_FIREBIRD, inicio, fim))
                elegiveis = {codigo for codigo, _, _ in cursor}
                for venda in lote['vendas']:
                    codigo = venda['venda']
                    if codigo not in elegiveis:
                        continue
                    cursor.execute(SQL_ITENS, (EMPRESA_FIREBIRD, codigo))
                    resultado[codigo] = [[(produto or '').strip(), format(qtde, 'f') if qtde is not None else None]
                                         for produto, qtde in cursor]
        finally:
            con.rollback()
    return resultado


def sugerir(cursor, codigo, quantidade, *, leitura_producao=False, fracionado=False, destino=EMPRESA_FIREBIRD,
            listar_alternativas=False):
    tabela = tabela_leitura('EST004', leitura_producao)
    saldo = 'E.SALDO' if leitura_producao else ESTOQUE
    cursor.execute(f'SELECT GRUPO, COALESCE(PVENDA1, 0), UNIDADE, NCM FROM {tabela} WHERE EMPRESA = ? AND CODPRODUTO = ?',
                   (destino, codigo))
    original = cursor.fetchone()
    if original is None:
        return {'situacao': 'original_ausente'}
    grupo, preco, unidade, ncm = original
    ncm = str(ncm or '').strip()
    unidade = (unidade or '').strip().upper()
    if fracionado and not unidade:
        return {'situacao': 'unidade_indisponivel'}
    compatibilidade = " AND E.PESADO = 'S' AND UPPER(TRIM(E.UNIDADE)) = ?" if fracionado else ''
    args_medida = (unidade,) if fracionado else ()
    preco = Decimal(str(preco))
    inferior, superior = preco * Decimal('0.80'), preco * Decimal('1.10')
    faixa = ' AND E.PVENDA1 > ? AND E.PVENDA1 < ?'
    etapas = []
    if ncm:
        mesmo_ncm = ' AND TRIM(E.NCM) = ?' + faixa
        if grupo is not None:
            etapas.append(('mesmo_grupo_ncm_faixa_preco', ' AND E.GRUPO = ?' + mesmo_ncm,
                           (grupo, ncm, inferior, superior)))
        etapas.append(('mesmo_ncm_faixa_preco', mesmo_ncm, (ncm, inferior, superior)))
        etapas.append(('mesmo_ncm_com_saldo', ' AND TRIM(E.NCM) = ?', (ncm,)))
    etapas.append(('qualquer_grupo_com_saldo', '', ()))
    opcoes = {}
    limite = 4 if listar_alternativas else 1
    for criterio, filtro, argumentos in etapas:
        cursor.execute(f'''
            SELECT FIRST {limite} E.CODPRODUTO, E.DESCPRODUTO, {saldo} AS SALDO
            FROM {tabela} E
            WHERE E.EMPRESA = ? AND E.CODPRODUTO <> ?{filtro}{compatibilidade} AND {saldo} >= ?
            ORDER BY 3 DESC
        ''', (destino, codigo, *argumentos, *args_medida, quantidade))
        candidatos = cursor.fetchall() if listar_alternativas else [cursor.fetchone()]
        for candidato in candidatos:
            if candidato:
                ref = candidato[0].strip()
                opcoes.setdefault(ref, {'criterio': criterio, 'codigo': ref, 'descricao': (candidato[1] or '').strip(),
                                         'saldo': format(candidato[2], 'f')})
        if len(opcoes) >= limite:
            break
    if opcoes:
        principal, *alternativas = list(opcoes.values())[:limite]
        if alternativas:
            principal['alternativas'] = alternativas
        return {'situacao': 'encontrado', **principal}
    return {'situacao': 'sem_candidato'}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('relatorio', help='Relatorio do lote, somente leitura')
    parser.add_argument('--usuario', default='SYSDBA')
    parser.add_argument('--com-catalogo', action='store_true')
    parser.add_argument('--com-itens-lote', action='store_true')
    args = parser.parse_args()
    with open(args.relatorio, encoding='utf-8-sig') as arquivo:
        lote = json.load(arquivo)
    if lote.get('empresa') != EMPRESA_FIREBIRD or lote.get('somente_leitura') is not True:
        parser.error('Relatorio inesperado; use a previa da empresa 1.')

    import fdb

    if args.com_itens_lote:
        dados_vendas = ler_itens_lote(lote, fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        lote['itens_lote_consultados'] = True
        for venda in lote['vendas']:
            venda['itens_lote'] = dados_vendas.get(venda['venda'])
            venda.pop('vendas_auxiliares_sem_vinculo', None)

    senha = os.environ.get('IVB_FIREBIRD_AUXILIAR_SENHA') or getpass.getpass('Senha Firebird auxiliar: ')
    cache = {}
    with closing(fdb.connect(dsn=DSN_AUXILIAR_ARMAZEM, user=args.usuario, password=senha, charset='UTF8')) as con:
        con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        try:
            with closing(con.cursor()) as cursor:
                for venda in lote['vendas']:
                    if args.com_itens_lote:
                        cursor.execute('''
                            SELECT FIRST 1 VENDACONTADOR FROM EST007
                            WHERE EMPRESA = ? AND TIPOGERADO = 'IMP' AND DOCORIGEMGERADO = ? AND CLASSIFICACAO = 'I'
                            ORDER BY VENDACONTADOR
                        ''', (EMPRESA_FIREBIRD, venda['venda']))
                        existente = cursor.fetchone()
                        venda['venda_auxiliar'] = existente[0] if existente else None
                    for item in venda.get('divergencias', []):
                        if item.get('motivo') not in ('saldo_insuficiente', 'produto_ausente'):
                            continue
                        chave = item['produto'], Decimal(item['quantidade_venda'])
                        if chave not in cache:
                            cache[chave] = sugerir(cursor, *chave)
                        item['substituto_ivb'] = cache[chave]
                if args.com_catalogo or args.com_itens_lote:
                    cursor.execute(f'''
                        SELECT E.CODPRODUTO, E.DESCPRODUTO, {ESTOQUE}
                        FROM EST004 E WHERE E.EMPRESA = ? ORDER BY E.CODPRODUTO
                    ''', (EMPRESA_FIREBIRD,))
                    lote['catalogo_substitutos'] = [
                        [codigo.strip(), (descricao or '').strip(), format(saldo, 'f')]
                        for codigo, descricao, saldo in cursor
                        if codigo and saldo is not None and saldo > 0
                    ]
        finally:
            con.rollback()

    lote['substitutos_consultados_em'] = datetime.now(timezone.utc).isoformat(timespec='seconds')
    if args.com_itens_lote:
        lote['vendas_auxiliares_conferidas'] = True
    print(json.dumps(lote, separators=(',', ':')))


if __name__ == '__main__':
    main()
