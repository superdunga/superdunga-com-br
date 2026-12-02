"""Audit JDBC bindings in the original IVB class files without executing Java."""

import argparse
import json
import re
import struct
from io import BytesIO
from pathlib import Path
from zipfile import ZipFile

from gerar_previa_cadastros_ivb import CADASTROS
from planejar_carga_ivb import CADASTROS_OPCIONAIS, COMPRAS, CONTRATO, IMPORTADORES, contrato
from validar_lote_ivb_armazem import ITENS_POR_TIPO


def ler_metodos(classe):
    arquivo = BytesIO(classe)
    read = arquivo.read

    def inteiro(n=2):
        dados = read(n)
        if len(dados) != n:
            raise ValueError('Classe Java incompleta.')
        return int.from_bytes(dados, 'big')

    if inteiro(4) != 0xCAFEBABE:
        raise ValueError('Arquivo nao e uma classe Java.')
    inteiro(4)
    limite = inteiro()
    pool = [None]
    while len(pool) < limite:
        tag = inteiro(1)
        if tag == 1:
            dado = read(inteiro()).decode('utf-8', errors='replace')
        elif tag in (3, 4, 5, 6):
            dado = struct.unpack({3: '>i', 4: '>f', 5: '>q', 6: '>d'}[tag], read(8 if tag in (5, 6) else 4))[0]
        elif tag in (7, 8, 16, 19, 20):
            dado = inteiro()
        elif tag in (9, 10, 11, 12, 17, 18):
            dado = (inteiro(), inteiro())
        elif tag == 15:
            dado = (inteiro(1), inteiro())
        else:
            raise ValueError(f'Constante Java nao suportada: {tag}.')
        pool.append((tag, dado))
        if tag in (5, 6):
            pool.append(None)

    def simbolo(indice):
        tag, dado = pool[indice]
        if tag in (7, 8):
            return simbolo(dado)
        if tag in (9, 10, 11):
            classe, nome_tipo = dado
            _, (nome, tipo) = pool[nome_tipo]
            return (simbolo(classe), simbolo(nome), simbolo(tipo))
        return dado

    def atributos():
        for _ in range(inteiro()):
            nome = simbolo(inteiro())
            yield nome, read(inteiro(4))

    read(6)
    read(2 * inteiro())
    for _ in range(inteiro()):
        read(6)
        list(atributos())
    for _ in range(inteiro()):
        inteiro()
        nome = simbolo(inteiro())
        tipo = simbolo(inteiro())
        for atributo, dados in atributos():
            if atributo == 'Code':
                tamanho = int.from_bytes(dados[4:8], 'big')
                yield nome + tipo, list(instrucoes(dados[8:8 + tamanho], simbolo))


LARGURA = {
    **dict.fromkeys((16, 18, *range(21, 26), *range(54, 59), 169, 188), 1),
    **dict.fromkeys((17, 19, 20, 132, *range(153, 169), *range(178, 185), 187, 189, 192, 193, 198, 199), 2),
    197: 3, 185: 4, 186: 4, 200: 4, 201: 4,
}


def instrucoes(codigo, simbolo):
    i = 0
    while i < len(codigo):
        op = codigo[i]
        largura = LARGURA.get(op, 0)
        if op in (170, 171):
            p = (i + 4) & ~3
            if op == 170:
                inicio, fim = struct.unpack('>ii', codigo[p + 4:p + 12])
                largura = p - i - 1 + 12 + 4 * (fim - inicio + 1)
            else:
                largura = p - i - 1 + 8 + 8 * int.from_bytes(codigo[p + 4:p + 8], 'big')
        if op == 196:
            largura = 5 if codigo[i + 1] == 132 else 3
        arg = codigo[i + 1:i + 1 + largura]
        if op in (18, 19, 20, *range(178, 186)):
            valor = simbolo(int.from_bytes(arg[:1 if op == 18 else 2], 'big'))
        elif op in (16, 17):
            valor = int.from_bytes(arg, 'big', signed=True)
        elif op in (*range(153, 169), 198, 199, 200, 201):
            valor = i + int.from_bytes(arg, 'big', signed=True)
        elif 2 <= op <= 8:
            valor = op - 3
        elif op in (9, 10, 11, 12, 13, 14, 15):
            valor = {9: 0, 10: 1, 11: 0.0, 12: 1.0, 13: 2.0, 14: 0.0, 15: 1.0}[op]
        elif op in (25, 58):
            valor = arg[0]
        elif 42 <= op <= 45:
            op, valor = 25, op - 42
        elif 75 <= op <= 78:
            op, valor = 58, op - 75
        else:
            valor = None
        yield i, op, valor
        i += 1 + largura


def chamada(instrucao, classe, prefixo):
    _, op, valor = instrucao
    return (op in (182, 183, 184, 185) and isinstance(valor, tuple)
            and valor[0] == classe and valor[1].startswith(prefixo))


def literal(instrucao):
    _, op, valor = instrucao
    return (1 <= op <= 20, valor)


def ligacoes(classe, tabela, colunas, somente_metodo=None):
    campos = {coluna: [] for coluna in colunas}
    for metodo, ins in ler_metodos(classe):
        if somente_metodo is not None and metodo != somente_metodo:
            continue
        for inicio, (_, op, comando) in enumerate(ins):
            if op not in (18, 19) or not isinstance(comando, str):
                continue
            sql = CONTRATO.fullmatch(comando.strip().rstrip(';').encode())
            if not sql or sql[2].decode().upper() != tabela:
                continue
            variavel_sql = ins[inicio + 1][2] if ins[inicio + 1][1] == 58 else None
            for i in range(inicio + 1, min(inicio + 100, len(ins) - 1)):
                if (chamada(ins[i], 'java/sql/Connection', 'prepareStatement') and ins[i + 1][1] == 58
                        and (i == inicio + 1 or (variavel_sql is not None and ins[i - 1][1:] == (25, variavel_sql)))):
                    variavel = ins[i + 1][2]
                    break
            else:
                continue
            for j in range(i + 2, len(ins)):
                cod = ins[j]
                if chamada(cod, 'java/sql/PreparedStatement', 'execute') and ins[j - 1][1:] == (25, variavel):
                    break
                if not chamada(cod, 'java/sql/PreparedStatement', 'set'):
                    continue
                for k in range(j - 2, max(i, j - 32), -1):
                    eh_literal, indice = literal(ins[k + 1])
                    if ins[k][1:] != (25, variavel) or not eh_literal or type(indice) is not int or not 1 <= indice <= len(colunas):
                        continue
                    valor = ins[k + 2:j]
                    campo = {'tipo': 'revisar'}
                    if (len(valor) == 3 and valor[0][1] == 25 and valor[1][1] in (18, 19)
                            and isinstance(valor[1][2], str) and re.fullmatch(r'[A-Z][A-Z0-9_]*', valor[1][2], re.I)
                            and chamada(valor[2], 'java/sql/ResultSet', 'get')):
                        campo = {'tipo': 'leitura_jdbc', 'campo_lido': valor[1][2], 'getter': valor[2][2][1]}
                    elif len(valor) == 1 and literal(valor[0])[0] and cod[2][1] != 'setNull':
                        campo = {'tipo': 'literal_jdbc', 'valor': literal(valor[0])[1]}
                    elif len(valor) == 2 and valor[0][1:] == (25, 0) and valor[1][1] == 180:
                        campo = {'tipo': 'atributo_ivb', 'atributo': valor[1][2][1]}
                    elif len(valor) == 1 and valor[0][1] == 25:
                        campo = {'tipo': 'variavel_local', 'variavel': valor[0][2]}
                    campo['setter'] = cod[2][1]
                    campos[colunas[indice - 1]].append((campo, {'offset': cod[0], 'metodo': metodo}))
                    break
    resultado = {}
    for coluna, usos in campos.items():
        vinculo = usos[0][0] if usos and all(uso == usos[0][0] for uso, _ in usos) else {'tipo': 'revisar'}
        resultado[coluna] = {**vinculo, 'evidencias_jdbc': [evidencia for _, evidencia in usos]}
    return resultado


def mapear_opcionais(jar, mapear_importador):
    fluxo = dict(ler_metodos(jar.read('ivb_nfce/INFCE$7.class')))['run()V']
    posicao = -1
    opcionais = []
    for parametro, importador, tabela, chave in CADASTROS_OPCIONAIS:
        spec = mapear_importador(importador, tabela, ('EMPRESA', chave), '<init>()V')
        chamada_importador = (f'Imports/Import{importador}', '<init>', '()V')
        posicoes = [i for i, _, valor in fluxo if valor == chamada_importador]
        if len(posicoes) != 1 or posicoes[0] <= posicao:
            raise ValueError(f'{tabela}: ordem do importador original nao confere.')
        posicao = posicoes[0]
        corpo = dict(ler_metodos(jar.read(spec['classe_ivb'])))['<init>()V']
        consultas = [valor.strip() for _, op, valor in corpo if op in (18, 19)
                     and isinstance(valor, str) and valor.startswith(f'SELECT * FROM {tabela} WHERE ')]
        marcacoes = [valor.strip() for _, op, valor in corpo if op in (18, 19)
                     and isinstance(valor, str) and valor.startswith(f'UPDATE {tabela} SET ')]
        if len(consultas) != 1 or len(marcacoes) > 1:
            raise ValueError(f'{tabela}: consulta ou marcacao original nao identificada.')
        incremental = tabela != 'BNC014'
        if ('REGIMPORT' in consultas[0], bool(marcacoes)) != (incremental, incremental):
            raise ValueError(f'{tabela}: regra de pendencia mudou no IVB original.')
        opcionais.append({**spec, 'parametro': parametro, 'ordem_original': posicao,
                          'consulta_origem_prefixo': consultas[0],
                          'marcacao_origem_prefixo': marcacoes[0] if marcacoes else None})
    return opcionais


def mapear(jar, incluir_opcionais=False):
    def mapear_importador(importador, tabela, chaves=(), metodo=None):
        spec = contrato(jar, importador, tabela, chaves)
        spec['ligacoes'] = ligacoes(jar.read(spec['classe_ivb']), tabela, spec['colunas_destino'], metodo)
        return spec

    cadastros = [mapear_importador(importador, tabela, ('EMPRESA', *CADASTROS[tabela][0]), '<init>()V')
                 for tabela, importador in IMPORTADORES]
    compras = [{'tipos': familia, 'cabecalho': mapear_importador(cabecalho, 'EST005'),
                'itens': mapear_importador(itens, ITENS_POR_TIPO[familia.split('/')[0]])}
               for familia, cabecalho, itens in COMPRAS]
    pontuais = [mapear_importador(importador, tabela, ('EMPRESA', *CADASTROS[tabela][0]),
                                  '<init>(Ljava/lang/String;)V')
                for tabela, importador in IMPORTADORES if tabela in ('CR002', 'CP003')]
    financeiro = {tabela: mapear_importador(importador, tabela, ('EMPRESA', chave)) for importador, tabela, chave in (
        ('CP', 'CP001', 'CPCONTADOR'), ('CX', 'BNC001', 'MOVCONTADOR'),
    )}
    mapa = {'somente_leitura': True, 'gravacao_habilitada': False, 'cadastros': cadastros, 'compras': compras,
            'cadastros_pontuais_separados': pontuais, 'financeiro_compra': financeiro,
            'conhecimento_transporte': mapear_importador('ConhecimentoTransporte', 'EST043')}
    if incluir_opcionais:
        mapa['cadastros_opcionais'] = mapear_opcionais(jar, mapear_importador)
    return mapa


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('jar', type=Path)
    parser.add_argument('--incluir-opcionais', action='store_true')
    args = parser.parse_args()
    with ZipFile(args.jar) as jar:
        print(json.dumps(mapear(jar, args.incluir_opcionais), separators=(',', ':')))


if __name__ == '__main__':
    main()
