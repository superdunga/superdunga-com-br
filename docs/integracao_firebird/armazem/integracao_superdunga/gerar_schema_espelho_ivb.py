"""Generate MySQL DDL for the isolated IVB mirror. This script never connects to a database."""

import argparse
import json
import re
from pathlib import Path


TABELAS = ('EST004', 'EST007', 'EST008', 'BNC001', 'CR001')


def identificador(nome):
    if not re.fullmatch(r'[A-Za-z_][A-Za-z_0-9]{0,63}', nome):
        raise ValueError('Identificador inesperado: ' + nome)
    return '`' + nome + '`'


def tipo_mysql(coluna):
    tipo, subtipo = coluna['tipo'], coluna['subtipo']
    if tipo == 8 and subtipo == 0 and coluna['escala'] == 0:
        return 'INT'
    if tipo == 16 and subtipo in (1, 2):
        precisao, escala = coluna['precisao'], -coluna['escala']
        if 0 <= escala <= precisao <= 18:
            return f'DECIMAL({precisao},{escala})'
    if tipo == 35 and subtipo == 0:
        return 'DATETIME(4)'
    if tipo in (14, 37) and subtipo == 0:
        tamanho = coluna['caracteres']
        if 0 < tamanho <= 16383 and (tipo != 14 or tamanho <= 255):
            return f'{"CHAR" if tipo == 14 else "VARCHAR"}({tamanho})'
    raise ValueError(f'Tipo Firebird nao mapeado: {coluna["nome"]} ({tipo}/{subtipo})')


def gerar_schema(schema):
    if set(schema) != set(TABELAS):
        raise ValueError('O relatorio deve conter exatamente as cinco tabelas do IVB.')
    comandos = []
    for tabela in TABELAS:
        metadados = schema[tabela]
        colunas = metadados['colunas']
        chave = metadados['chave_primaria']
        nomes = {c['nome'].upper() for c in colunas}
        if len(nomes) != len(colunas) or not chave or len(set(chave)) != len(chave) or not set(chave) <= nomes:
            raise ValueError('Colunas ou chave primaria invalidas: ' + tabela)
        definicoes = []
        for coluna in colunas:
            nome = coluna['nome']
            obrigatorio = nome in chave or coluna['not_null_coluna'] == 1 or coluna['not_null_dominio'] == 1
            definicoes.append(f'    {identificador(nome)} {tipo_mysql(coluna)} {"NOT NULL" if obrigatorio else "NULL"}')
        definicoes.append('    PRIMARY KEY (' + ', '.join(map(identificador, chave)) + ')')
        corpo = ',\n'.join(definicoes)
        comandos.append(f'CREATE TABLE {identificador("espelho_ivb_" + tabela.lower())} (\n{corpo}\n)\n'
                       'ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;')
    return '\n\n'.join(comandos)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('relatorio', type=Path)
    args = parser.parse_args()
    texto = args.relatorio.read_text(encoding='utf-8-sig')
    if texto.startswith('ARQUIVO CORRETO CARREGADO\n'):
        texto = texto.split('\n', 1)[1]
    print(gerar_schema(json.loads(texto)))


if __name__ == '__main__':
    main()
