"""Exercise stock contention and stale previews with real sales on test copies only."""

import json
import sys
from contextlib import closing
from decimal import Decimal
from pathlib import Path
from zipfile import ZipFile

from consultar_substitutos_ivb import SQL_ITENS
from controle_lote_vendas_ivb import confirmar_lote_teste, registrar_previa_teste
from homologar_cadastros_ivb import caminhos_copias
from homologar_compras_ivb import conferir_isolamento
from homologar_vendas_ivb import executar_lote_teste, estoque, ler_origem
from mapear_vendas_ivb import mapear_vendas
from parametros_vendas_ivb import parametros_vendas


def exigir(ok, mensagem):
    if not ok:
        raise RuntimeError(mensagem)


def testar(fdb, pasta, mapa, config, previa):
    _, (principal, auxiliar) = caminhos_copias(pasta)
    exigir(auxiliar.name == 'auxiliar_teste.fdb', 'Copia de vendas invalida.')
    exigir(previa.get('empresa') == 1 and previa.get('gravacao_producao') is False, 'Previa invalida.')
    configuracao = parametros_vendas(config)
    exigir(configuracao['VerificarEstoque'] == 'S', 'O teste exige controle de estoque.')

    def conectar(caminho):
        return closing(fdb.connect(dsn=str(caminho), user='SYSDBA', charset='UTF8', no_db_triggers=True))

    with conectar(principal) as origem, conectar(auxiliar) as destino:
        for con in (origem, destino):
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        fonte, alvo = origem.cursor(), destino.cursor()
        conferir_isolamento(fonte, principal)
        conferir_isolamento(alvo, auxiliar)
        cod_disputa, cod_mudanca = '003702', '000475'
        selecionadas = []
        sql_flag = 'SELECT TRIM(REGIMPORT) FROM EST007 WHERE EMPRESA=1 AND VENDACONTADOR=?'
        sql_existe = "SELECT COUNT(*) FROM EST007 WHERE EMPRESA=1 AND TIPOGERADO='IMP' AND DOCORIGEMGERADO=?"
        for venda in previa['previa']:
            if venda.get('motivo') != 'saldo_insuficiente':
                continue
            id_venda = venda['venda_origem']
            itens = fonte.execute(SQL_ITENS, (1, id_venda)).fetchall()
            if len(itens) != 1 or itens[0][1] != Decimal(1):
                continue
            codigo = itens[0][0].strip()
            if (codigo in (cod_disputa, cod_mudanca) or estoque(alvo, codigo) is None
                    or fonte.execute(sql_flag, (id_venda,)).fetchone() != ('N',)
                    or alvo.execute(sql_existe, (id_venda,)).fetchone() != (0,)):
                continue
            selecionadas.append((id_venda, codigo))
            if len(selecionadas) == 3:
                break
        exigir(len(selecionadas) == 3, 'Sem tres vendas pendentes de uma unidade.')
        _, modelo = ler_origem(fonte, mapa, selecionadas[0][0], {}, configuracao)
        linha = next(item for item in modelo['itens'] if (item['CANCELADO'] or '').strip() != 'S')
        origem.rollback()
        destino.rollback()

        def medir(codigo):
            destino.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            try:
                return estoque(alvo, codigo)
            finally:
                destino.rollback()

        def reduzir(codigo, saldo_final, identificador):
            qtd = medir(codigo) - saldo_final
            exigir(qtd > 0, 'Saldo nao permite montar o cenario de teste.')
            movimento = {
                'venda': {**modelo['venda'], 'VENDACONTADOR': identificador},
                'itens': [{**linha, 'ITEMVENDACONTADOR': identificador, 'PRODUTO': codigo, 'QTDE': qtd}],
                'substituicoes': {},
            }
            exigir(executar_lote_teste(fdb, auxiliar, mapa, [movimento])[0][0] == 'integrada',
                   'O movimento simulado ja existia.')
            exigir(medir(codigo) == saldo_final, 'O movimento simulado nao atingiu o saldo de teste.')

        def escolha(venda, codigo):
            return {'venda_origem': venda[0], 'substituicoes': {venda[1]: {'codigo': codigo}},
                    'substituicao_aprovada': True}

        def fechar(codigo, lote, final, esperados):
            resultado = confirmar_lote_teste(fdb, auxiliar, mapa, lote['lote_id'], parametros=config)
            exigir([v['situacao'] for v in resultado['vendas']] == esperados, f'Resultado inesperado: {resultado}')
            exigir(all(v['motivo'] == 'saldo_insuficiente' for v in resultado['vendas'] if v['situacao'] == 'pendente_revisao'),
                   'Motivo de pendencia inesperado.')
            exigir(medir(codigo) == final, 'Saldo final incorreto.')
            exigir(confirmar_lote_teste(fdb, auxiliar, mapa, lote['lote_id'], parametros=config) == resultado
                   and medir(codigo) == final, 'Confirmacao repetida alterou o resultado.')
            return resultado

        reduzir(cod_disputa, Decimal(1), 990000001)
        lote = registrar_previa_teste(fdb, auxiliar, mapa, [escolha(v, cod_disputa) for v in selecionadas[:2]], parametros=config)
        exigir([v['situacao'] for v in lote['vendas']] == ['apta', 'pendente_revisao'], 'Previa da disputa incorreta.')
        disputa = fechar(cod_disputa, lote, Decimal(0), ['integrada', 'pendente_revisao'])
        reduzir(cod_mudanca, Decimal(1), 990000002)
        lote = registrar_previa_teste(fdb, auxiliar, mapa, [escolha(selecionadas[2], cod_mudanca)], parametros=config)
        exigir(lote['vendas'][0]['situacao'] == 'apta', 'Previa da mudanca nao ficou apta.')
        reduzir(cod_mudanca, Decimal(0), 990000003)
        mudanca = fechar(cod_mudanca, lote, Decimal(0), ['pendente_revisao'])
        for con in (origem, destino):
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        ids = [v[0] for v in selecionadas]
        exigir([fonte.execute(sql_flag, (i,)).fetchone()[0] for i in ids] == ['S', 'N', 'N'], 'Marcacao inesperada.')
        exigir([alvo.execute(sql_existe, (i,)).fetchone()[0] for i in ids] == [1, 0, 0], 'Contagem de vendas inesperada.')
    return {'empresa': 1, 'gravacao_producao': False, 'disputa': disputa, 'mudanca': mudanca}


if __name__ == '__main__':
    import fdb

    pasta, jar, cfg, previa, saida = map(Path, sys.argv[1:])
    exigir(not saida.exists(), 'Relatorio ja existe.')
    config = json.loads(cfg.read_text(encoding='utf-8-sig'))
    exigir(config.get('empresa') == 1 and config.get('gravacao_producao') is False, 'Perfil fora de homologacao.')
    with ZipFile(jar) as ivb:
        mapa = mapear_vendas(ivb)
    resultado = testar(fdb, pasta, mapa, config['parametros'], json.loads(previa.read_text(encoding='utf-8-sig')))
    with saida.open('x', encoding='utf-8') as arq:
        json.dump(resultado, arq, indent=2)
    for caso in ('disputa', 'mudanca'):
        print(caso, json.dumps(resultado[caso]['vendas']))
    print(saida)
