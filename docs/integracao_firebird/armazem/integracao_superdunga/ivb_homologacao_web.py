"""Bridge the local web confirmation to the disposable Firebird executor."""

import json
import re
import sys
from contextlib import closing
from pathlib import Path
from zipfile import ZipFile

from controle_lote_vendas_ivb import ler_json, registrar_previa_teste
from disparar_ivb_teste import confirmar_execucao_teste
from divergencias_web_ivb import ARQUIVO
from homologar_cadastros_ivb import caminhos_copias
from homologar_compras_ivb import conferir_isolamento
from mapear_vendas_ivb import mapear_vendas


def executar(fdb, perfil, pedido):
    if perfil.get('empresa') != 1 or perfil.get('gravacao_producao') is not False:
        raise ValueError('Perfil fora de homologacao.')
    _, caminhos = caminhos_copias(perfil['copias'])
    principal, auxiliar = caminhos
    if auxiliar.name != 'auxiliar_teste.fdb':
        raise ValueError('Copia de vendas invalida.')
    fdb.load_api(str(Path(perfil['dll']).resolve(strict=True)))
    for caminho in caminhos:
        with closing(fdb.connect(dsn=str(caminho), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            with closing(con.cursor()) as cursor:
                conferir_isolamento(cursor, caminho)
    with ZipFile(perfil['jar']) as ivb:
        mapa = mapear_vendas(ivb)
    parametros = perfil.get('parametros', {})
    acao = pedido.get('acao')
    if acao == 'confirmar':
        if not isinstance(pedido.get('relatorio_gerado_em'), str):
            raise ValueError('Gere uma previa a partir do resultado atual.')
        return confirmar_execucao_teste(fdb, auxiliar, mapa, pedido['lote_id'], parametros=parametros,
                                         relatorio_gerado_em=pedido['relatorio_gerado_em'])
    if acao != 'prever':
        raise ValueError('Acao invalida.')
    selecionadas = pedido.get('selecao')
    painel = ler_json(auxiliar.with_name(ARQUIVO))
    esperadas = {v['venda'] for v in painel['vendas']}
    permitidas = set(perfil.get('vendas', esperadas))
    if not isinstance(selecionadas, list) or not 1 <= len(selecionadas) <= 250:
        raise ValueError('Selecao invalida.')
    lista = []
    for venda in selecionadas:
        codigo = venda['venda_origem']
        trocas = venda.get('substituicoes') or {}
        if type(codigo) is not int or codigo not in permitidas or not isinstance(trocas, dict) or len(trocas) > 50:
            raise ValueError('Venda fora do perfil local.')
        if any(not isinstance(v, str) or not re.fullmatch(r'[A-Za-z0-9_.-]{1,30}', k)
               or not re.fullmatch(r'[A-Za-z0-9_.-]{1,30}', v) or k == v for k, v in trocas.items()):
            raise ValueError('Codigo de substituto invalido.')
        lista.append({'venda_origem': codigo, 'substituicoes': {k: {'codigo': v} for k, v in trocas.items()},
                      'substituicao_aprovada': bool(trocas)})
    if len(lista) != len(esperadas) or {v['venda_origem'] for v in lista} != esperadas:
        raise ValueError('As vendas solicitadas nao correspondem ao resultado da execucao.')
    resultado = registrar_previa_teste(fdb, auxiliar, mapa, lista, parametros=parametros)
    resultado['relatorio_gerado_em'] = painel['gerado_em']
    for venda in resultado['vendas']:
        venda.pop('assinatura', None)
    return resultado


if __name__ == '__main__':
    import fdb

    try:
        perfil = json.loads(Path(sys.argv[1]).read_text(encoding='utf-8-sig'))
        pedido = json.loads(sys.stdin.buffer.read(65537))
        print(json.dumps(executar(fdb, perfil, pedido), allow_nan=False))
    except Exception as erro:
        # Preserve the Firebird journal; the web layer must not retry a failed commit automatically.
        print(json.dumps({'erro': type(erro).__name__}))
        sys.exit(1)
