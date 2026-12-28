"""Restricted Firebird adapters for the catalog phase of the manual IVB."""

from contextlib import closing
import hashlib
import json
import ntpath
import re
from datetime import date, datetime, time
from decimal import Decimal

from controle_producao_ivb import serializar
from planejar_carga_ivb import cadastros_da_carga
from gerar_previa_cadastros_ivb import codigo_empresa
from plano_cadastros_manual_ivb import selecionar


ROLES = {'principal': 'SD_IVB_MARCA_E1', 'auxiliar': 'SD_IVB_CAD_GRAVA_E1'}
FLAGS = ('REGIMPORT', 'REGDISAB')
CONTROLES_AUTOMATICOS = frozenset((*FLAGS, 'REGSTAMP'))


def nome(valor):
    if not isinstance(valor, str) or not re.fullmatch(r'[A-Z][A-Z0-9_]{0,62}', valor):
        raise ValueError('Identificador invalido.')
    return valor


def contratos(mapa, tabelas):
    por_tabela = {s['tabela']: s for s in (*mapa['cadastros'], *mapa.get('cadastros_opcionais', []))}
    chaves_por_tabela = {t: ('EMPRESA', *c) for t, c, _ in cadastros_da_carga(mapa)}
    resultado = {}
    for tabela in tabelas:
        if tabela not in chaves_por_tabela or tabela not in por_tabela or tabela in resultado:
            raise ValueError('Tabela fora da fase de cadastros.')
        chaves = chaves_por_tabela[tabela]
        spec = por_tabela[tabela]
        colunas = tuple(nome(c) for c in spec['colunas_destino'])
        if tuple(spec['chave']) != chaves or len(set(colunas)) != len(colunas) or not set(chaves) <= set(colunas):
            raise ValueError('Contrato de cadastro invalido.')
        resultado[tabela] = (chaves, colunas)
    return resultado


def contratos_config(mapa, config):
    return contratos(mapa, (spec['tabela'] for spec, _, _ in selecionar(mapa, config)))


def view(lado, tabela, empresa=1):
    return f"SD_IVB_{'M' if lado == 'principal' else 'G'}_E{codigo_empresa(empresa)}_{tabela}"


def role_cadastro(lado, empresa):
    return ROLES[lado][:-1] + str(codigo_empresa(empresa))


def permissoes(lado, contrato, *, empresa=1, codigo_firebird=1):
    role = role_cadastro(lado, empresa)
    codigo = codigo_empresa(codigo_firebird)
    excecao = f'SD_IVB_ESCOPO_E{codigo_empresa(empresa)}'
    yield f'CREATE ROLE {role}'
    yield f"CREATE EXCEPTION {excecao} 'Operacao IVB fora da empresa ou precondicao aprovada'"
    for tabela, (chaves, colunas) in contrato.items():
        if lado == 'principal' and tabela == 'BNC014':
            continue
        acesso = view(lado, tabela, empresa)
        leitura = (*chaves, *FLAGS, 'REGSTAMP') if lado == 'principal' else colunas
        selecionadas = ', '.join(leitura)
        yield (f'CREATE VIEW {acesso} AS SELECT {selecionadas} FROM {tabela} '
               f'WHERE EMPRESA = {codigo}')
        filtro = ' AND '.join(f'{c} = OLD.{c}' for c in chaves)
        chaves_intactas = ' OR '.join(f'NEW.{c} IS DISTINCT FROM OLD.{c}' for c in chaves)
        if lado == 'principal':
            corpo = (f"IF ({chaves_intactas} OR NEW.REGIMPORT IS DISTINCT FROM 'S' "
                     "OR NEW.REGDISAB IS DISTINCT FROM 'S' OR OLD.REGIMPORT IS DISTINCT FROM 'N' "
                     "OR NEW.REGSTAMP IS DISTINCT FROM OLD.REGSTAMP) "
                     f"THEN EXCEPTION {excecao}; "
                     f"UPDATE {tabela} SET REGIMPORT = 'S', REGDISAB = 'S' WHERE {filtro} AND EMPRESA = {codigo} "
                     "AND REGIMPORT = 'N' RETURNING REGIMPORT, REGDISAB INTO NEW.REGIMPORT, NEW.REGDISAB;")
            eventos = 'UPDATE'
        else:
            novos = ', '.join(f'NEW.{c}' for c in colunas)
            campos = [c for c in colunas if c not in chaves]
            mudancas = ', '.join(f'{c} = NEW.{c}' for c in campos)
            corpo = (f"IF (NEW.EMPRESA IS DISTINCT FROM {codigo}) THEN EXCEPTION {excecao}; "
                     f"IF (INSERTING) THEN INSERT INTO {tabela} ({selecionadas}) VALUES ({novos}); "
                     f"ELSE BEGIN IF ({chaves_intactas}) THEN EXCEPTION {excecao}; "
                     f"UPDATE {tabela} SET {mudancas} WHERE {filtro} AND EMPRESA = {codigo}; END")
            eventos = 'INSERT OR UPDATE'
        yield (f'CREATE TRIGGER {acesso}_BIU FOR {acesso} ACTIVE BEFORE {eventos} '
               f'SQL SECURITY DEFINER AS BEGIN {corpo} '
               f'IF (ROW_COUNT <> 1) THEN EXCEPTION {excecao}; END')
        yield f'GRANT SELECT ON {acesso} TO ROLE {role}'
        # Firebird checks the view's full row for its trigger; the trigger rejects key changes.
        yield f'GRANT UPDATE ON {acesso} TO ROLE {role}'
        if lado == 'auxiliar':
            yield f'GRANT INSERT ON {acesso} TO ROLE {role}'


def identidade(cursor, lado, caminho):
    dados = cursor.execute("""SELECT MON$DATABASE_NAME, CAST(MON$CREATION_DATE AS VARCHAR(80)),
        MON$ODS_MAJOR, MON$ODS_MINOR FROM MON$DATABASE""").fetchone()
    canonico = ntpath.normcase(ntpath.normpath(dados[0].strip()))
    if canonico != ntpath.normcase(ntpath.normpath(caminho)):
        raise ValueError('Arquivo Firebird diferente do esperado.')
    valor = f'{lado}|{canonico}|{dados[1].strip()}|{dados[2]}.{dados[3]}'
    return hashlib.sha256(valor.encode('utf-8')).hexdigest()


def _validar(contrato, operacao, destino=1):
    if not isinstance(operacao, dict) or set(operacao) != {
            'tabela', 'chave', 'acao', 'campos', 'regstamp_origem'} or operacao['acao'] != 'upsert':
        raise ValueError('Operacao invalida.')
    tabela = operacao['tabela']
    stamp = operacao['regstamp_origem']
    if tabela == 'BNC014':
        if stamp is not None:
            raise ValueError('BNC014 nao marca a origem.')
    else:
        if not isinstance(stamp, str) or not re.fullmatch(r'\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?', stamp):
            raise ValueError('Informe o REGSTAMP coletado na origem.')
        datetime.fromisoformat(stamp)
    if not isinstance(tabela, str) or tabela not in contrato:
        raise ValueError('Tabela desabilitada ou fora do escopo.')
    chaves, colunas = contrato[tabela]
    chave, campos = operacao['chave'], operacao['campos']
    if (not all(isinstance(x, dict) for x in (chave, campos))
            or set(chave) != set(chaves) or type(chave['EMPRESA']) is not int or chave['EMPRESA'] != destino
            or any(type(v) not in (int, str) or (isinstance(v, str) and not v.strip()) for v in chave.values())
            or set(campos) != set(colunas) - set(chaves)):
        raise ValueError('Chave invalida ou cadastro incompleto.')
    campos = {c: valor_parametro(v) for c, v in campos.items()}
    return tabela, tuple(chave[k] for k in chaves), campos


def valor_parametro(valor):
    if isinstance(valor, dict) and set(valor) == {'base64'} and isinstance(valor['base64'], str):
        from base64 import b64decode
        return b64decode(valor['base64'], validate=True)
    if isinstance(valor, dict) and set(valor) == {'decimal'} and isinstance(valor['decimal'], str):
        if not re.fullmatch(r'-?[0-9]{1,38}(?:\.[0-9]{1,38})?', valor['decimal']):
            raise ValueError('Decimal invalido no plano.')
        return Decimal(valor['decimal'])
    if isinstance(valor, dict) and len(valor) == 1:
        tipo, texto = next(iter(valor.items()))
        classes = {'datetime': datetime, 'date': date, 'time': time}
        if tipo in classes and isinstance(texto, str):
            return classes[tipo].fromisoformat(texto)
    if valor is None or type(valor) in (int, str, bool):
        return valor
    raise ValueError('Tipo de campo nao homologado para este plano.')


class DivergenciaCadastro(RuntimeError):
    def __init__(self, tabela, campo, fase):
        self.fase = fase
        super().__init__(f'{tabela}: {campo} divergente {fase} do cadastro.')


def _normalizar(valor):
    if isinstance(valor, str):
        return valor.rstrip(' ')
    if isinstance(valor, float):
        return Decimal(str(valor))
    return valor


def _conferir(cursor, acesso, filtros, valores, colunas, op, fase):
    tabela, chave = op['tabela'], op['chave']
    # Local triggers own the replication flags and timestamp, not the source plan.
    colunas = tuple(c for c in colunas if c in chave or c not in CONTROLES_AUTOMATICOS)
    cursor.execute(f'SELECT {", ".join(colunas)} FROM {acesso} WHERE {filtros}', valores)
    linhas = cursor.fetchall()
    if len(linhas) != 1 or len(linhas[0]) != len(colunas):
        campo = 'CHAVE'
        raise DivergenciaCadastro(tabela, campo, fase)
    for campo, lido in zip(colunas, linhas[0], strict=True):
        esperado = chave[campo] if campo in chave else valor_parametro(op['campos'][campo])
        if _normalizar(lido) != _normalizar(esperado):
            raise DivergenciaCadastro(tabela, campo, fase)
    return len(colunas)


def aplicar(cursor, lado, contrato, plano, *, prova_auxiliar=None, empresa=1, origem=1, destino=1, resumo=None,
            mudancas_ncm=None, bloqueadas=None):
    comprovante = hashlib.sha256(serializar(plano).encode()).hexdigest()
    if lado == 'principal' and comprovante != prova_auxiliar:
        raise ValueError('Comprovante do auxiliar nao corresponde a este plano.')
    if not isinstance(plano, list) or len(plano) > 1000:
        raise ValueError('Lista de operacoes fora do escopo.')
    vistos = set()
    for operacao in plano:
        tabela, valores, campos = _validar(contrato, operacao, destino)
        chaves, colunas = contrato[tabela]
        chave = (tabela, valores)
        if chave in vistos:
            raise ValueError('Cadastro duplicado no plano.')
        vistos.add(chave)
        acesso = view(lado, tabela, empresa)
        filtros = ' AND '.join(f'{c} = ?' for c in chaves)
        if lado == 'principal':
            if tabela == 'BNC014':
                continue
            if bloqueadas and (tabela, serializar(operacao['chave'])) in bloqueadas:
                cursor.execute(f'SELECT REGIMPORT FROM {acesso} WHERE {filtros}', (origem, *valores[1:]))
                if cursor.fetchall() != [('N',)]:
                    raise RuntimeError('Pendencia sem marca N confirmada no principal.')
                resumo['pendentes'] += 1
                continue
            cursor.execute(f"UPDATE {acesso} SET REGIMPORT = 'S', REGDISAB = 'S' WHERE {filtros} "
                           "AND REGIMPORT = 'N' AND REGSTAMP = ? RETURNING REGIMPORT, REGDISAB",
                           (origem, *valores[1:], datetime.fromisoformat(operacao['regstamp_origem'])))
            # Firebird 4 returns a NULL row when DML RETURNING matched nothing.
            retorno = cursor.fetchall()
            if retorno != [('S', 'N')]:
                if resumo is not None and retorno in ([], [(None, None)]):
                    cursor.execute(f'SELECT REGIMPORT, REGSTAMP FROM {acesso} WHERE {filtros}',
                                   (origem, *valores[1:]))
                    linhas = cursor.fetchall()
                    if len(linhas) == 1:
                        marca, stamp = linhas[0]
                        if marca == 'N' and isinstance(stamp, datetime) and stamp != datetime.fromisoformat(operacao['regstamp_origem']):
                            resumo['pendentes'] += 1
                            continue
                        if marca == 'S':
                            resumo['ja_marcados'] += 1
                            continue
                raise RuntimeError('Marcacao da origem nao confirmada.')
        else:
            registro = {**campos, **dict(zip(chaves, valores, strict=True))}
            produto = tabela == 'EST004' and 'NCM' in campos
            existente = False
            if produto:
                rastrear = mudancas_ncm is not None and 'REGSTAMP' in colunas
                leitura = 'EMPRESA, NCM, REGSTAMP' if rastrear else 'EMPRESA'
                cursor.execute(f'SELECT {leitura} FROM {acesso} WHERE {filtros}', valores)
                linhas = cursor.fetchall()
                if linhas and (len(linhas) != 1 or linhas[0][0] != destino):
                    raise RuntimeError('Chave de produto ambigua no auxiliar.')
                existente = bool(linhas)
                if existente and rastrear:
                    _, anterior, stamp = linhas[0]
                    if _normalizar(anterior) != _normalizar(campos['NCM']):
                        mudancas_ncm.append((operacao['chave'], anterior, stamp, campos['NCM']))
            if existente:
                atualizar = [c for c in colunas if c not in chaves]
                atribuicoes = ', '.join(f'{c} = ?' for c in atualizar)
                cursor.execute(f'UPDATE {acesso} SET {atribuicoes} WHERE {filtros} RETURNING EMPRESA',
                               tuple(campos[c] for c in atualizar) + valores)
            else:
                cursor.execute(f'UPDATE OR INSERT INTO {acesso} ({", ".join(colunas)}) VALUES '
                               f'({", ".join("?" for _ in colunas)}) MATCHING ({", ".join(chaves)}) RETURNING EMPRESA',
                               tuple(registro[c] for c in colunas))
            if cursor.fetchall() != [(destino,)]:
                raise RuntimeError('Gravacao do cadastro no auxiliar nao confirmada.')
            _conferir(cursor, acesso, filtros, valores, colunas, operacao, 'antes do commit')
    return comprovante


def executor_cadastros(conectar, lado, *, usuario, caminho, identidade_esperada, contrato,
                       empresa=1, origem=1, destino=1):
    if lado not in ROLES or usuario.upper() in ('SYSDBA', 'RDB$ADMIN'):
        raise ValueError('Use uma conta exclusiva de gravacao com role restrita.')

    empresa, origem, destino = map(codigo_empresa, (empresa, origem, destino))

    def executar(pedido, dados):
        if pedido['lado'] != lado or pedido['fase'] != 'cadastros' or pedido.get('empresa', 1) != empresa:
            raise ValueError('Este adaptador grava somente a fase de cadastros.')
        plano = json.loads(dados)
        with closing(conectar()) as con, closing(con.cursor()) as cursor:
            try:
                credenciais = cursor.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
                if [x.strip().upper() for x in credenciais] != [usuario.upper(), role_cadastro(lado, empresa)]:
                    raise ValueError('Conta ou role ativa nao corresponde ao executor.')
                if identidade(cursor, lado, caminho) != identidade_esperada:
                    raise ValueError('Identidade do Firebird nao corresponde ao plano.')
                mudancas = []
                prova = aplicar(cursor, lado, contrato, plano, mudancas_ncm=mudancas, prova_auxiliar=pedido.get('prova_auxiliar'),
                                bloqueadas=pedido.get('bloqueadas'),
                                empresa=empresa, origem=origem, destino=destino, resumo=pedido.get('resumo_marcacao'))
                con.commit()
                if lado == 'auxiliar':
                    # Verify persisted values in a fresh transaction before releasing the proof.
                    total_campos = 0
                    for op in plano:
                        tabela = op['tabela']
                        chaves, colunas = contrato[tabela]
                        filtros = ' AND '.join(f'{c} = ?' for c in chaves)
                        total_campos += _conferir(cursor, view(lado, tabela, empresa), filtros,
                                                  tuple(op['chave'][c] for c in chaves), colunas, op, 'apos commit')
                    if mudancas:
                        with closing(conectar()) as leitura, closing(leitura.cursor()) as outro:
                            if identidade(outro, lado, caminho) != identidade_esperada:
                                raise ValueError('Identidade do Firebird nao corresponde ao plano.')
                            _verificar_ncm(outro, mudancas, pedido.get('rastro_ncm'), empresa)
                            leitura.rollback()
                    total_plano = sum(len(contrato[op['tabela']][1]) for op in plano)
                    con.rollback()
                    if 'conferencia' in pedido:
                        pedido['conferencia'].update(registros=len(plano), campos=total_campos)
                        if total_plano != total_campos:
                            pedido['conferencia']['controles'] = total_plano - total_campos
                return prova
            except BaseException:
                con.rollback()
                raise

    return executar


def _verificar_ncm(cursor, mudancas, registrar, empresa=1):
    # Compare two versions on the auxiliary only, never timestamps across hosts.
    tabela = 'EST004'
    for chave, anterior, stamp, esperado in mudancas:
        cursor.execute(f"SELECT NCM, REGSTAMP FROM {view('auxiliar', tabela, empresa)} WHERE EMPRESA=? AND CODPRODUTO=?",
                       (chave['EMPRESA'], chave['CODPRODUTO']))
        rows = cursor.fetchall()
        lido, versao = rows[0] if len(rows) == 1 else (None, None)
        if registrar:
            registrar(chave, anterior, stamp, esperado, lido, versao)
        campo = 'NCM'
        if len(rows) != 1 or _normalizar(lido) != _normalizar(esperado):
            raise DivergenciaCadastro(tabela, campo, 'na releitura')
        campo = 'REGSTAMP'
        if versao is None or versao == stamp:
            raise DivergenciaCadastro(tabela, campo, 'na releitura')
