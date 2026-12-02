"""Build the Armazem catalog and purchase plan offline. No database connection."""

import argparse
import hashlib
import json
import re
from pathlib import Path
from zipfile import ZipFile

from gerar_previa_cadastros_ivb import CADASTROS
from validar_lote_ivb_armazem import ITENS_POR_TIPO


# Order of the active importers in INFCE$7.run (Armazem configuration).
IMPORTADORES = (
    ('EST002', 'Grupo'), ('EST003', 'SubGrupo'), ('EST004', 'Produtos'),
    ('EST017', 'Marca'), ('EST021', 'ProdutosConsumo'), ('EST038', 'Tributacao'),
    ('EST018', 'CFOP'), ('CR002', 'Clientes'), ('REP003', 'FormaPagamento'),
    ('REP004', 'Cidade'), ('CP003', 'Fornecedor'), ('EST001', 'Vendedor'),
    ('CR004', 'TipoRecebimento'), ('CP002', 'TipoPagamento'),
)
COMPRAS = (
    ('RV', 'NotaEntradaRevendaCabecalho', 'NotaEntradaRevendaItens'),
    ('SV/CS', 'NotaConsumoCabecalho', 'NotaConsumoItens'),
)
CADASTROS_OPCIONAIS = (
    ('ImportFuncionarios', 'Funcionarios', 'REP001', 'FUNCCONTADOR'),
    ('ImportCaixaBanco', 'Agencia', 'BNC003', 'BCACONTADOR'),
    ('ImportCaixaBanco', 'Bancos', 'BNC004', 'BCCONTADOR'),
    ('ImportCaixaBanco', 'ContaCaixaBanco', 'BNC002', 'CBCONTADOR'),
    ('ImportTipoMovimetacao', 'TipoMovimentacao', 'BNC005', 'ESCONTADOR'),
    ('ImportTipoMovimetacao', 'GrupoTipoMovimentacao', 'BNC008', 'GRBNCCONTADOR'),
    ('ImportTipoMovimetacao', 'IdentificacaoTipoMov', 'BNC014', 'IDENTCONTADOR'),
)


def selecionar_cadastros_opcionais(mapa, parametros):
    cadastros_da_carga(mapa)
    previstos = {}
    for parametro, _, tabela, _ in CADASTROS_OPCIONAIS:
        valor = parametros.get(parametro, 'N')
        if valor not in ('S', 'N'):
            raise ValueError(f'{parametro} invalido.')
        if valor == 'S':
            previstos[tabela] = parametro
    selecionados = [spec for spec in mapa.get('cadastros_opcionais', []) if spec['tabela'] in previstos]
    faltantes = previstos.keys() - {spec['tabela'] for spec in selecionados}
    if faltantes:
        raise ValueError(f'Faltam contratos de cadastros opcionais: {", ".join(sorted(faltantes))}.')
    return {**mapa, 'cadastros_opcionais': selecionados}


def cadastros_da_carga(mapa):
    opcionais = mapa.get('cadastros_opcionais', [])
    chaves = {tabela: CADASTROS[tabela][0] for tabela, _ in IMPORTADORES}
    ordem = list(chaves)
    permitidos = {tabela: (parametro, chave) for parametro, _, tabela, chave in CADASTROS_OPCIONAIS}
    por_tabela = {}
    for spec in opcionais:
        tabela = spec['tabela']
        parametro, chave = permitidos.get(tabela, (None, None))
        if not chave or tabela in por_tabela or spec['parametro'] != parametro or spec['chave'] != ['EMPRESA', chave]:
            raise ValueError('Contrato de cadastro opcional invalido.')
        por_tabela[tabela] = spec
    for _, _, tabela, chave in CADASTROS_OPCIONAIS:
        if tabela in por_tabela:
            chaves[tabela] = (chave,)
    if 'REP001' in por_tabela:
        ordem.insert(ordem.index('EST001'), 'REP001')
    inicio = ordem.index('CR004')
    ordem[inicio:inicio] = [t for t in chaves if t in por_tabela and t != 'REP001']
    return [(t, chaves[t], t != 'BNC014') for t in ordem]


CONTRATO = re.compile(
    rb'(UPDATE OR INSERT|INSERT) INTO ([A-Z0-9_]+)\s*\(([A-Z0-9_, \r\n]+)\)\s*'
    rb'VALUES\s*\(([?, \r\n]+)\)(?:\s*MATCHING\s*\(([A-Z0-9_, \r\n]+)\))?', re.I,
)


def contrato(jar, importador, tabela, chaves=()):
    classe = f'Imports/Import{importador}.class'
    encontrados = [m for m in CONTRATO.finditer(jar.read(classe)) if m[2].decode().upper() == tabela]
    if len(encontrados) != 1:
        raise ValueError(f'{classe}: esperado exatamente um comando de destino para {tabela}.')
    comando, _, campos, parametros, chave = encontrados[0].groups()
    colunas = [c.strip().upper() for c in campos.decode().split(',')]
    correspondencia = tuple(c.strip().upper() for c in (chave or b'').decode().split(',') if c.strip())
    if len(set(colunas)) != len(colunas) or parametros.count(b'?') != len(colunas) or correspondencia != chaves:
        raise ValueError(f'{classe}: colunas, parametros ou chave nao correspondem ao contrato esperado.')
    if (comando.upper() == b'UPDATE OR INSERT') != bool(chaves):
        raise ValueError(f'{classe}: tipo de gravacao nao corresponde a etapa.')
    return {'tabela': tabela, 'classe_ivb': classe, 'colunas_destino': colunas, 'chave': list(chaves)}


def planejar(jar, previa, lote):
    if (previa.get('formato') != 'superdunga-ivb-cadastros-v1' or previa.get('empresa') != 1
            or lote.get('empresa') != 1 or lote.get('somente_leitura') is not True
            or set(previa.get('tabelas', {})) != set(CADASTROS) or not isinstance(lote.get('notas'), list)):
        raise ValueError('Previa de cadastros ou relatorio de compras invalido para a empresa 1.')

    cadastros = []
    for tabela, importador in IMPORTADORES:
        chave = CADASTROS[tabela][0]
        etapa = contrato(jar, importador, tabela, ('EMPRESA', *chave))
        etapa['incluir'] = []
        etapa['atualizar'] = []
        vistas = set()
        for registro in previa['tabelas'][tabela]:
            valores = registro.get('chave', {})
            acao = registro.get('acao')
            identificador = tuple(valores.get(campo) for campo in chave)
            if (set(valores) != set(chave) or any(valor is None or valor == '' for valor in identificador)
                    or identificador in vistas or acao not in ('incluir', 'atualizar')):
                raise ValueError(f'{tabela}: chave ausente ou duplicada, ou acao invalida na previa.')
            vistas.add(identificador)
            etapa[acao].append(valores)
        cadastros.append(etapa)

    compras = []
    ids_compras = set()
    for nota in lote['notas']:
        codigo, tipo = nota.get('compra'), nota.get('tipo')
        if (codigo is None or codigo in ids_compras or tipo not in ITENS_POR_TIPO
                or nota.get('tabela_itens') != ITENS_POR_TIPO[tipo]
                or nota.get('situacao') not in ('ja_existe', 'revisar', 'candidata')):
            raise ValueError('Compra invalida, duplicada ou com tabela de itens incorreta.')
        ids_compras.add(codigo)
    for familia, cabecalho, itens in COMPRAS:
        tipos = familia.split('/')
        etapas = []
        for nota in lote['notas']:
            if nota['tipo'] not in tipos:
                continue
            etapas.append({
                'compra_origem': nota['compra'], 'tipo': nota['tipo'], 'documento': nota.get('documento'),
                'quantidade_itens': nota.get('itens'), 'compra_auxiliar_existente': nota.get('compra_auxiliar'),
                'situacao_previa': nota['situacao'], 'motivos_previa': nota.get('motivos', []),
            })
        compras.append({'tipos': tipos, 'cabecalho': contrato(jar, cabecalho, 'EST005'),
                        'itens': contrato(jar, itens, ITENS_POR_TIPO[tipos[0]]), 'notas': etapas})

    return {
        'formato': 'superdunga-ivb-plano-carga-v1', 'empresa': 1, 'somente_leitura': True,
        'ordem': ['cadastros', 'compras'], 'cadastros': cadastros, 'compras': compras,
        'compras_periodo': [lote.get('inicio'), lote.get('fim')], 'gravacao_habilitada': False,
        'condicoes_para_gravar': [
            'Mapear e conferir os valores fornecidos aos campos de destino, nao apenas seus nomes.',
            'Conferir fornecedor e duplicidade depois da atualizacao dos cadastros.',
            'Vincular os itens ao novo identificador do cabecalho no auxiliar.',
            'Com FinancNotaCompra=S, tratar CP001 e BNC001 junto da compra antes de habilitar a gravacao.',
            'Marcar a origem como importada somente apos confirmar a gravacao completa no auxiliar.',
        ],
    }


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('jar', type=Path)
    parser.add_argument('previa_cadastros', type=Path)
    parser.add_argument('relatorio_lote', type=Path)
    args = parser.parse_args()
    with ZipFile(args.jar) as jar:
        resultado = planejar(jar, json.loads(args.previa_cadastros.read_text(encoding='utf-8-sig')),
                             json.loads(args.relatorio_lote.read_text(encoding='utf-8-sig')))
    with args.jar.open('rb') as arquivo:
        resultado['jar_sha256'] = hashlib.file_digest(arquivo, 'sha256').hexdigest()
    print(json.dumps(resultado, ensure_ascii=True, separators=(',', ':')))


if __name__ == '__main__':
    main()
