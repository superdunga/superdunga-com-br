"""Validate company 1 IVB notes and sales against the current auxiliary Firebird."""

import argparse
from collections import Counter, defaultdict
from contextlib import closing, redirect_stdout
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal
import getpass
import io
import json
import os

from consultar_estoque_ivb_auxiliar import DSN_AUXILIAR_ARMAZEM, EMPRESA_FIREBIRD, SQL_ESTOQUE_IVB


INICIO_ACORDADO = date(2026, 11, 30)
ITENS_POR_TIPO = {'RV': 'EST006', 'SV': 'EST022', 'CS': 'EST022'}
SQL_NOTAS = """
    SELECT N.COMPRACONTADOR, N.DTCOMPRA, N.NUMDOC, N.TIPONOTA, N.FORNECEDOR, F.CGC, N.CHAVENFE
    FROM EST005 N LEFT JOIN CP003 F ON F.EMPRESA = N.EMPRESA AND F.FCONTADOR = N.FORNECEDOR
    WHERE N.EMPRESA = ? AND N.DTCOMPRA >= ? AND N.DTCOMPRA < ?
      AND N.REGIMPORT = 'N' AND N.CLASSIFICACAO = '1' AND N.TIPONOTA IN ('RV','SV','CS')
      AND COALESCE(N.CANCELADO, 'N') <> 'S'
    ORDER BY N.DTCOMPRA, N.COMPRACONTADOR
"""
SQL_VENDAS = """
    SELECT VENDACONTADOR, DTVENDA, CMCONTADOR
    FROM EST007
    WHERE EMPRESA = ? AND DTVENDA >= ? AND DTVENDA < ?
      AND REGIMPORT = 'N' AND TIPOVENDA = 'VE' AND CMCONTADOR IN (2,3,12)
      AND FINANCGERADO = 'S' AND COALESCE(CANCELADO, 'N') <> 'S' AND DTCANCELADO IS NULL
    ORDER BY VENDACONTADOR
"""


def chave_nfe_compra(valor):
    chave = valor.strip() if isinstance(valor, str) else ''
    return chave if len(chave) == 44 and chave.isascii() and chave.isdigit() and chave != '0' * 44 else ''


def compras_com_chave_nfe(cursor, empresa, valor):
    chave = chave_nfe_compra(valor)
    if not chave:
        return []
    cursor.execute('SELECT COMPRACONTADOR FROM EST005 WHERE EMPRESA = ? AND CHAVENFE = ? ORDER BY COMPRACONTADOR',
                   (empresa, chave))
    return [codigo for (codigo,) in cursor]


def notas_pendentes(origem, auxiliar, janela):
    origem.execute(SQL_NOTAS, janela)
    relatorio = []
    for codigo, data, documento, tipo, fornecedor, cgc, chave_nfe in origem.fetchall():
        tipo = tipo.strip()
        tabela = ITENS_POR_TIPO[tipo]
        origem.execute(f'SELECT COUNT(*) FROM {tabela} WHERE EMPRESA = ? AND ITEMCOMPRACONTADOR = ?',
                       (EMPRESA_FIREBIRD, codigo))
        quantidade = origem.fetchone()[0]
        candidatos = []
        if cgc and cgc.strip():
            auxiliar.execute('SELECT FCONTADOR FROM CP003 WHERE EMPRESA = ? AND CGC = ?',
                             (EMPRESA_FIREBIRD, cgc))
            candidatos = auxiliar.fetchall()
        motivos = []
        conflitos = compras_com_chave_nfe(auxiliar, EMPRESA_FIREBIRD, chave_nfe)
        if conflitos:
            motivos.append('chave_nfe_ja_presente_no_auxiliar')
        if not quantidade:
            motivos.append('nota_sem_itens')
        if len(candidatos) != 1:
            motivos.append('fornecedor_sem_correspondencia_unica_no_auxiliar')
        if documento is None or not str(documento).strip():
            motivos.append('numero_documento_ausente')
        relatorio.append({
            'compra': codigo, 'data': data.isoformat(), 'documento': str(documento).strip() if documento is not None else None,
            'tipo': tipo, 'fornecedor': fornecedor, 'itens': quantidade, 'tabela_itens': tabela,
            'situacao': 'revisar' if motivos else 'candidata',
            'compra_auxiliar': None, 'motivos': motivos,
        })
    return relatorio


def classificar_vendas(vendas, consultar_saldo):
    saldos = {}
    consumos = defaultdict(Decimal)
    for venda in vendas:
        if venda['venda_auxiliar'] is not None:
            venda['situacao'] = 'ja_existe'
            continue
        quantidades = defaultdict(Decimal)
        divergencias = []
        for produto, quantidade in venda.pop('itens_ativos'):
            codigo = (produto or '').strip()
            if not codigo or quantidade is None or quantidade <= 0:
                divergencias.append({'produto': codigo, 'motivo': 'item_sem_codigo_ou_quantidade_valida'})
                continue
            quantidades[codigo] += Decimal(str(quantidade))
        if not quantidades and not divergencias:
            divergencias.append({'motivo': 'venda_sem_itens_ativos'})
        for codigo, quantidade in quantidades.items():
            if codigo not in saldos:
                saldos[codigo] = consultar_saldo(codigo)
            linha = saldos[codigo]
            saldo = Decimal(str(linha[1])) if linha and linha[1] is not None else None
            saldo_lote = saldo - consumos[codigo] if saldo is not None else None
            if linha is None or saldo_lote is None or saldo_lote < quantidade:
                motivo = 'produto_ausente' if linha is None else (
                    'saldo_indisponivel' if saldo is None else 'saldo_insuficiente'
                )
                divergencias.append({
                    'produto': codigo, 'descricao_auxiliar': linha[0].rstrip() if linha and linha[0] else None,
                    'motivo': motivo, 'quantidade_venda': str(quantidade),
                    'saldo_atual': str(saldo) if saldo is not None else None,
                    'saldo_apos_vendas_anteriores_do_lote': str(saldo_lote) if saldo_lote is not None else None,
                })
        venda['divergencias'] = divergencias
        venda['situacao'] = 'pendente_revisao' if divergencias else 'sem_divergencia_no_saldo_atual'
        if not divergencias:
            for codigo, quantidade in quantidades.items():
                consumos[codigo] += quantidade
    return vendas


def vendas_pendentes(origem, auxiliar, janela):
    origem.execute(SQL_VENDAS, janela)
    vendas = []
    for codigo, data, cm in origem.fetchall():
        auxiliar.execute("""
            SELECT FIRST 1 VENDACONTADOR FROM EST007
            WHERE EMPRESA = ? AND TIPOGERADO = 'IMP' AND DOCORIGEMGERADO = ? AND CLASSIFICACAO = 'I'
            ORDER BY VENDACONTADOR
        """, (EMPRESA_FIREBIRD, codigo))
        existente = auxiliar.fetchone()
        venda = {'venda': codigo, 'data': data.isoformat(), 'cm': cm,
                 'venda_auxiliar': existente[0] if existente else None}
        if not existente:
            origem.execute("""
                SELECT PRODUTO, QTDE FROM EST008
                WHERE EMPRESA = ? AND ITEMVENDACONTADOR = ? AND COALESCE(CANCELADO, 'N') <> 'S'
                ORDER BY VENDACONTA
            """, (EMPRESA_FIREBIRD, codigo))
            venda['itens_ativos'] = origem.fetchall()
        vendas.append(venda)

    def ler_saldo(codigo):
        auxiliar.execute(SQL_ESTOQUE_IVB, (EMPRESA_FIREBIRD, codigo))
        return auxiliar.fetchone()

    return classificar_vendas(vendas, ler_saldo)


def validar(principal, auxiliar, inicio, fim):
    from fdb.ibase import isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait

    tpb = bytes((isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait))
    janela = (EMPRESA_FIREBIRD, datetime.combine(inicio, datetime.min.time()),
              datetime.combine(fim + timedelta(days=1), datetime.min.time()))
    principal.begin(tpb=tpb)
    try:
        auxiliar.begin(tpb=tpb)
        try:
            with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                notas = notas_pendentes(origem, destino, janela)
                vendas = vendas_pendentes(origem, destino, janela)
        finally:
            auxiliar.rollback()
    finally:
        principal.rollback()
    return {
        'empresa': EMPRESA_FIREBIRD, 'inicio': inicio.isoformat(), 'fim': fim.isoformat(),
        'gerado_em': datetime.now(timezone.utc).isoformat(timespec='seconds'),
        'somente_leitura': True, 'estoque': 'atual_sem_simular_entrada_de_notas',
        'totais_notas': Counter(n['situacao'] for n in notas),
        'totais_vendas': Counter(v['situacao'] for v in vendas),
        'notas': notas, 'vendas': vendas,
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--fim', type=date.fromisoformat, default=date.today())
    parser.add_argument('--usuario-auxiliar', default='SYSDBA')
    args = parser.parse_args()
    if not INICIO_ACORDADO <= args.fim <= date.today():
        parser.error('A data final deve estar entre 30/11/2026 e hoje.')

    import fdb

    with redirect_stdout(io.StringIO()):
        from firebird_teste import conectar

    senha = os.environ.get('IVB_FIREBIRD_AUXILIAR_SENHA') or getpass.getpass('Senha Firebird auxiliar: ')
    with closing(conectar()) as principal:
        with closing(fdb.connect(dsn=DSN_AUXILIAR_ARMAZEM, user=args.usuario_auxiliar,
                                 password=senha, charset='UTF8')) as auxiliar:
            resultado = validar(principal, auxiliar, INICIO_ACORDADO, args.fim)
    print(json.dumps(resultado, separators=(',', ':'), default=str))


if __name__ == '__main__':
    main()
