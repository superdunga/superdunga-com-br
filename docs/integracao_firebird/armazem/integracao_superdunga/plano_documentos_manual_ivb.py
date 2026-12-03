"""Materialize IVB documents without allocating database numbers."""

from datetime import date, datetime, time
from decimal import Decimal

from compilar_carga_ivb import resolver
from controle_producao_ivb import serializar
from gerar_previa_cadastros_ivb import codigo_empresa
from gravar_documentos_producao_ivb import CHAVES, validar_documento
from planejar_reservas_ivb import referencias
from plano_cadastros_manual_ivb import assinatura


def empacotar(valor):
    if isinstance(valor, str):
        return valor.rstrip(' ')
    if valor is None or type(valor) is int:
        return valor
    if isinstance(valor, Decimal):
        if not valor.is_finite():
            raise ValueError('Valor monetario ou quantidade invalida.')
        return {'decimal': format(valor, 'f')}
    if isinstance(valor, datetime):
        return {'timestamp': valor.isoformat()}
    if isinstance(valor, date):
        return {'data': valor.isoformat()}
    if isinstance(valor, time):
        return {'hora': valor.isoformat()}
    raise ValueError('Tipo de campo nao homologado para este plano de documentos.')


def preparar_entradas(plano, contratos, stamps, *, empresa=1, empresa_origem=1, empresa_destino=1):
    """Adapt the existing preview, preserving entry families and legacy BNC links."""
    empresa, empresa_origem, empresa_destino = map(codigo_empresa, (empresa, empresa_origem, empresa_destino))
    etapas = {e['etapa']: e['registros'] for e in plano['etapas']}
    if set(etapas) != {'cadastros', 'compras', 'conhecimentos_transporte'}:
        raise ValueError('Plano de entradas incompleto.')
    # Positive numbers here only label local links. The auxiliary replaces them under reservation.
    rascunho = {'gravacao_habilitada': False,
                'etapas': [e for e in plano['etapas'] if e['etapa'] != 'cadastros']}
    ids = referencias(rascunho)
    vinculos = {ref: n for refs in ids.values() for n, ref in enumerate(refs, 1)}
    integraveis, pendentes = [], []
    for fase in ('compras', 'conhecimentos_transporte'):
        for registro in etapas[fase]:
            tabela = 'EST005' if fase == 'compras' else 'EST043'
            marca = registro.get('marcar_origem_apos_destino')
            origem = (marca or {}).get('chave', {}).get(CHAVES[tabela], registro.get('origem'))
            if (registro.get('situacao') != 'montada_offline' or not marca
                    or registro.get('tipo_registro') == 'fornecedor_pontual'):
                pendentes.append({'tabela': tabela, 'origem': origem,
                                  'motivo': registro.get('motivo', registro.get('situacao', 'revisao_manual'))})
                continue
            if (marca.get('tabela') != tabela or marca.get('chave') != {'EMPRESA': empresa_origem, CHAVES[tabela]: origem}
                    or marca.get('campos') != {'REGIMPORT': 'S', 'REGDISAB': 'S'}):
                raise ValueError('Marcacao de origem fora do escopo.')
            stamp = stamps.get((tabela, origem))
            if not isinstance(stamp, datetime) or stamp.tzinfo is not None:
                raise ValueError(f'{tabela}/{origem}: REGSTAMP da previa ausente.')
            try:
                itens = [{'tabela': d['tabela'], 'campos': {
                    c: empacotar(empresa_destino if c == 'EMPRESA' else resolver(v, vinculos))
                    for c, v in d['campos'].items()}}
                         for d in registro['destino']]
                doc = {'origem': origem, 'regstamp_origem': stamp.isoformat(sep=' '), 'registros': itens}
                validar_documento('compras_cte', contratos, doc, empresa_destino)
            except (TypeError, ValueError) as erro:
                pendentes.append({'tabela': tabela, 'origem': origem, 'motivo': str(erro)})
                continue
            integraveis.append(doc)
    return {'empresa': empresa, 'automatico': False, 'fase': 'compras_cte', 'documentos': integraveis,
            'hash_documentos': assinatura(integraveis), 'pendentes': pendentes}


def preparar_vendas_aptas(vendas, contratos, stamps, *, empresa=1, empresa_destino=1):
    empresa, empresa_destino = map(codigo_empresa, (empresa, empresa_destino))
    documentos, pendentes, chaves = [], [], set()
    for venda in vendas:
        origem = venda['venda_origem']
        if origem in chaves:
            raise ValueError('Venda duplicada no lote.')
        chaves.add(origem)
        if venda['situacao'] != 'apta':
            pendentes.append({'origem': origem, 'motivo': venda.get('motivo', venda['situacao'])})
            continue
        stamp = stamps.get(origem)
        if not isinstance(stamp, datetime) or stamp.tzinfo is not None:
            raise ValueError(f'EST007/{origem}: REGSTAMP ausente ou invalido.')
        registros = [{'tabela': r['tabela'], 'campos': {c: empacotar(v) for c, v in r['campos'].items()}}
                     for r in (venda['cabecalho'], *venda['itens'])]
        doc = {'origem': origem, 'regstamp_origem': stamp.isoformat(sep=' '), 'registros': registros}
        validar_documento('vendas_aptas', contratos, doc, empresa_destino)
        documentos.append(doc)
    return {'empresa': empresa, 'automatico': False, 'fase': 'vendas_aptas', 'documentos': documentos,
            'hash_documentos': assinatura(documentos), 'pendentes': pendentes}


def dados_para_agente(plano, *, empresa=1):
    documentos = plano['documentos']
    if (plano['empresa'] != codigo_empresa(empresa) or plano['automatico'] is not False
            or plano['fase'] not in ('compras_cte', 'vendas_aptas')
            or plano['hash_documentos'] != assinatura(documentos)):
        raise ValueError('Plano adulterado ou fora do escopo.')
    return serializar(documentos).encode()
