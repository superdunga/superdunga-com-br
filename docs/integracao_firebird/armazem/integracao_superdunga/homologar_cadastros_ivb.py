"""Run CADASTROS only on two disposable local copies of the metadata restore."""

import shutil
import tempfile
import json
import os
from contextlib import ExitStack, closing, contextmanager
from pathlib import Path

from coletar_carga_ivb import coletar_em_transacao, compras_por_documento
from compilar_carga_ivb import compilar
from gerar_previa_cadastros_ivb import CADASTROS
from montar_carga_ivb import igual, montar_botao_cadastros, texto_chave_nfe
from planejar_carga_ivb import cadastros_da_carga
from planejar_reservas_ivb import descrever_consultas, numerar_para_teste
from validar_lote_ivb_armazem import chave_nfe_compra, compras_com_chave_nfe


TABELAS_ENTRADA = ('EST005', 'EST006', 'EST022', 'EST043', 'CP001', 'BNC001')
TABELAS_PROTEGIDAS = tuple(sorted((*CADASTROS, *TABELAS_ENTRADA)))


class ConfirmacaoInconclusiva(RuntimeError):
    def __init__(self, etapa):
        super().__init__(f'{etapa}: conferir as duas copias antes de qualquer reexecucao.')
        self.etapa = etapa


def reservar_transacao(fdb, opcionais=()):
    tpb = fdb.TPB()
    tpb.lock_resolution = fdb.isc_tpb_nowait
    for tabela in sorted((*TABELAS_PROTEGIDAS, *opcionais)):
        tpb.table_reservation[tabela] = (fdb.isc_tpb_protected, fdb.isc_tpb_lock_write)
    return tpb


def caminhos_copias(pasta):
    pasta = Path(pasta).resolve(strict=True)
    if pasta.parent != Path(tempfile.gettempdir()).resolve():
        raise ValueError('O executor so aceita copias temporarias de homologacao.')
    if pasta.name.startswith('sd-ivb-dupla-'):
        nomes = ('principal.fdb', 'auxiliar.fdb')
    elif pasta.name.startswith('sd-ivb-vendas-'):
        nomes = ('principal_teste.fdb', 'auxiliar_teste.fdb')
    else:
        raise ValueError('O executor so aceita copias temporarias de homologacao.')
    caminhos = [(pasta / nome).resolve(strict=True) for nome in nomes]
    if any(c.parent != pasta or c.name.lower() != nome for c, nome in zip(caminhos, nomes, strict=True)):
        raise ValueError('Arquivo de homologacao fora da pasta temporaria.')
    if caminhos[0].samefile(caminhos[1]):
        raise ValueError('As copias de origem e destino devem ser distintas.')
    return pasta, caminhos


def executar_nas_copias(fdb, pasta, mapa, *, parametros=None, somente_compras=None):
    pasta, caminhos = caminhos_copias(pasta)
    diario = pasta / 'confirmacao_pendente.json'
    if diario.exists():
        raise ConfirmacaoInconclusiva('reexecucao_bloqueada_por_confirmacao_pendente')
    with ExitStack() as contexto:
        conexoes = []
        for caminho in caminhos:
            conexoes.append(contexto.enter_context(closing(fdb.connect(
                dsn=str(caminho), user='SYSDBA', charset='UTF8', no_db_triggers=True,
            ))))
        principal, auxiliar = conexoes
        opcionais = [t for t, _, _ in cadastros_da_carga(mapa) if t not in CADASTROS]
        principal.begin(tpb=reservar_transacao(fdb, opcionais))
        try:
            auxiliar.begin(tpb=reservar_transacao(fdb, opcionais))
            try:
                with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                    snapshot = coletar_em_transacao(origem, destino, mapa, parametros=parametros,
                                                   somente_compras=somente_compras)
                    plano = montar_botao_cadastros(mapa, snapshot, parametros=parametros)
                    pendencias = [{'etapa': e['etapa'], 'origem': r.get('origem'), 'motivo': r.get('motivo')}
                                  for e in plano['etapas'] for r in e['registros'] if r.get('situacao') == 'revisar']
                    if pendencias:
                        return {'situacao': 'pendencias_sem_gravacao', 'pendencias': pendencias}
                    numeracao = descrever_consultas(plano)
                    maximos = {t: destino.execute(q['sql'], q['parametros']).fetchone()[0]
                               for t, q in numeracao['consultas'].items()}
                    compilado = compilar(mapa, plano, numerar_para_teste(plano, maximos))
                    marcacoes = []
                    compras_revalidar = []
                    totais = {}
                    for etapa in compilado['etapas']:
                        totais[etapa['etapa']] = {'gravados': 0, 'ja_existentes': 0}
                        for registro in etapa['registros']:
                            if 'auxiliar' in registro:
                                if 'conferir_fornecedor' in registro:
                                    fornecedor = registro['conferir_fornecedor']
                                    destino.execute('SELECT FCONTADOR FROM CP003 WHERE EMPRESA = ? AND CGC = ?', (1, fornecedor['cgc']))
                                    linhas = destino.fetchall()
                                    if len(linhas) != 1 or not igual(linhas[0][0], fornecedor['codigo']):
                                        raise RuntimeError('Fornecedor da compra nao foi confirmado no auxiliar.')
                                for comando in registro['auxiliar']:
                                    destino.execute(comando['sql'], comando['parametros'])
                                metrica = 'fornecedores_pontuais' if registro.get('tipo_registro') == 'fornecedor_pontual' else 'gravados'
                                totais[etapa['etapa']][metrica] = totais[etapa['etapa']].get(metrica, 0) + 1
                                if 'origem_apos_commit_auxiliar' in registro:
                                    marcacoes.append(registro['origem_apos_commit_auxiliar'])
                            elif 'origem_apos_revalidar_vinculo' in registro:
                                if 'conferir_compra_auxiliar' in registro:
                                    compras_revalidar.append(registro['conferir_compra_auxiliar'])
                                totais[etapa['etapa']]['ja_existentes'] += 1
                                marcacoes.append(registro['origem_apos_revalidar_vinculo'])
                    for compra in compras_revalidar:
                        encontradas = compras_por_documento(destino, 1, compra['fornecedor'], compra['documento'], compra['tipos'])
                        if (len(encontradas) != 1 or encontradas[0]['COMPRACONTADOR'] != compra['codigo']
                                or texto_chave_nfe(encontradas[0]) != compra['chave']
                                or (chave_nfe_compra(compra['chave'])
                                    and compras_com_chave_nfe(destino, 1, compra['chave']) != [compra['codigo']])):
                            raise RuntimeError('Compra existente nao foi reconfirmada no auxiliar.')
                    if marcacoes:
                        # Keep the conservative retry guard even if the process dies between commits.
                        with diario.open('x', encoding='utf-8') as arquivo:
                            json.dump({'totais_previstos': totais, 'marcacoes_origem': len(marcacoes)}, arquivo)
                            arquivo.flush()
                            os.fsync(arquivo.fileno())
                    try:
                        auxiliar.commit()
                    except Exception as erro:
                        raise ConfirmacaoInconclusiva('commit_auxiliar') from erro
                    try:
                        for comando in marcacoes:
                            origem.execute(comando['sql'], comando['parametros'])
                            if origem.rowcount != 1:
                                raise RuntimeError('Marcacao de origem nao afetou exatamente um registro.')
                        principal.commit()
                    except Exception as erro:
                        raise ConfirmacaoInconclusiva('auxiliar_confirmado_marcacao_origem_inconclusiva') from erro
                    if marcacoes:
                        diario.unlink()
                    return {'situacao': 'concluida_em_homologacao', 'totais': totais, 'marcacoes_origem': len(marcacoes)}
            finally:
                if auxiliar.main_transaction.active:
                    auxiliar.rollback()
        finally:
            if principal.main_transaction.active:
                principal.rollback()


@contextmanager
def criar_copias(modelo):
    modelo = Path(modelo).resolve(strict=True)
    if (not modelo.is_relative_to(Path(tempfile.gettempdir()).resolve())
            or not modelo.parent.name.startswith('sd-ivb-schema-') or modelo.name.lower() != 'auxiliar_homologacao.fdb'):
        raise ValueError('Informe apenas o modelo local restaurado com metadados.')
    with tempfile.TemporaryDirectory(prefix='sd-ivb-dupla-') as diretorio:
        pasta = Path(diretorio)
        for nome in ('principal.fdb', 'auxiliar.fdb'):
            shutil.copyfile(modelo, pasta / nome)
        yield pasta
