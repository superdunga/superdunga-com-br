"""Export source metadata for the company 1 mirror, without reading sales rows."""

import json

from firebird_teste import conectar


TABELAS = ('EST004', 'EST007', 'EST008', 'BNC001', 'CR001')


def auditar(con):
    cursor = con.cursor()
    resultado = {}
    for tabela in TABELAS:
        cursor.execute('''
            SELECT TRIM(r.RDB$FIELD_NAME), f.RDB$FIELD_TYPE, f.RDB$FIELD_SUB_TYPE,
                   f.RDB$FIELD_LENGTH, f.RDB$CHARACTER_LENGTH, f.RDB$FIELD_PRECISION,
                   f.RDB$FIELD_SCALE, r.RDB$NULL_FLAG, f.RDB$NULL_FLAG
            FROM RDB$RELATION_FIELDS r
            JOIN RDB$FIELDS f ON f.RDB$FIELD_NAME = r.RDB$FIELD_SOURCE
            WHERE r.RDB$RELATION_NAME = ?
            ORDER BY r.RDB$FIELD_POSITION
        ''', (tabela,))
        colunas = [dict(zip(('nome', 'tipo', 'subtipo', 'bytes', 'caracteres',
                            'precisao', 'escala', 'not_null_coluna', 'not_null_dominio'), linha))
                   for linha in cursor.fetchall()]
        if not colunas:
            raise RuntimeError('Tabela nao encontrada: ' + tabela)

        cursor.execute('''
            SELECT TRIM(s.RDB$FIELD_NAME)
            FROM RDB$RELATION_CONSTRAINTS c
            JOIN RDB$INDEX_SEGMENTS s ON s.RDB$INDEX_NAME = c.RDB$INDEX_NAME
            WHERE c.RDB$RELATION_NAME = ? AND c.RDB$CONSTRAINT_TYPE = 'PRIMARY KEY'
            ORDER BY s.RDB$FIELD_POSITION
        ''', (tabela,))
        resultado[tabela] = {'colunas': colunas, 'chave_primaria': [linha[0] for linha in cursor]}
    return resultado


if __name__ == '__main__':
    con = conectar()
    try:
        print(json.dumps(auditar(con), indent=2))
    finally:
        con.close()
