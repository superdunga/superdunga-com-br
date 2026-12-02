"""Run IVB on disposable Firebird copies using saved SuperDunga parameters."""

import argparse
import json
import subprocess
from datetime import date, datetime
from pathlib import Path
from time import sleep
from uuid import uuid4
from zipfile import ZipFile

from controle_lote_vendas_ivb import salvar_json
from disparar_ivb_teste import disparar_fluxo_teste
from homologar_cadastros_ivb import ConfirmacaoInconclusiva
from homologar_vendas_ivb import MarcacaoVendaPendente, caminho_teste
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from parametros_entradas_ivb import PARAMETROS_ENTRADAS


LEITOR = Path(__file__).resolve().parents[4] / 'scripts' / 'ler_config_ivb_homologacao.php'
CHAVES = {'TipoVenda', 'FiltroReceb', 'TiposReceb', 'SometeFinanceiroGerado', 'DataInicialVendas',
          'ImportFuncionarios', 'ImportCaixaBanco', 'ImportTipoMovimetacao', 'IntegraAuto', 'TempoVerifica',
          'DadosClienteNFCE', 'ManterNome', 'VerificarEstoque', 'SimplesNacional', *PARAMETROS_ENTRADAS}


def ler_configuracao(php):
    resposta = subprocess.run([str(php), '-d', 'display_errors=0', str(LEITOR)],
                              stdin=subprocess.DEVNULL, capture_output=True, encoding='utf-8', timeout=20, check=False)
    if resposta.returncode:
        raise ValueError(resposta.stderr.strip() or 'A leitura dos parametros salvos falhou.')
    try:
        dados = json.loads(resposta.stdout)
    except ValueError as erro:
        raise ValueError('O SuperDunga nao retornou uma configuracao valida.') from erro
    if (not isinstance(dados, dict) or dados.get('formato') != 'superdunga-ivb-config-homologacao-v1'
            or type(dados.get('empresa')) is not int or dados['empresa'] != 1
            or dados.get('gravacao_producao') is not False or not isinstance(dados.get('parametros'), dict)
            or set(dados['parametros']) != CHAVES or any(not isinstance(v, str) for v in dados['parametros'].values())):
        raise ValueError('Configuracao fora do contrato de homologacao.')
    return dados['parametros']


def executar(fdb, php, jar, auxiliar, *, modo, instante, fim):
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    parametros = ler_configuracao(php)
    with ZipFile(jar) as original:
        cadastros = mapear(original, incluir_opcionais=True)
        vendas = mapear_vendas(original)
    resultado = disparar_fluxo_teste(fdb, arquivo, cadastros, vendas, modo=modo, instante=instante, fim=fim,
                                    parametros=parametros, confirmar_aptas=True, publicar_pendencias=True)
    return {'empresa': 1, 'gravacao_producao': False, **resultado}


SEM_EXECUCAO = {'automatico_desativado', 'aguardando_intervalo', 'execucao_em_andamento'}


def hora_sao_paulo(php):
    resultado = subprocess.run([str(php), '-d', 'date.timezone=America/Sao_Paulo', '-r', 'echo date(DATE_ATOM);'],
                               stdin=subprocess.DEVNULL, capture_output=True, encoding='utf-8', timeout=20, check=False)
    if resultado.returncode:
        raise ValueError('Nao foi possivel obter a hora de Sao Paulo pelo PHP.')
    return datetime.fromisoformat(resultado.stdout)


def acompanhar(fdb, php, jar, auxiliar, *, emitir, aguardar=sleep, relogio=None):
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    relogio = relogio or (lambda: hora_sao_paulo(php))
    anterior = None
    while True:
        instante = relogio()
        try:
            resultado = executar(fdb, php, jar, arquivo, modo='automatico', instante=instante, fim=instante.date())
        except (ConfirmacaoInconclusiva, MarcacaoVendaPendente) as erro:
            resultado = {'empresa': 1, 'gravacao_producao': False, 'modo': 'automatico',
                         'situacao': 'recuperacao_pendente', 'motivo': str(erro)}
        except (ValueError, subprocess.TimeoutExpired) as erro:
            resultado = {'empresa': 1, 'gravacao_producao': False, 'modo': 'automatico',
                         'situacao': 'configuracao_ou_periodo_invalido', 'motivo': str(erro)}
        situacao = resultado['situacao']
        evento = {'instante': instante.isoformat(), **resultado}
        if situacao not in SEM_EXECUCAO and situacao != 'configuracao_ou_periodo_invalido':
            salvar_json(arquivo.with_name(f'relatorio-ivb-{uuid4().hex}.json'), evento)
        if situacao != anterior or (situacao not in SEM_EXECUCAO and situacao != 'configuracao_ou_periodo_invalido'):
            emitir(evento)
        if situacao == 'recuperacao_pendente':
            return
        anterior = situacao
        aguardar(min(60, resultado.get('espera_segundos', 60)))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', required=True)
    parser.add_argument('--dll', required=True, type=Path)
    parser.add_argument('--jar', required=True, type=Path)
    parser.add_argument('--auxiliar', required=True, type=Path)
    parser.add_argument('--modo', choices=('manual', 'automatico', 'continuo'), required=True)
    parser.add_argument('--instante', type=datetime.fromisoformat)
    parser.add_argument('--fim', type=date.fromisoformat)
    args = parser.parse_args()
    if args.modo == 'continuo':
        if args.instante is not None or args.fim is not None:
            parser.error('O modo continuo usa a data e hora atuais de Sao Paulo.')
    elif args.instante is None or args.fim is None:
        parser.error('Informe --instante e --fim para executar um lote isolado.')
    import fdb

    fdb.load_api(str(args.dll.resolve(strict=True)))
    try:
        if args.modo == 'continuo':
            acompanhar(fdb, args.php, args.jar, args.auxiliar,
                       emitir=lambda evento: print(json.dumps(evento), flush=True))
        else:
            print(json.dumps(executar(fdb, args.php, args.jar, args.auxiliar,
                                      modo=args.modo, instante=args.instante, fim=args.fim)))
    except KeyboardInterrupt:
        return
    except (ValueError, subprocess.TimeoutExpired) as erro:
        parser.exit(1, f'{erro}\n')


if __name__ == '__main__':
    main()
