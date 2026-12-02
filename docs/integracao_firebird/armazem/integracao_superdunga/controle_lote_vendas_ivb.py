"""Keep the approval and final result beside the disposable Firebird copies."""

import json
import os
import re
from collections import Counter
from datetime import datetime, timezone
from uuid import uuid4

from homologar_vendas_ivb import (
    MarcacaoVendaPendente, caminho_teste, confirmar_previa_teste, prever_aptas_teste,
)
from parametros_vendas_ivb import parametros_vendas


def agora():
    return datetime.now(timezone.utc).isoformat(timespec='seconds')


def pasta_lote(auxiliar, lote_id):
    if not isinstance(lote_id, str) or not re.fullmatch(r'[a-f0-9]{32}', lote_id):
        raise ValueError('Identificador de lote invalido.')
    raiz = caminho_teste(auxiliar, 'auxiliar_teste.fdb').parent
    pasta = raiz / f'lote-{lote_id}'
    if pasta.is_symlink():
        raise ValueError('Lote fora da pasta de homologacao.')
    return pasta


def salvar_json(arquivo, dados):
    temporario = arquivo.with_name(f'.{arquivo.name}-{uuid4().hex}')
    try:
        with temporario.open('x', encoding='utf-8') as saida:
            json.dump(dados, saida, ensure_ascii=True, indent=2, allow_nan=False)
            saida.flush()
            os.fsync(saida.fileno())
        temporario.replace(arquivo)
    finally:
        temporario.unlink(missing_ok=True)


def ler_json(arquivo):
    return json.loads(arquivo.read_text(encoding='utf-8'))


def registrar_previa_teste(fdb, auxiliar, mapa, selecao, *, parametros=None):
    # Round-trip first so that the approved selection has the same values headed to disk.
    selecao = json.loads(json.dumps(selecao, allow_nan=False))
    config = parametros_vendas(parametros)
    previa = prever_aptas_teste(fdb, auxiliar, mapa, selecao, parametros=config)
    lote_id = uuid4().hex
    pasta = pasta_lote(auxiliar, lote_id)
    pasta.mkdir(mode=0o700)
    registro = {'lote_id': lote_id, 'empresa': 1, 'gerado_em': agora(), 'vendas': previa, 'parametros_vendas': config}
    salvar_json(pasta / 'previa.json', {**registro, 'selecao': selecao})
    return registro


def consultar_lote_teste(auxiliar, lote_id):
    pasta = pasta_lote(auxiliar, lote_id)
    for nome in ('resultado.json', 'recuperacao.json'):
        arquivo = pasta / nome
        if arquivo.is_file():
            return ler_json(arquivo)
    if not (pasta / 'previa.json').is_file():
        raise ValueError('Lote de homologacao nao encontrado.')
    return {'lote_id': lote_id, 'situacao': 'aguardando_confirmacao'}


def confirmar_lote_teste(fdb, auxiliar, mapa, lote_id, *, parametros=None):
    pasta = pasta_lote(auxiliar, lote_id)
    salvo = pasta / 'resultado.json'
    if salvo.is_file():
        return ler_json(salvo)
    previa = ler_json(pasta / 'previa.json')
    if previa['empresa'] != 1 or previa['lote_id'] != lote_id:
        raise ValueError('Previa fora da empresa ou do lote.')
    config = parametros_vendas(previa.get('parametros_vendas'))
    if parametros is not None and parametros_vendas(parametros) != config:
        raise ValueError('Os parametros de vendas mudaram. Gere uma nova previa.')
    trava = pasta / 'confirmando.lock'
    try:
        with trava.open('x', encoding='ascii'):
            pass
    except FileExistsError as erro:
        raise RuntimeError('Este lote ja tem uma confirmacao em andamento ou interrompida.') from erro

    try:
        if salvo.is_file():
            return ler_json(salvo)
        try:
            resultado = confirmar_previa_teste(fdb, auxiliar, mapa, previa['selecao'], previa['vendas'], parametros=config)
        except MarcacaoVendaPendente:
            salvar_json(pasta / 'recuperacao.json', {
                'lote_id': lote_id, 'situacao': 'marcacao_origem_pendente', 'registrado_em': agora(),
            })
            raise
        por_numero = {v['venda_origem']: v for v in resultado}
        vendas = []
        for item in previa['vendas']:
            numero = item['venda_origem']
            if numero in por_numero:
                vendas.append({'situacao_na_previa': 'apta', **por_numero[numero]})
            else:
                vendas.append({'venda_origem': numero, 'situacao_na_previa': item['situacao'],
                               'situacao': item['situacao'], 'marcada_agora': False,
                               **{k: item[k] for k in ('motivo', 'produto', 'saldo', 'quantidade',
                                                       'venda_auxiliar') if k in item}})
        contagem = Counter(v['situacao'] for v in vendas)
        relatorio = {
            'lote_id': lote_id, 'empresa': 1, 'situacao': 'concluido_em_homologacao',
            'previa_em': previa['gerado_em'], 'concluido_em': agora(),
            'parametros_vendas': config,
            'totais': {'integradas': contagem['integrada'], 'ja_integradas': contagem['ja_integrada'],
                       'pendentes': contagem['pendente_revisao'],
                       'marcadas_na_origem': sum(v['marcada_agora'] for v in vendas)},
            'vendas': vendas,
        }
        salvar_json(salvo, relatorio)
        return relatorio
    finally:
        trava.unlink()
