"""Compare IVB purchase, finance and CT-e metadata. CLI only reads local files."""

import argparse
import json
from contextlib import closing
from pathlib import Path
from zipfile import ZipFile

from mapear_campos_ivb import mapear


TABELAS = ('EST005', 'EST006', 'EST022', 'CP001', 'BNC001', 'EST043')
ATRIBUTOS = ('tipo', 'subtipo', 'bytes', 'caracteres', 'precisao', 'escala',
             'not_null_coluna', 'not_null_dominio', 'charset', 'tem_default', 'calculado')
COMPLEMENTARES = {
    'EST005': ('EMPRESA', 'COMPRACONTADOR', 'FORNECEDOR', 'NUMDOC', 'TIPONOTA', 'CLASSIFICACAO', 'REGIMPORT', 'REGDISAB'),
    'EST006': ('EMPRESA', 'ITEMCOMPRACONTADOR', 'COMPRACONTA'),
    'EST022': ('EMPRESA', 'ITEMCOMPRACONTADOR', 'COMPRACONTA'),
    'CP001': ('EMPRESA', 'CPCONTADOR', 'TIPODOCORIGEM', 'NUMDOCORIGEM'),
    'BNC001': ('EMPRESA', 'MOVCONTADOR', 'TIPODOCORIGEM', 'NUMDOCORIGEM'),
    'EST043': ('EMPRESA', 'FRETECONTADOR', 'NUMDOC', 'TRANSPORTADORA', 'CLASSIFICACAO', 'REGIMPORT', 'REGDISAB'),
}


def coletar_metadados(conexao):
    """Collect definitions only; caller provides the connection when authorized."""
    from fdb.ibase import isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait

    resultado = {}
    conexao.begin(tpb=bytes((isc_tpb_version3, isc_tpb_read, isc_tpb_concurrency, isc_tpb_nowait)))
    try:
        with closing(conexao.cursor()) as cursor:
            for tabela in TABELAS:
                cursor.execute('''
                    SELECT TRIM(r.RDB$FIELD_NAME), f.RDB$FIELD_TYPE, f.RDB$FIELD_SUB_TYPE, f.RDB$FIELD_LENGTH,
                           f.RDB$CHARACTER_LENGTH, f.RDB$FIELD_PRECISION, f.RDB$FIELD_SCALE, r.RDB$NULL_FLAG,
                           f.RDB$NULL_FLAG, TRIM(cs.RDB$CHARACTER_SET_NAME),
                           CASE WHEN r.RDB$DEFAULT_VALUE IS NOT NULL OR f.RDB$DEFAULT_VALUE IS NOT NULL THEN 1 ELSE 0 END,
                           CASE WHEN f.RDB$COMPUTED_BLR IS NOT NULL THEN 1 ELSE 0 END
                    FROM RDB$RELATION_FIELDS r
                    JOIN RDB$FIELDS f ON f.RDB$FIELD_NAME = r.RDB$FIELD_SOURCE
                    LEFT JOIN RDB$CHARACTER_SETS cs ON cs.RDB$CHARACTER_SET_ID = f.RDB$CHARACTER_SET_ID
                    WHERE r.RDB$RELATION_NAME = ?
                    ORDER BY r.RDB$FIELD_POSITION
                ''', (tabela,))
                colunas = {nome: dict(zip(ATRIBUTOS, valores, strict=True)) for nome, *valores in cursor}
                if not colunas:
                    resultado[tabela] = None
                    continue
                cursor.execute('''
                    SELECT TRIM(c.RDB$CONSTRAINT_NAME), TRIM(c.RDB$CONSTRAINT_TYPE), TRIM(s.RDB$FIELD_NAME),
                           TRIM(p.RDB$RELATION_NAME), TRIM(ps.RDB$FIELD_NAME)
                    FROM RDB$RELATION_CONSTRAINTS c
                    JOIN RDB$INDEX_SEGMENTS s ON s.RDB$INDEX_NAME = c.RDB$INDEX_NAME
                    LEFT JOIN RDB$REF_CONSTRAINTS ref ON ref.RDB$CONSTRAINT_NAME = c.RDB$CONSTRAINT_NAME
                    LEFT JOIN RDB$RELATION_CONSTRAINTS p ON p.RDB$CONSTRAINT_NAME = ref.RDB$CONST_NAME_UQ
                    LEFT JOIN RDB$INDEX_SEGMENTS ps ON ps.RDB$INDEX_NAME = p.RDB$INDEX_NAME
                        AND ps.RDB$FIELD_POSITION = s.RDB$FIELD_POSITION
                    WHERE c.RDB$RELATION_NAME = ? AND c.RDB$CONSTRAINT_TYPE IN ('PRIMARY KEY', 'UNIQUE', 'FOREIGN KEY')
                    ORDER BY c.RDB$CONSTRAINT_NAME, s.RDB$FIELD_POSITION
                ''', (tabela,))
                chaves = {}
                for nome, tipo, campo, tabela_ref, campo_ref in cursor:
                    chaves.setdefault(nome, {'tipo': tipo, 'colunas': []})['colunas'].append([campo, tabela_ref, campo_ref])
                cursor.execute('''
                    SELECT TRIM(RDB$TRIGGER_NAME), RDB$TRIGGER_TYPE, RDB$TRIGGER_SEQUENCE
                    FROM RDB$TRIGGERS
                    WHERE RDB$RELATION_NAME = ? AND COALESCE(RDB$SYSTEM_FLAG, 0) = 0
                      AND COALESCE(RDB$TRIGGER_INACTIVE, 0) = 0
                    ORDER BY RDB$TRIGGER_SEQUENCE, RDB$TRIGGER_NAME
                ''', (tabela,))
                resultado[tabela] = {'colunas': colunas, 'chaves': list(chaves.values()),
                                     'gatilhos_ativos': [list(linha) for linha in cursor]}
    finally:
        conexao.rollback()
    return {'formato': 'superdunga-ivb-metadados-compras-v1', 'tabelas': resultado}


def metadados(tabela):
    if not isinstance(tabela, dict):
        return {}
    colunas = tabela.get('colunas', {})
    if isinstance(colunas, list):
        return {coluna['nome']: coluna for coluna in colunas}
    return {nome: dict(zip(ATRIBUTOS, info)) if isinstance(info, list) else info for nome, info in colunas.items()}


def comparar(mapa, principal, auxiliar):
    principal = principal.get('tabelas', principal)
    auxiliar = auxiliar.get('tabelas', auxiliar)
    contratos = [*(e[chave] for e in mapa['compras'] for chave in ('cabecalho', 'itens')),
                 *mapa['financeiro_compra'].values(), mapa['conhecimento_transporte']]
    resultado = {}
    for tabela in TABELAS:
        specs = [c for c in contratos if c['tabela'] == tabela]
        leituras = {b['campo_lido'].upper() for spec in specs for b in spec['ligacoes'].values()
                    if b['tipo'] == 'leitura_jdbc'}
        escritas = {campo for spec in specs for campo in spec['colunas_destino']}
        origem, destino = metadados(principal.get(tabela)), metadados(auxiliar.get(tabela))
        requeridos_origem = leituras | set(COMPLEMENTARES[tabela])
        ausentes_origem = sorted(requeridos_origem - origem.keys()) if origem else None
        ausentes_destino = sorted(escritas - destino.keys()) if destino else None
        diferencas = {}
        for spec in specs:
            for campo, ligacao in spec['ligacoes'].items():
                lido = ligacao.get('campo_lido', '').upper()
                a, b = origem.get(lido), destino.get(campo)
                if a is not None and b is not None:
                    dif = [k for k in ATRIBUTOS if k not in ('tem_default', 'calculado') and k in a and k in b and a[k] != b[k]]
                    if dif:
                        diferencas[campo] = dif
        obrigatorias_fora = sorted(c for c, info in destino.items() if c not in escritas
                                   and (info.get('not_null_coluna') or info.get('not_null_dominio'))
                                   and info.get('tem_default') == 0 and info.get('calculado') == 0)
        detalhes_auxiliar = auxiliar.get(tabela) or {}
        gatilhos = detalhes_auxiliar.get('gatilhos_ativos')
        chaves = detalhes_auxiliar.get('chaves', detalhes_auxiliar.get('chave_primaria'))
        problemas = bool(ausentes_origem or ausentes_destino or diferencas or obrigatorias_fora)
        auditoria_completa = (gatilhos is not None and chaves is not None and bool(destino)
                              and all('tem_default' in info for info in destino.values()))
        resultado[tabela] = {
            'situacao': ('nao_verificado' if not origem or not destino else
                         'revisar' if problemas else 'metadados_conferidos' if auditoria_completa else 'metadados_parciais'),
            'campos_requeridos_origem': len(requeridos_origem), 'campos_previstos_destino': len(escritas),
            'ausentes_no_principal': ausentes_origem, 'ausentes_no_auxiliar': ausentes_destino,
            'metadados_diferentes': diferencas, 'campos_obrigatorios_fora_do_ivb': obrigatorias_fora,
            'chaves_auxiliar': chaves, 'gatilhos_ativos_auxiliar': gatilhos,
        }
    return {'gravacao_habilitada': False, 'tabelas': resultado}


def ler_json(caminho):
    conteudo = caminho.read_text(encoding='utf-8-sig')
    cabecalho = 'ARQUIVO CORRETO CARREGADO'
    if conteudo.startswith(cabecalho):
        conteudo = conteudo[len(cabecalho):].lstrip()
    return json.loads(conteudo)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('jar', type=Path)
    parser.add_argument('principal', type=Path)
    parser.add_argument('auxiliar', type=Path)
    args = parser.parse_args()
    with ZipFile(args.jar) as jar:
        print(json.dumps(comparar(mapear(jar), ler_json(args.principal), ler_json(args.auxiliar)), indent=2))


if __name__ == '__main__':
    main()
