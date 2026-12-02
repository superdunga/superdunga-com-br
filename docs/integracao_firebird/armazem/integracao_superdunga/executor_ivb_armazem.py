"""Production preparation for Armazem company 1. No Firebird write commands."""

import argparse
import hashlib
import json
import ntpath
import os
import re
import socket
import sys
from contextlib import ExitStack, closing
from datetime import date, datetime, time, timedelta, timezone
from pathlib import Path
from zipfile import ZipFile

from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from parametros_entradas_ivb import FAMILIAS_COMPRAS, PARAMETROS_ENTRADAS, entradas_habilitadas
from parametros_vendas_ivb import PADRAO_VENDAS, consulta_vendas, data_inicial_vendas, parametros_vendas
from planejar_carga_ivb import cadastros_da_carga, selecionar_cadastros_opcionais


FORMATO = 'superdunga-ivb-armazem-prontidao-v1'
BANCOS = {
    'principal': ('localhost', r'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB'),
    'auxiliar': ('192.168.2.140', r'C:\Administrativo\data\ESTOQUE.FDB'),
}
PARAMETROS = (set(PADRAO_VENDAS) - {'ImportarVBStatusCancelado'}) | set(PARAMETROS_ENTRADAS) | {
    'ImportFuncionarios', 'ImportCaixaBanco', 'ImportTipoMovimetacao', 'IntegraAuto', 'TempoVerifica',
}
SAO_PAULO = timezone(timedelta(hours=-3))


def validar_perfil(perfil, acao, fim, hoje):
    if (not isinstance(perfil, dict) or set(perfil) - {'formato', 'empresa', 'gravacao_producao',
                                                        'parametros', 'identidades'}
            or perfil.get('formato') != FORMATO or type(perfil.get('empresa')) is not int
            or perfil['empresa'] != 1 or perfil.get('gravacao_producao') is not False):
        raise ValueError('Perfil de prontidao da empresa 1 invalido.')
    config = perfil.get('parametros')
    if (not isinstance(config, dict) or set(config) != PARAMETROS
            or any(type(v) is not str for v in config.values()) or config.get('IntegraAuto') != 'N'
            or not re.fullmatch(r'[1-9][0-9]{0,4}', config['TempoVerifica'])):
        raise ValueError('Confirme os parametros exportados e mantenha IntegraAuto=N.')
    entradas_habilitadas(config)
    vendas = parametros_vendas(config)
    if any(config[c] not in ('S', 'N') for c in ('ImportFuncionarios', 'ImportCaixaBanco', 'ImportTipoMovimetacao')):
        raise ValueError('Parametro de cadastro opcional invalido.')
    inicio = data_inicial_vendas(vendas)
    if acao == 'identificar' and fim is not None:
        raise ValueError('A identificacao nao recebe uma data final.')
    if acao == 'conferir' and (type(fim) is not date or not inicio <= fim <= hoje):
        raise ValueError('Data final fora da janela aprovada.')
    ids = perfil.get('identidades')
    if ids is not None or acao == 'conferir':
        if (not isinstance(ids, dict) or set(ids) != set(BANCOS)
                or any(not isinstance(v, str) or not re.fullmatch(r'[a-f0-9]{64}', v) for v in ids.values())
                or ids['principal'] == ids['auxiliar']):
            raise ValueError('Informe duas identidades conferidas e distintas.')
    return config


def ler_identidade(cursor, lado, arquivo_esperado):
    cursor.execute("""SELECT MON$DATABASE_NAME, CAST(MON$CREATION_DATE AS VARCHAR(80)), MON$ODS_MAJOR, MON$ODS_MINOR
                      FROM MON$DATABASE""")
    dados = cursor.fetchone()
    if (not dados or not dados[0] or not dados[1]
            or ntpath.normcase(ntpath.normpath(dados[0].strip())) != ntpath.normcase(ntpath.normpath(arquivo_esperado))):
        raise ValueError(f'Arquivo Firebird nao confere no {lado}.')
    cursor.execute("""SELECT MON$READ_ONLY FROM MON$TRANSACTIONS
                      WHERE MON$TRANSACTION_ID = CURRENT_TRANSACTION""")
    if cursor.fetchone() != (1,):
        raise ValueError(f'Transacao nao esta em somente leitura no {lado}.')
    valor = f'{lado}|{ntpath.normcase(ntpath.normpath(dados[0].strip()))}|{dados[1].strip()}|{dados[2]}.{dados[3]}'
    return hashlib.sha256(valor.encode('utf-8')).hexdigest()


def abrir_leitura(pilha, conectar, lado, caminho, esperado=None, *, snapshot=False):
    con = pilha.enter_context(closing(conectar(lado)))
    # Do not wait on concurrent production activity and never downgrade to a read-write transaction.
    from fdb.ibase import (isc_tpb_version3, isc_tpb_read, isc_tpb_read_committed, isc_tpb_rec_version,
                           isc_tpb_nowait, isc_tpb_concurrency)

    isolamento = (isc_tpb_concurrency,) if snapshot else (isc_tpb_read_committed, isc_tpb_rec_version)
    con.begin(tpb=bytes((isc_tpb_version3, isc_tpb_read, *isolamento, isc_tpb_nowait)))
    cur = pilha.enter_context(closing(con.cursor()))
    identidade = ler_identidade(cur, lado, caminho)
    if esperado is not None and identidade != esperado:
        raise ValueError(f'Identidade previamente aprovada nao confere no {lado}.')
    return cur, identidade


def inventario(origem, mapa, config, fim):
    def contar(tabela, filtro='', binds=()):
        sql = f'SELECT COUNT(*) FROM SD_IVB_E1_{tabela} WHERE EMPRESA = ?' + filtro
        return origem.execute(sql, (1, *binds)).fetchone()[0]

    cadastros = {}
    for tabela, _, incremental in cadastros_da_carga(selecionar_cadastros_opcionais(mapa, config)):
        cadastros[tabela] = contar(tabela, " AND REGIMPORT = 'N'" if incremental else '')
    opcoes = entradas_habilitadas(config)
    entradas = {}
    for flag, tipos in FAMILIAS_COMPRAS:
        if opcoes[flag]:
            filtro = " AND CLASSIFICACAO = '1' AND REGIMPORT = 'N' AND TIPONOTA IN ("
            entradas['/'.join(tipos)] = contar('EST005', filtro + ','.join('?' for _ in tipos) + ')', tipos)
    if opcoes['ImportConhTransporte']:
        entradas['CT-e'] = contar('EST043', " AND CLASSIFICACAO = '1' AND REGIMPORT = 'N'")
    inicio = data_inicial_vendas(config)
    janela = (1, datetime.combine(inicio, time.min), datetime.combine(fim + timedelta(days=1), time.min))
    sql, binds = consulta_vendas(janela, parametros_vendas(config), somente_prontidao_empresa_1=True)
    vendas = origem.execute(f'SELECT COUNT(*) FROM ({sql}) lotes', binds).fetchone()[0]
    return {'cadastros': cadastros, 'compras_e_cte': entradas, 'vendas_candidatas': vendas,
            'janela_vendas': {'inicio': inicio.isoformat(), 'fim': fim.isoformat()}}


def executar(conectar, arquivos, perfil, acao, fim, *, jar=None, hoje=None):
    if acao not in ('identificar', 'conferir'):
        raise ValueError('Acao indisponivel em modo somente leitura.')
    if set(arquivos) != set(BANCOS) or len({ntpath.normcase(ntpath.normpath(p)) for p in arquivos.values()}) != 2:
        raise ValueError('Par de bancos invalido.')
    agora = datetime.now(SAO_PAULO)
    config = validar_perfil(perfil, acao, fim, hoje or agora.date())
    mapa = None
    resultado = {'formato': FORMATO, 'empresa': 1, 'gravacao_producao': False, 'automatico': False,
                 'somente_leitura': True, 'gerado_em': agora.isoformat(), 'identidades': {}}
    if acao == 'conferir':
        if jar is None:
            raise ValueError('Informe o JAR de referencia para conferir os contratos.')
        with ZipFile(jar) as original:
            mapa = mapear(original, incluir_opcionais=True)
            mapear_vendas(original)
        resultado['jar_sha256'] = hashlib.sha256(Path(jar).read_bytes()).hexdigest()
        resultado['parametros_sha256'] = hashlib.sha256(json.dumps(config, sort_keys=True).encode('ascii')).hexdigest()
    with ExitStack() as pilha:
        cursores = {}
        for lado, arquivo in arquivos.items():
            esperado = (perfil.get('identidades') or {}).get(lado)
            cursores[lado], resultado['identidades'][lado] = abrir_leitura(pilha, conectar, lado, arquivo, esperado)
        if mapa is not None:
            resultado['candidatos_na_origem'] = inventario(cursores['principal'], mapa, config, fim)
    return resultado


def principal():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('acao', choices=('identificar', 'conferir'))
    parser.add_argument('perfil', type=Path)
    parser.add_argument('--fim', type=date.fromisoformat)
    parser.add_argument('--jar', type=Path)
    args = parser.parse_args()
    if (os.environ.get('IVB_ARMAZEM_PRONTIDAO') != 'S' or os.name != 'nt'
            or socket.gethostname().split('.')[0].casefold() != 'srvarm'):
        parser.exit(1, 'Prontidao desabilitada ou servidor fora do escopo.\n')

    try:
        perfil = json.loads(args.perfil.read_text(encoding='utf-8-sig'))
        validar_perfil(perfil, args.acao, args.fim, datetime.now(SAO_PAULO).date())
        credenciais = {}
        for lado in BANCOS:
            prefixo = f'IVB_PRONTIDAO_{lado.upper()}'
            usuario, senha = os.environ.get(prefixo + '_USUARIO', '').strip(), os.environ.pop(prefixo + '_SENHA', '')
            if not usuario or usuario.upper() == 'SYSDBA' or not senha:
                raise ValueError('Informe os dois usuarios de prontidao, exclusivos e somente leitura.')
            credenciais[lado] = usuario, senha
        import fdb

        def conectar(lado):
            host, arquivo = BANCOS[lado]
            usuario, senha = credenciais[lado]
            return fdb.connect(host=host, port=3050, database=arquivo, user=usuario, password=senha,
                               charset='UTF8', no_db_triggers=True)

        relatorio = executar(conectar, {lado: arq for lado, (_, arq) in BANCOS.items()}, perfil,
                             args.acao, args.fim, jar=args.jar)
        print(json.dumps(relatorio, indent=2))
    except ValueError as erro:
        parser.exit(1, f'{erro}\n')
    except Exception as erro:
        parser.exit(1, f'Prontidao interrompida ({type(erro).__name__}). Nenhuma gravacao habilitada.\n')


if __name__ == '__main__':
    principal()
