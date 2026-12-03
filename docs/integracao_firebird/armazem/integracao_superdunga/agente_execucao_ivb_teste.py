"""Run one authenticated HTTPS job only against disposable Firebird copies."""

import argparse
import json
import os
import re
import ssl
from contextlib import closing
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPSHandler, HTTPRedirectHandler, Request, build_opener
from zipfile import ZipFile

from controle_lote_vendas_ivb import confirmar_lote_teste, ler_json, pasta_lote, registrar_previa_teste, salvar_json
from disparar_ivb_teste import confirmar_execucao_teste, disparar_fluxo_teste, trava_execucao_teste
from divergencias_web_ivb import ARQUIVO, MOTIVOS_ESTOQUE, publicar_divergencias
from homologar_cadastros_ivb import caminhos_copias
from homologar_compras_ivb import conferir_isolamento
from homologar_fluxo_ivb import selecionar_vendas_teste
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from parametros_vendas_ivb import parametros_vendas


LIMITE = 256 * 1024
BASE = {'empresa': 1, 'gravacao_producao': False}


class SemRedirecionar(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def transporte(url, token, ca=None):
    partes = urlsplit(url)
    if (partes.scheme != 'https' or not partes.hostname or partes.username is not None
            or partes.query or partes.fragment or len(token) < 32):
        raise ValueError('Endereco HTTPS ou token invalido.')
    cliente = build_opener(SemRedirecionar(), HTTPSHandler(context=ssl.create_default_context(cafile=ca)))

    def postar(acao, dados=None):
        corpo = json.dumps(dados or {}, separators=(',', ':'), allow_nan=False).encode()
        if len(corpo) > LIMITE:
            raise ValueError('Resultado excede o limite do agente.')
        req = Request(url + '?' + urlencode({'acao': acao}), data=corpo,
                      headers={'X-IVB-Execucao-Token': token, 'Content-Type': 'application/json'})
        with cliente.open(req, timeout=12) as resposta:
            raw = resposta.read(LIMITE + 1)
            if len(raw) > LIMITE:
                raise ValueError('Resposta acima do limite.')
            return json.loads(raw)

    return postar


def id_valido(valor):
    return isinstance(valor, str) and re.fullmatch(r'[a-f0-9]{32}', valor) is not None


def resumo_vendas(relatorio):
    campos = ('venda_origem', 'venda_auxiliar', 'situacao', 'motivo', 'produto', 'saldo', 'quantidade')
    return [{k: v[k] for k in campos if k in v} for v in (relatorio or {}).get('vendas', [])]


def opcoes_divergencias(painel, trocas):
    opcoes = []
    for venda in painel['vendas']:
        numero = venda['venda']
        escolhas = trocas.get(numero, {})
        quantidades = {}
        for codigo, quantidade in venda['itens_lote']:
            if codigo and quantidade is not None and Decimal(quantidade) > 0:
                quantidades[codigo] = quantidades.get(codigo, Decimal(0)) + Decimal(quantidade)
        for item in venda['divergencias']:
            if item['motivo'] not in MOTIVOS_ESTOQUE or not item['produto']:
                continue
            afetado = item['produto']
            for original, quantidade in quantidades.items():
                if escolhas.get(original, original) == afetado:
                    opcoes.append({'venda': numero, 'produto': original, 'quantidade': str(quantidade),
                                   'escolhido': escolhas.get(original),
                                   'sugestao': item.get('substituto_ivb') if original == afetado else None})
    return opcoes


def trocas_selecao(selecao):
    return {v['venda_origem']: {p: t['codigo'] for p, t in v.get('substituicoes', {}).items()} for v in selecao}


def mostrar_trocas(vendas, trocas):
    for venda in vendas:
        if trocas.get(venda['venda_origem']):
            venda['substituicoes'] = trocas[venda['venda_origem']]
    return vendas


def anexar_revisao(resultado, painel, previa, selecao=()):
    trocas = trocas_selecao(selecao)
    resultado.update(lote_id=previa['lote_id'], relatorio_gerado_em=painel['gerado_em'],
                     divergencias=opcoes_divergencias(painel, trocas), catalogo=painel.get('catalogo_substitutos', []))
    mostrar_trocas(resultado['vendas'], trocas)
    return resultado


class RevisaoRecusada(ValueError):
    pass


def validar_escolhas(fdb, auxiliar, mapa, parametros, pedido):
    with trava_execucao_teste(auxiliar) as arquivo:
        painel = ler_json(arquivo.with_name(ARQUIVO))
        if painel['gerado_em'] != pedido.get('relatorio_gerado_em'):
            raise RevisaoRecusada('O resultado atual mudou.')
        pasta = pasta_lote(arquivo, pedido['lote_id'])
        anterior = ler_json(pasta / 'previa.json')
        if (anterior['parametros_vendas'] != parametros_vendas(parametros)
                or (pasta / 'resultado.json').is_file() or (pasta / 'recuperacao.json').is_file()):
            raise RevisaoRecusada('Lote ja processado ou configuracao alterada.')
        selecao = anterior['selecao']
        por_venda = {v['venda_origem']: v for v in selecao}
        itens = {(o['venda'], o['produto']) for o in opcoes_divergencias(painel, trocas_selecao(selecao))}
        catalogo = {linha[0] for linha in painel.get('catalogo_substitutos', [])}
        escolhas = pedido.get('trocas')
        if not isinstance(escolhas, list) or not 1 <= len(escolhas) <= 250:
            raise RevisaoRecusada('Escolha invalida.')
        usados = set()
        for escolha in escolhas:
            if not isinstance(escolha, dict):
                raise RevisaoRecusada('Escolha invalida.')
            venda, codigo, novo = (escolha.get(k) for k in ('venda', 'produto', 'substituto'))
            chave = (venda, codigo)
            if (type(venda) is not int or not isinstance(codigo, str) or not isinstance(novo, str)
                    or chave not in itens or chave in usados or venda not in por_venda
                    or novo not in catalogo or novo == codigo):
                raise RevisaoRecusada('Escolha fora da previa ou do catalogo.')
            usados.add(chave)
            item = por_venda[venda]
            item.setdefault('substituicoes', {})[codigo] = {'codigo': novo}
            item['substituicao_aprovada'] = True
        nova = registrar_previa_teste(fdb, arquivo, mapa, selecao, parametros=parametros)
        situacao = ('aguardando_confirmacao_das_vendas' if any(v['situacao'] == 'apta' for v in nova['vendas'])
                    else 'sem_vendas_aptas')
        publicar_divergencias(fdb, arquivo, date.fromisoformat(painel['fim']), parametros,
                              {'situacao': situacao, 'previa_vendas': nova})
        resultado = {**BASE, 'situacao': situacao, 'vendas': resumo_vendas(nova)}
        return anexar_revisao(resultado, ler_json(arquivo.with_name(ARQUIVO)), nova, selecao)


def integrar_vendas(fdb, auxiliar, mapa, parametros, pedido):
    fim = date.fromisoformat(pedido['fim'])
    if fim > datetime.now(timezone(timedelta(hours=-3))).date():
        raise ValueError('Data final futura.')
    with trava_execucao_teste(auxiliar) as arquivo:
        if ((arquivo.parent / 'confirmacao_pendente.json').exists()
                or any((p / 'recuperacao.json').exists() or (p / 'confirmando.lock').exists()
                       for p in arquivo.parent.glob('lote-*'))):
            raise RuntimeError('Recuperacao pendente nas copias.')
        selecao = selecionar_vendas_teste(fdb, arquivo, fim, parametros=parametros)
        resultado = {**BASE, 'situacao': 'sem_vendas_pendentes', 'vendas': []}
        publicar_divergencias(fdb, arquivo, fim, parametros, {'situacao': 'em_execucao'})
        if selecao:
            previa = registrar_previa_teste(fdb, arquivo, mapa, selecao, parametros=parametros)
            relatorio = confirmar_lote_teste(fdb, arquivo, mapa, previa['lote_id'], parametros=parametros)
            resultado.update(situacao=relatorio['situacao'], totais=relatorio['totais'])
            divergentes = [v for v in relatorio['vendas'] if v['situacao'] == 'pendente_revisao']
            produtos = [v for v in divergentes if v.get('motivo') in MOTIVOS_ESTOQUE and v.get('produto')]
            resultado['totais']['outras_pendencias'] = len(divergentes) - len(produtos)
            if produtos:
                ids = {v['venda_origem'] for v in produtos}
                revisao = registrar_previa_teste(fdb, arquivo, mapa,
                                                [v for v in selecao if v['venda_origem'] in ids],
                                                parametros=parametros)
                resultado['situacao'] = ('aguardando_confirmacao_das_vendas'
                                         if any(v['situacao'] == 'apta' for v in revisao['vendas'])
                                         else 'sem_vendas_aptas')
                publicar_divergencias(fdb, arquivo, fim, parametros,
                                      {'situacao': resultado['situacao'], 'previa_vendas': revisao})
                resultado['vendas'] = resumo_vendas(revisao)
                return anexar_revisao(resultado, ler_json(arquivo.with_name(ARQUIVO)), revisao)
        publicar_divergencias(fdb, arquivo, fim, parametros, resultado)
        return resultado


def executar(fdb, auxiliar, mapas, parametros, pedido):
    cadastros, vendas = mapas
    tipo = pedido['tipo']
    if tipo == 'integrar':
        return integrar_vendas(fdb, auxiliar, vendas, parametros, pedido)
    if tipo == 'preparar':
        fim = date.fromisoformat(pedido['fim'])
        instante = datetime.now(timezone(timedelta(hours=-3)))
        if fim > instante.date():
            raise ValueError('Data final futura.')
        fluxo = disparar_fluxo_teste(fdb, auxiliar, cadastros, vendas, modo='manual', instante=instante, fim=fim,
                                    parametros=parametros, publicar_pendencias=True)
        previa = fluxo.get('previa_vendas') or {}
        resultado = {**BASE, 'situacao': fluxo['situacao'], 'vendas': resumo_vendas(previa),
                     'totais_entradas': (fluxo.get('cadastros') or {}).get('totais', {})}
        if fluxo.get('divergencias_web_indisponiveis'):
            raise RuntimeError('Resultado de divergencias indisponivel.')
        if previa:
            painel = ler_json(auxiliar.with_name(ARQUIVO))
            if painel['gerado_em'] != fluxo['relatorio_gerado_em']:
                raise RuntimeError('O resultado do lote mudou durante a entrega.')
            anexar_revisao(resultado, painel, previa)
        return resultado
    if tipo == 'validar' and id_valido(pedido.get('lote_id')):
        try:
            return validar_escolhas(fdb, auxiliar, vendas, parametros, pedido)
        except RevisaoRecusada:
            return {**BASE, 'situacao': 'revisao_recusada'}
    if tipo == 'confirmar' and id_valido(pedido.get('lote_id')) and isinstance(pedido.get('relatorio_gerado_em'), str):
        selecao = ler_json(pasta_lote(auxiliar, pedido['lote_id']) / 'previa.json')['selecao']
        relatorio = confirmar_execucao_teste(fdb, auxiliar, vendas, pedido['lote_id'], parametros=parametros,
                                             relatorio_gerado_em=pedido['relatorio_gerado_em'])
        return {**BASE, 'situacao': relatorio['situacao'],
                'vendas': mostrar_trocas(resumo_vendas(relatorio), trocas_selecao(selecao)),
                'totais': relatorio['totais'],
                'divergencias_web_indisponiveis': bool(relatorio.get('divergencias_web_indisponiveis'))}
    raise ValueError('Comando fora da homologacao.')


def processar(postar, caixa_saida, executar_pedido):
    if not caixa_saida.is_file():
        pedido = postar('retirar')['pedido']
        if pedido is None:
            return False
        if (not isinstance(pedido, dict) or type(pedido.get('empresa')) is not int or pedido['empresa'] != 1
                or pedido.get('gravacao_producao') is not False or not id_valido(pedido.get('id'))):
            raise ValueError('Pedido fora da homologacao.')
        try:
            resultado = executar_pedido(pedido)
            if len(json.dumps(resultado, allow_nan=False).encode()) >= LIMITE - 512:
                raise ValueError('Resultado local acima do limite.')
        except Exception as erro:
            resultado = {**BASE, 'situacao': 'inconclusivo', 'diagnostico': type(erro).__name__}
        salvar_json(caixa_saida, {'id': pedido['id'], 'resultado': resultado})
    enviado = ler_json(caixa_saida)
    if postar('concluir', enviado).get('ok') is not True:
        raise RuntimeError('Resultado sem confirmacao do servidor.')
    caixa_saida.unlink()
    return True


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('perfil', type=Path)
    parser.add_argument('--ca', type=Path, help='CA de homologacao para verificar o certificado HTTPS.')
    args = parser.parse_args()
    perfil = json.loads(args.perfil.read_text(encoding='utf-8-sig'))
    if perfil.get('empresa') != 1 or perfil.get('gravacao_producao') is not False:
        parser.error('Perfil fora da homologacao.')
    pasta, (principal, auxiliar) = caminhos_copias(perfil['copias'])
    if auxiliar.name.lower() != 'auxiliar_teste.fdb':
        parser.error('Par de copias invalido.')
    postar = transporte(perfil['url'], os.environ.get('IVB_EXECUCAO_TOKEN', ''), args.ca)
    import fdb

    fdb.load_api(str(Path(perfil['dll']).resolve(strict=True)))
    for arquivo in (principal, auxiliar):
        with closing(fdb.connect(dsn=str(arquivo), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            with closing(con.cursor()) as cur:
                conferir_isolamento(cur, arquivo)
    with ZipFile(perfil['jar']) as jar:
        mapas = mapear(jar, incluir_opcionais=True), mapear_vendas(jar)
    trava = pasta / 'execucao-https-agente.lock'
    with trava.open('x', encoding='ascii'):
        pass
    try:
        executou = processar(postar, pasta / 'execucao-https-saida.json',
                             lambda p: executar(fdb, auxiliar, mapas, perfil.get('parametros', {}), p))
    finally:
        trava.unlink()
    print('Resultado confirmado pelo servidor.' if executou else 'Nenhum pedido aguardando.')


if __name__ == '__main__':
    main()
