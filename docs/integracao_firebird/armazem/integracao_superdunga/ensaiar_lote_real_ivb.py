"""Rehearse the document plan against disposable local Firebird restores."""

import argparse
from collections import defaultdict
from contextlib import closing
from datetime import date
from decimal import Decimal
import json
from pathlib import Path
from zipfile import ZipFile

from coletar_carga_ivb import coletar_em_transacao
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import (
    CHAVES, ROLES, contratos_documentos, executor_documentos, iniciar_reserva,
    permissoes_documentos, validar_documento,
)
from homologar_cadastros_ivb import caminhos_copias, executar_nas_copias
from homologar_compras_ivb import conferir_isolamento
from homologar_fluxo_ivb import janela_vendas_teste
from homologar_vendas_ivb import VendaParaRevisar, ler_origem, preparar_no_auxiliar
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from montar_carga_ivb import montar_botao_cadastros
from parametros_entradas_ivb import FAMILIAS_COMPRAS
from parametros_vendas_ivb import consulta_vendas, parametros_vendas
from planejar_carga_ivb import selecionar_cadastros_opcionais
from plano_documentos_manual_ivb import empacotar, preparar_entradas


def salvar(pasta, nome, dados):
    with (pasta / nome).open('x', encoding='utf-8') as saida:
        json.dump(dados, saida, ensure_ascii=True, allow_nan=False, indent=2)


def preparar_vendas(fonte, alvo, mapa, contratos, config, fim):
    sql, binds = consulta_vendas(janela_vendas_teste(fim, config), config)
    numeros = [r[0] for r in fonte.execute(sql, binds)]
    documentos, pendentes = [], []
    consumos_previstos = defaultdict(Decimal)
    for numero in numeros:
        try:
            marcada, dados = ler_origem(fonte, mapa, numero, {}, config)
            _, plano, _, quantidades, _ = preparar_no_auxiliar(
                alvo, mapa, dados, marcada, consumos_previstos, parametros=config)
            if plano is None:
                pendentes.append({'origem': numero, 'motivo': 'ja_existe_no_auxiliar'})
                continue
            stamp = fonte.execute('SELECT REGSTAMP FROM EST007 WHERE EMPRESA=1 AND VENDACONTADOR=?',
                                  (numero,)).fetchone()[0]
            registros = []
            for registro in [plano['cabecalho'], *plano['itens']]:
                campos = {c: empacotar(v) for c, v in registro['campos'].items()}
                if registro['tabela'] == 'EST008' and campos.get('CANCELADO') != 'N':
                    raise ValueError('Item cancelado requer revisao no piloto.')
                registros.append({'tabela': registro['tabela'], 'campos': campos})
            documento = {'origem': numero, 'regstamp_origem': stamp.isoformat(sep=' '), 'registros': registros}
            validar_documento('vendas_aptas', contratos, documento)
        except VendaParaRevisar as erro:
            pendentes.append({'origem': numero, 'motivo': erro.motivo})
        except (ValueError, AttributeError) as erro:
            pendentes.append({'origem': numero, 'motivo': str(erro)})
        else:
            documentos.append(documento)
            for codigo, quantidade in quantidades.items():
                consumos_previstos[codigo] += quantidade
    return documentos, pendentes


def verificar_concorrencia(fdb, conectar, fase, tabela):
    chave = CHAVES[tabela]
    # No application data is committed by the competing connection.
    sql = f'INSERT INTO {tabela} (EMPRESA, {chave}) VALUES (1, ?)'
    tpb = fdb.TPB()
    tpb.lock_resolution = fdb.isc_tpb_nowait

    def conflito(operacao):
        try:
            operacao()
        except fdb.DatabaseError as erro:
            if 'lock conflict' in str(erro).lower():
                return
            raise
        raise RuntimeError('O Firebird permitiu duas gravacoes concorrentes.')

    with closing(conectar('auxiliar')) as direto, closing(conectar('auxiliar', restrito=True)) as ivb:
        direto.begin(tpb=tpb)
        with closing(direto.cursor()) as cur:
            numero = cur.execute(f'SELECT COALESCE(MAX({chave}),0)+1 FROM {tabela} WHERE EMPRESA=1').fetchone()[0]
            cur.execute(sql, (numero,))
        try:
            conflito(lambda: iniciar_reserva(ivb, 'auxiliar', fase))
        finally:
            direto.rollback()
        iniciar_reserva(ivb, 'auxiliar', fase)
        try:
            direto.begin(tpb=tpb)
            try:
                with closing(direto.cursor()) as cur:
                    conflito(lambda: cur.execute(sql, (numero,)))
            finally:
                direto.rollback()
        finally:
            ivb.rollback()


def ensaiar(fdb, pasta, jar, perfil, fim):
    pasta, arquivos = caminhos_copias(pasta)
    bancos = dict(zip(('principal', 'auxiliar'), arquivos, strict=True))
    config = perfil.get('parametros', {})
    if (perfil.get('empresa') != 1 or perfil.get('gravacao_producao') is not False
            or config.get('IntegraAuto') != 'N' or config.get('VerificarEstoque', 'S') != 'S'):
        raise ValueError('Perfil de ensaio manual e com verificacao de estoque obrigatorio.')
    with ZipFile(jar) as ivb:
        mapa = selecionar_cadastros_opcionais(mapear(ivb, incluir_opcionais=True), config)
        vendas = mapear_vendas(ivb)
    contratos = contratos_documentos(mapa, vendas)
    usuarios = {'auxiliar': 'IVB_ENSAIO_AUX', 'principal': 'IVB_ENSAIO_PRINC'}

    def conectar(lado, restrito=False):
        return fdb.connect(dsn=str(bancos[lado]), charset='UTF8',
                           user=usuarios[lado] if restrito else 'SYSDBA',
                           role=ROLES[lado] if restrito else None)

    identidades = {}
    for lado, caminho in bancos.items():
        with closing(conectar(lado)) as con, closing(con.cursor()) as cur:
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            conferir_isolamento(cur, caminho)
            identidades[lado] = identidade(cur, lado, str(caminho))
    catalogo = {**config, **{flag: 'N' for flag, _ in FAMILIAS_COMPRAS}, 'ImportConhTransporte': 'N'}
    resultado = {'empresa': 1, 'gravacao_producao': False, 'automatico': False,
                 'cadastros': executar_nas_copias(fdb, pasta, mapa, parametros=catalogo)}
    if resultado['cadastros']['situacao'] != 'concluida_em_homologacao':
        return resultado
    for lado in bancos:
        with closing(conectar(lado)) as con, closing(con.cursor()) as cur:
            for sql in permissoes_documentos(lado, contratos):
                cur.execute(sql)
            cur.execute(f'GRANT {ROLES[lado]} TO USER {usuarios[lado]}')
            con.commit()

    def ler(fonte, alvo):
        for con in (fonte, alvo):
            con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)

    def gravar(fase, docs):
        if not docs:
            return []
        verificar_concorrencia(fdb, conectar, fase, docs[0]['registros'][0]['tabela'])
        dados = serializar(docs).encode()
        prova = None
        for lado in ('auxiliar', 'principal'):
            executar = executor_documentos(lambda: conectar(lado, True), lado, usuario=usuarios[lado],
                caminho=str(bancos[lado]), identidade_esperada=identidades[lado], contratos=contratos)
            prova = executar({'lado': lado, 'fase': fase, 'prova_auxiliar': prova}, dados)
        return [{'tabela': d['registros'][0]['tabela'], 'origem': d['origem']} for d in docs]

    with closing(conectar('principal')) as fonte, closing(conectar('auxiliar')) as alvo:
        ler(fonte, alvo)
        with closing(fonte.cursor()) as origem, closing(alvo.cursor()) as destino:
            snapshot = coletar_em_transacao(origem, destino, mapa, parametros=config)
            stamps = {}
            for tabela in ('EST005', 'EST043'):
                chave = CHAVES[tabela]
                stamps.update({(tabela, codigo): stamp for codigo, stamp in origem.execute(
                    f"SELECT {chave}, REGSTAMP FROM {tabela} WHERE EMPRESA=1 AND REGIMPORT='N'")})
            entradas = preparar_entradas(montar_botao_cadastros(mapa, snapshot, parametros=config), contratos, stamps)
    salvar(pasta, 'previa-detalhada-entradas.json', entradas)
    resultado['compras_cte'] = {'integrados': gravar('compras_cte', entradas['documentos']),
                                 'pendentes': entradas['pendentes']}
    with closing(conectar('principal')) as fonte, closing(conectar('auxiliar')) as alvo:
        ler(fonte, alvo)
        with closing(fonte.cursor()) as origem, closing(alvo.cursor()) as destino:
            docs, pendencias = preparar_vendas(origem, destino, vendas, contratos, parametros_vendas(config), fim)
    salvar(pasta, 'previa-detalhada-vendas.json', {'documentos': docs, 'pendentes': pendencias})
    resultado['vendas'] = {'integrados': gravar('vendas_aptas', docs), 'pendentes': pendencias}
    return resultado


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('pasta', type=Path)
    parser.add_argument('jar', type=Path)
    parser.add_argument('perfil', type=Path)
    parser.add_argument('fim', type=date.fromisoformat)
    parser.add_argument('dll', type=Path)
    args = parser.parse_args()
    import fdb

    fdb.load_api(str(args.dll.resolve(strict=True)))
    resultado = ensaiar(fdb, args.pasta, args.jar,
                        json.loads(args.perfil.read_text(encoding='utf-8-sig')), args.fim)
    salvar(args.pasta, 'relatorio-ensaio-ivb.json', resultado)
    print(args.pasta / 'relatorio-ensaio-ivb.json')


if __name__ == '__main__':
    main()
