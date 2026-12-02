"""Share locking and cadence between both IVB triggers in homologation."""

import math
import re
from contextlib import contextmanager
from datetime import date, datetime

from controle_lote_vendas_ivb import confirmar_lote_teste, ler_json, salvar_json
from homologar_fluxo_ivb import janela_vendas_teste, preparar_fluxo_teste
from homologar_vendas_ivb import caminho_teste


class ExecucaoIvbOcupada(RuntimeError):
    pass


@contextmanager
def trava_execucao_teste(auxiliar):
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    trava = arquivo.with_name('execucao-ivb.lock')
    try:
        with trava.open('x', encoding='ascii'):
            pass
    except FileExistsError as erro:
        raise ExecucaoIvbOcupada('Ja existe uma execucao IVB em andamento ou interrompida.') from erro
    try:
        yield arquivo
    finally:
        trava.unlink()


def disparar_fluxo_teste(fdb, auxiliar, mapa_cadastros, mapa_vendas, *, modo, instante, fim, parametros=None,
                        confirmar_aptas=False, publicar_pendencias=False):
    if modo not in ('manual', 'automatico'):
        raise ValueError('Modo de execucao invalido.')
    if not isinstance(instante, datetime) or instante.utcoffset() is None:
        raise ValueError('Informe um instante de teste com fuso horario.')
    janela_vendas_teste(fim, parametros)
    opcoes = parametros or {}
    habilitado = opcoes.get('IntegraAuto', 'N')
    intervalo = opcoes.get('TempoVerifica', '30')
    if (habilitado not in ('S', 'N') or not isinstance(intervalo, str)
            or not re.fullmatch(r'[0-9]{1,10}', intervalo) or not 0 < int(intervalo) <= 2147483647):
        raise ValueError('Parametros de execucao IVB invalidos.')
    if modo == 'automatico' and habilitado == 'N':
        return {'modo': modo, 'situacao': 'automatico_desativado'}

    try:
        with trava_execucao_teste(auxiliar) as arquivo:
            raiz = arquivo.parent
            if ((raiz / 'confirmacao_pendente.json').exists()
                    or any(lote.is_dir() and ((lote / 'recuperacao.json').exists()
                                               or (lote / 'confirmando.lock').exists())
                           for lote in raiz.glob('lote-*'))):
                return {'modo': modo, 'situacao': 'recuperacao_pendente'}
            estado_path = arquivo.with_name('execucao-ivb.json')
            estado = ler_json(estado_path) if estado_path.is_file() else {}
            agora = instante.timestamp()
            if modo == 'automatico':
                ultimo = estado.get('ultimo_automatico')
                if ultimo is not None and agora < ultimo + int(intervalo) * 60:
                    espera = math.ceil(ultimo + int(intervalo) * 60 - agora)
                    return {'modo': modo, 'situacao': 'aguardando_intervalo', 'espera_segundos': espera}
                estado['ultimo_automatico'] = agora
            estado['ultima_tentativa'] = {'modo': modo, 'instante': instante.isoformat()}
            salvar_json(estado_path, estado)
            if publicar_pendencias:
                from divergencias_web_ivb import publicar_divergencias

                publicar_divergencias(fdb, arquivo, fim, opcoes, {'situacao': 'em_execucao'})
            fluxo = preparar_fluxo_teste(fdb, arquivo, mapa_cadastros, mapa_vendas, fim=fim, parametros=opcoes)
            if confirmar_aptas and fluxo['situacao'] == 'aguardando_confirmacao_das_vendas':
                relatorio = confirmar_lote_teste(fdb, arquivo, mapa_vendas, fluxo['previa_vendas']['lote_id'],
                                                 parametros=opcoes)
                fluxo = {'situacao': relatorio['situacao'], 'cadastros': fluxo['cadastros'], 'vendas': relatorio}
            if publicar_pendencias:
                try:
                    fluxo['relatorio_gerado_em'] = publicar_divergencias(fdb, arquivo, fim, opcoes, fluxo)
                except (OSError, ValueError, fdb.DatabaseError):
                    fluxo['divergencias_web_indisponiveis'] = True
            return {'modo': modo, **fluxo}
    except ExecucaoIvbOcupada:
        return {'modo': modo, 'situacao': 'execucao_em_andamento'}


def confirmar_execucao_teste(fdb, auxiliar, mapa_vendas, lote_id, *, parametros=None, relatorio_gerado_em=None):
    with trava_execucao_teste(auxiliar) as arquivo:
        fim = None
        if relatorio_gerado_em is not None:
            from divergencias_web_ivb import ARQUIVO, publicar_divergencias

            snapshot = arquivo.with_name(ARQUIVO)
            painel = ler_json(snapshot)
            if painel['gerado_em'] != relatorio_gerado_em:
                raise ValueError('O resultado da execucao mudou. Valide novamente.')
            fim = date.fromisoformat(painel['fim'])
            publicar_divergencias(fdb, arquivo, fim, parametros, {'situacao': 'em_execucao'})
        relatorio = confirmar_lote_teste(fdb, arquivo, mapa_vendas, lote_id, parametros=parametros)
        if fim is not None:
            try:
                publicar_divergencias(fdb, arquivo, fim, parametros, {'situacao': relatorio['situacao'], 'vendas': relatorio})
            except (OSError, ValueError, fdb.DatabaseError):
                relatorio = {**relatorio, 'divergencias_web_indisponiveis': True}
        return relatorio
