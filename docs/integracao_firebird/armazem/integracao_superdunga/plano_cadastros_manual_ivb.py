"""Collect a catalog write plan directly from the principal, using the IVB config."""

import hashlib
from base64 import b64encode
from contextlib import closing
from datetime import date, datetime, time
from decimal import Decimal

from coletar_carga_ivb import colunas_origem, linhas
from controle_producao_ivb import serializar
from gerar_previa_cadastros_ivb import codigo_empresa
from montar_carga_ivb import registro
from planejar_carga_ivb import cadastros_da_carga, selecionar_cadastros_opcionais


PARAMETROS = {
    **dict.fromkeys(('EST002', 'EST003', 'EST004', 'EST017', 'EST021'), 'ImportProduto'),
    'EST038': 'ImportTributacao', 'EST018': 'ImportCFOP', 'CR002': 'ImportClientes',
    'REP003': 'ImportFomaPagamento', 'REP004': 'ImportCidade', 'CP003': 'ImportFornecedor',
    'EST001': 'ImportVendedor', 'CR004': 'ImportTPRecebimento',
    # INFCE assigns ImportConhTransporte to its ImportTPPagamento field.
    'CP002': 'ImportConhTransporte',
}


def assinatura(objeto):
    return hashlib.sha256(serializar(objeto).encode()).hexdigest()


def selecionar(mapa, config):
    mapa = selecionar_cadastros_opcionais(mapa, config)
    specs = {s['tabela']: s for s in (*mapa['cadastros'], *mapa.get('cadastros_opcionais', []))}
    for tabela, chaves, marcar in cadastros_da_carga(mapa):
        parametro = PARAMETROS.get(tabela)
        if parametro:
            valor = config.get(parametro, 'N')
            if valor not in ('S', 'N'):
                raise ValueError(f'{parametro} invalido.')
            if valor == 'N':
                continue
        yield specs[tabela], ('EMPRESA', *chaves), marcar


def empacotar(valor):
    if isinstance(valor, bytes):
        return {'base64': b64encode(valor).decode('ascii')}
    if valor is None or type(valor) in (str, int, bool):
        return valor
    if isinstance(valor, (Decimal, float)):
        numero = Decimal(str(valor))
        if numero.is_finite():
            return {'decimal': format(numero, 'f')}
    if isinstance(valor, (datetime, date, time)):
        return {type(valor).__name__: valor.isoformat()}
    raise ValueError('Tipo de cadastro nao suportado pelo canal.')


def montar(origem, mapa, config, *, empresa=1, somente_pendentes=False, views_e1=False, views_empresa=False,
           instalacao_nova=False):
    """Use an origin read-only transaction. No auxiliary read or approval is required."""
    operacoes = []
    if instalacao_nova and (somente_pendentes or views_e1 or views_empresa or config.get('IntegraCadastros') != 'S'):
        raise ValueError('Previa inicial exige leitura integral e cadastros habilitados.')
    origem_id = codigo_empresa(config.get('EmpOrigem', 1 if empresa == 1 else None))
    destino_id = codigo_empresa(config.get('EmpDestino', 1 if empresa == 1 else None))
    for spec, chaves, marcar in selecionar(mapa, config):
        if somente_pendentes and not marcar:
            continue
        tabela = spec['tabela']
        extras = (*chaves, 'REGSTAMP') if marcar else chaves
        filtro = "EMPRESA = ? AND REGIMPORT = 'N'" if marcar and not instalacao_nova else 'EMPRESA = ?'
        if views_e1 and (empresa != 1 or origem_id != 1 or not somente_pendentes or tabela not in PARAMETROS):
            raise ValueError('Cadastro fora das views de leitura da empresa 1.')
        if views_empresa and (not somente_pendentes or not marcar):
            raise ValueError('A leitura restrita exige cadastros pendentes.')
        fonte = f'SD_IVB_L_E{codigo_empresa(empresa)}_{tabela}' if views_e1 or views_empresa else tabela
        for linha in linhas(origem, fonte, colunas_origem(spec, *extras), filtro, (origem_id,), chaves):
            campos = registro(spec, linha, {'EMPRESA': destino_id})['campos']
            chave = {c: campos.pop(c) for c in chaves}
            stamp = linha.get('REGSTAMP')
            if marcar and (not isinstance(stamp, datetime) or stamp.tzinfo is not None):
                raise ValueError(f'{tabela}/{chave}: REGSTAMP de origem invalido.')
            preparados = {}
            for campo, valor in campos.items():
                try:
                    preparados[campo] = empacotar(valor)
                except ValueError as exc:
                    raise ValueError(f'{tabela}.{campo}: {type(valor).__name__}: {exc}') from exc
            operacoes.append({'tabela': tabela, 'chave': chave, 'acao': 'upsert',
                              'campos': preparados,
                              'regstamp_origem': stamp.isoformat(sep=' ') if marcar else None})
    return {'empresa': codigo_empresa(empresa), 'automatico': False,
            'fase': 'previa_inicial' if instalacao_nova else 'cadastros',
            'operacoes': operacoes, 'hash_operacoes': assinatura(operacoes)}


def preparar(principal, mapa, config, *, empresa=1, somente_pendentes=False, views_e1=False, views_empresa=False,
             instalacao_nova=False):
    from fdb.ibase import isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait

    tpb = bytes((isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait))
    principal.begin(tpb=tpb)
    try:
        with closing(principal.cursor()) as origem:
            return montar(origem, mapa, config, empresa=empresa, somente_pendentes=somente_pendentes,
                          views_e1=views_e1, views_empresa=views_empresa, instalacao_nova=instalacao_nova)
    finally:
        principal.rollback()


def dados_para_agente(plano, *, empresa=1):
    operacoes = plano['operacoes']
    if (plano['empresa'] != codigo_empresa(empresa) or plano['automatico'] is not False or plano['fase'] != 'cadastros'
            or plano['hash_operacoes'] != assinatura(operacoes) or len(operacoes) > 1000):
        raise ValueError('Plano de cadastros adulterado ou fora do escopo.')
    return serializar(operacoes).encode()
