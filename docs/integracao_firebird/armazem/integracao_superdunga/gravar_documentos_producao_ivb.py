"""Restricted insert and origin-mark primitives for the two IVB document phases."""

from contextlib import closing
from copy import deepcopy
from datetime import date, datetime, time
from decimal import Decimal
import hashlib
import json
import re

from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import identidade, nome, valor_parametro
from gerar_previa_cadastros_ivb import codigo_empresa


ROLES = {'auxiliar': 'SD_IVB_DOC_GRAVA_E1', 'principal': 'SD_IVB_DOC_MARCA_E1'}
CHAVES = {'EST005': 'COMPRACONTADOR', 'EST043': 'FRETECONTADOR', 'EST007': 'VENDACONTADOR'}
FASES = {'compras_cte': {'EST005', 'EST006', 'EST022', 'EST043', 'CP001', 'BNC001'},
         'vendas_aptas': {'EST007', 'EST008'}}
NUMERACAO = {**CHAVES, 'CP001': 'CPCONTADOR', 'BNC001': 'MOVCONTADOR'}
LIMITE_NUMERO = 2147483647


def contratos_documentos(mapa, vendas):
    specs = [mapa['conhecimento_transporte'], *mapa['financeiro_compra'].values(),
             *(e[k] for e in mapa['compras'] for k in ('cabecalho', 'itens')),
             vendas['cabecalho'], vendas['itens']]
    resultado = {}
    for s in specs:
        tabela = nome(s['tabela'])
        colunas = tuple(nome(c) for c in s['colunas_destino'])
        if ('EMPRESA' not in colunas or len(set(colunas)) != len(colunas)
                or (tabela in resultado and resultado[tabela] != colunas)):
            raise ValueError(f'{tabela}: contrato de colunas invalido.')
        resultado[tabela] = colunas
    if set(resultado) != set().union(*FASES.values()):
        raise ValueError('Mapa de documentos nao corresponde ao escopo.')
    return resultado


def acesso(lado, tabela, empresa=1):
    return f"SD_IVB_{'DI' if lado == 'auxiliar' else 'DM'}_E{codigo_empresa(empresa)}_{tabela}"


def role_documentos(lado, empresa):
    return ROLES[lado][:-1] + str(codigo_empresa(empresa))


def permissoes_documentos(lado, contratos, *, empresa=1, codigo_firebird=1):
    role = role_documentos(lado, empresa)
    codigo = codigo_empresa(codigo_firebird)
    excecao = 'SD_IVB_DOC_ESCOPO' if empresa == 1 else f'SD_IVB_DOC_ESCOPO_E{empresa}'
    yield f'CREATE ROLE {role}'
    yield f"CREATE EXCEPTION {excecao} 'Documento fora do escopo do integrador'"
    for tabela, colunas in sorted(contratos.items()):
        if lado == 'principal' and tabela not in CHAVES:
            continue
        view = acesso(lado, tabela, empresa)
        if lado == 'principal':
            chave = CHAVES[tabela]
            yield f'CREATE VIEW {view} AS SELECT EMPRESA, {chave}, REGIMPORT, REGDISAB, REGSTAMP FROM {tabela} WHERE EMPRESA = {codigo}'
            yield (f'CREATE TRIGGER {view}_BU FOR {view} ACTIVE BEFORE UPDATE SQL SECURITY DEFINER AS BEGIN '
                   f'IF (NEW.EMPRESA IS DISTINCT FROM {codigo} OR NEW.{chave} IS DISTINCT FROM OLD.{chave} '
                   "OR OLD.REGIMPORT IS DISTINCT FROM 'N' OR NEW.REGIMPORT IS DISTINCT FROM 'S' "
                   "OR NEW.REGDISAB IS DISTINCT FROM 'S' OR NEW.REGSTAMP IS DISTINCT FROM OLD.REGSTAMP) "
                   f'THEN EXCEPTION {excecao}; '
                   f"UPDATE {tabela} SET REGIMPORT = 'S', REGDISAB = 'S' WHERE EMPRESA = {codigo} AND {chave} = OLD.{chave} "
                   "AND REGIMPORT = 'N' RETURNING REGIMPORT, REGDISAB INTO NEW.REGIMPORT, NEW.REGDISAB; "
                   f'IF (ROW_COUNT <> 1) THEN EXCEPTION {excecao}; END')
            yield f'GRANT SELECT, UPDATE ON {view} TO ROLE {role}'
        else:
            campos = ', '.join(colunas)
            valores = ', '.join('NEW.' + c for c in colunas)
            yield f'CREATE VIEW {view} AS SELECT {campos} FROM {tabela} WHERE EMPRESA = {codigo}'
            yield (f'CREATE TRIGGER {view}_BI FOR {view} ACTIVE BEFORE INSERT SQL SECURITY DEFINER AS BEGIN '
                   f'IF (NEW.EMPRESA IS DISTINCT FROM {codigo}) THEN EXCEPTION {excecao}; '
                   f'INSERT INTO {tabela} ({campos}) VALUES ({valores}); END')
            yield f'GRANT SELECT, INSERT ON {view} TO ROLE {role}'
    if lado == 'auxiliar':
        yield f"""CREATE FUNCTION SD_IVB_SALDO_E{empresa} (CODIGO TYPE OF COLUMN EST004.CODPRODUTO)
          RETURNS NUMERIC(18, 8) SQL SECURITY DEFINER AS DECLARE VARIABLE SALDO NUMERIC(18, 8);
          BEGIN
            SELECT S.ZTOTALESTOQUE FROM EST004 E
              JOIN SP_CALCESTOQUE_LOJA(E.EMPRESA, '01.01.3000', '01.01.1000', E.CODPRODUTO) S ON 1 = 1
              WHERE E.EMPRESA = {codigo} AND E.CODPRODUTO = :CODIGO INTO :SALDO;
            RETURN SALDO;
          END"""
        yield f'GRANT EXECUTE ON FUNCTION SD_IVB_SALDO_E{empresa} TO ROLE {role}'


def inteiro(valor):
    return type(valor) is int and valor > 0


def _tem_texto(valor):
    return isinstance(valor, str) and bool(valor.strip())


def parametro_documento(valor):
    if isinstance(valor, dict) and len(valor) == 1:
        tipos = {'data': date, 'hora': time, 'timestamp': datetime}
        chave, texto = next(iter(valor.items()))
        if chave in tipos and isinstance(texto, str):
            convertido = tipos[chave].fromisoformat(texto)
            if getattr(convertido, 'tzinfo', None) is not None:
                raise ValueError('Fuso nao previsto no documento.')
            return convertido
    return valor_parametro(valor)


def validar_documento(fase, contratos, documento, destino=1):
    if set(documento) != {'origem', 'regstamp_origem', 'registros'}:
        raise ValueError('Documento fora do contrato.')
    origem = documento['origem']
    stamp = documento['regstamp_origem']
    if not inteiro(origem) or not isinstance(stamp, str) or not re.fullmatch(
            r'\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?', stamp):
        raise ValueError('Chave ou versao da origem invalida.')
    datetime.fromisoformat(stamp)
    registros = documento['registros']
    if not isinstance(registros, list) or not 1 <= len(registros) <= 2000:
        raise ValueError('Documento vazio ou acima do limite.')
    for reg in registros:
        if set(reg) != {'tabela', 'campos'}:
            raise ValueError('Registro invalido.')
        t, c = reg['tabela'], reg['campos']
        if (t not in FASES[fase] or set(c) - set(contratos[t])
                or type(c.get('EMPRESA')) is not int or c['EMPRESA'] != destino):
            raise ValueError('Tabela ou colunas fora do escopo do Firebird auxiliar.')
        for valor in c.values():
            parametro_documento(valor)
    cab = registros[0]['tabela']
    campos = registros[0]['campos']
    if cab not in CHAVES or (fase == 'vendas_aptas') != (cab == 'EST007'):
        raise ValueError('Cabecalho nao corresponde a fase.')
    numero = campos.get(CHAVES[cab])
    if not inteiro(numero):
        raise ValueError('Numero de destino ainda nao reservado.')
    if cab == 'EST007':
        if (campos.get('DOCORIGEMGERADO') not in (origem, str(origem))
                or campos.get('TIPOGERADO') != 'IMP' or campos.get('CLASSIFICACAO') != 'I'
                or campos.get('FINANCGERADO') != 'N' or campos.get('CANCELADO') != 'N'
                or any(campos.get(c) not in (None, '') for c in ('CHAVENFCE', 'PROTOCOLONFCE', 'RECIBONFCE'))):
            raise ValueError('Venda sem vinculo IVB ou com dados fiscais/financeiros indevidos.')
        item, fk, seq = 'EST008', 'ITEMVENDACONTADOR', 'VENDACONTA'
    elif cab == 'EST005':
        if (campos.get('TIPONOTA') not in ('RV', 'SV', 'CS') or campos.get('CLASSIFICACAO') != '1'
                or not _tem_texto(campos.get('NUMDOC')) or not inteiro(campos.get('FORNECEDOR'))):
            raise ValueError('Identificacao da compra incompleta.')
        item, fk, seq = ('EST006' if campos['TIPONOTA'] == 'RV' else 'EST022'), 'ITEMCOMPRACONTADOR', 'COMPRACONTA'
    else:
        if (campos.get('CLASSIFICACAO') != '1' or not _tem_texto(campos.get('NUMDOC'))
                or not inteiro(campos.get('TRANSPORTADORA'))):
            raise ValueError('Identificacao do CT-e incompleta.')
        item, fk, seq = None, None, None
    tipos_financeiro = {'EST005': 'COMPR' if campos.get('TIPONOTA') == 'RV' else 'COMCS', 'EST043': 'FRETE'}
    sequencias, financeiros = set(), set()
    iniciou_financeiro = False
    for r in registros[1:]:
        t, c = r['tabela'], r['campos']
        if t == item:
            if (iniciou_financeiro or c.get(fk) != numero or not inteiro(c.get(seq))
                    or c[seq] in sequencias):
                raise ValueError('Item sem vinculo unico com o cabecalho.')
            sequencias.add(c[seq])
        elif t in ('CP001', 'BNC001') and cab in tipos_financeiro:
            iniciou_financeiro = True
            id_linha = c.get('CPCONTADOR' if t == 'CP001' else 'MOVCONTADOR')
            if (not inteiro(id_linha) or (t, id_linha) in financeiros
                    or c.get('TIPODOCORIGEM') != tipos_financeiro[cab]
                    or c.get('NUMDOCORIGEM') not in (
                        (numero, str(numero)) if t == 'CP001' else (origem, str(origem)))):
                raise ValueError('Financeiro sem vinculo unico com o cabecalho.')
            financeiros.add((t, id_linha))
        else:
            raise ValueError('Registro fora da familia do documento.')
    if item and not sequencias:
        raise ValueError('Documento sem itens.')
    return cab, numero


def _revalidar_duplicidade(cursor, cab, campos, empresa, destino):
    if cab == 'EST007':
        filtro = "CLASSIFICACAO = 'I' AND TIPOGERADO = 'IMP' AND DOCORIGEMGERADO = ?"
        binds = (campos['DOCORIGEMGERADO'],)
    elif cab == 'EST005':
        fornecedor, doc, tipo = (campos[c] for c in ('FORNECEDOR', 'NUMDOC', 'TIPONOTA'))
        filtro = 'FORNECEDOR = ? AND NUMDOC = ? AND ' + ("TIPONOTA = 'RV'" if tipo == 'RV' else "TIPONOTA IN ('SV', 'CS')")
        binds = (fornecedor, doc)
        if _tem_texto(campos.get('CHAVENFE')):
            filtro = '(' + filtro + ') OR CHAVENFE = ?'
            binds += (campos['CHAVENFE'],)
    else:
        filtro = 'TRANSPORTADORA = ? AND NUMDOC = ?'
        binds = (campos['TRANSPORTADORA'], campos['NUMDOC'])
        if _tem_texto(campos.get('CHAVECTE')):
            filtro = '(' + filtro + ') OR CHAVECTE = ?'
            binds += (campos['CHAVECTE'],)
    cursor.execute(f'SELECT FIRST 1 1 FROM {acesso("auxiliar", cab, empresa)} WHERE EMPRESA = ? AND ({filtro})',
                   (destino, *binds))
    if cursor.fetchone() is not None:
        raise ValueError('Documento ja existe no auxiliar; conferir sem sobrescrever.')


def _saldo(cursor, codigo, empresa):
    saldo = cursor.execute(f'SELECT SD_IVB_SALDO_E{codigo_empresa(empresa)}(?) FROM RDB$DATABASE', (codigo,)).fetchone()[0]
    if saldo is None:
        raise ValueError('Produto sem estoque verificavel no auxiliar.')
    return Decimal(str(saldo))


def iniciar_reserva(con, lado, fase, *, auxiliar_exclusivo_ivb=False):
    from fdb import TPB, isc_tpb_lock_write, isc_tpb_nowait, isc_tpb_protected

    tpb = TPB()
    tpb.lock_resolution = isc_tpb_nowait
    if fase == 'vendas_aptas' and auxiliar_exclusivo_ivb is True:
        # The auxiliary has one sales writer. Its company PK arbitrates any collision;
        # the source update already matches the original row and version (REGSTAMP).
        from fdb import isc_tpb_read_committed, isc_tpb_rec_version
        tpb.isolation_level = (isc_tpb_read_committed, isc_tpb_rec_version)
        con.begin(tpb=tpb)
        return
    tabelas = FASES[fase]
    if lado == 'principal':
        tabelas = tabelas & CHAVES.keys()
    elif fase == 'vendas_aptas':
        tabelas = tabelas | {'EST004', 'EST005', 'EST006', 'EST698'}
    for tabela in sorted(tabelas):
        tpb.table_reservation[tabela] = (isc_tpb_protected, isc_tpb_lock_write)
    con.begin(tpb=tpb)


def numerar_documentos(cursor, fase, contratos, documentos, *, empresa=1, destino=1):
    numeros = {}
    resultado = deepcopy(documentos)

    def proximo(tabela):
        chave = NUMERACAO[tabela]
        if tabela not in numeros:
            linha = cursor.execute(f'SELECT COALESCE(MAX({chave}), 0) FROM {acesso("auxiliar", tabela, empresa)} '
                                   'WHERE EMPRESA = ?', (destino,)).fetchone()
            numeros[tabela] = linha[0]
        if type(numeros[tabela]) is not int or not 0 <= numeros[tabela] < LIMITE_NUMERO:
            raise ValueError('Faixa de numeracao do auxiliar indisponivel.')
        numeros[tabela] += 1
        return numeros[tabela]

    for documento in resultado:
        cab, _ = validar_documento(fase, contratos, documento, destino)
        reg = documento['registros']
        novo = proximo(cab)
        reg[0]['campos'][CHAVES[cab]] = novo
        for r in reg[1:]:
            tabela, c = r['tabela'], r['campos']
            if tabela in ('EST006', 'EST022', 'EST008'):
                c['ITEMVENDACONTADOR' if tabela == 'EST008' else 'ITEMCOMPRACONTADOR'] = novo
            elif tabela in ('CP001', 'BNC001'):
                c[NUMERACAO[tabela]] = proximo(tabela)
                if tabela == 'CP001':
                    c['NUMDOCORIGEM'] = str(novo) if isinstance(c['NUMDOCORIGEM'], str) else novo
    return resultado


def inserir_documento(cursor, fase, contratos, documento, *, empresa=1, destino=1):
    cab, _ = validar_documento(fase, contratos, documento, destino)
    registros = documento['registros']
    _revalidar_duplicidade(cursor, cab, registros[0]['campos'], empresa, destino)
    saldo, baixa = {}, {}
    if cab == 'EST007':
        for registro in registros[1:]:
            item = registro['campos']
            if item.get('CANCELADO') != 'N':
                raise ValueError('Venda com item cancelado requer revisao antes da gravacao.')
            if item.get('MOVESTOQUE') == 'S':
                produto = item.get('PRODUTO')
                quantidade = parametro_documento(item.get('QTDE'))
                if not _tem_texto(produto) or not isinstance(quantidade, (int, Decimal)) or quantidade <= 0:
                    raise ValueError('Produto ou quantidade da venda invalida.')
                baixa[produto] = baixa.get(produto, Decimal(0)) + quantidade
        for produto, quantidade in baixa.items():
            saldo[produto] = _saldo(cursor, produto, empresa)
            if saldo[produto] < quantidade:
                raise ValueError('Saldo insuficiente no auxiliar.')
    for registro in registros:
        tabela, campos = registro['tabela'], registro['campos']
        nomes = ', '.join(campos)
        valores = tuple(parametro_documento(v) for v in campos.values())
        binds = ', '.join('?' for _ in valores)
        cursor.execute(f'INSERT INTO {acesso("auxiliar", tabela, empresa)} ({nomes}) VALUES ({binds}) RETURNING EMPRESA', valores)
        if cursor.fetchall() != [(destino,)]:
            raise RuntimeError('Inclusao da linha nao confirmada.')
    if cab == 'EST007':
        for registro in registros:
            verificar_valores_venda(cursor, registro['tabela'], registro['campos'], empresa, destino)
    if any(_saldo(cursor, p, empresa) != saldo[p] - baixa[p] for p in saldo):
        raise RuntimeError('A baixa de estoque nao corresponde aos itens da venda.')


def verificar_valores_venda(cursor, tabela, campos, empresa, destino):
    nomes, chaves = (('TOTPRODVENDA', 'TOTPRODBRUTO', 'TOTNFPED'), ('VENDACONTADOR',)) if tabela == 'EST007' else (
        ('QTDE', 'VALOR', 'TOTPROD'), ('ITEMVENDACONTADOR', 'VENDACONTA'))
    nomes = [nome for nome in nomes if campos.get(nome) is not None]
    if not nomes:
        return
    filtro = ' AND '.join(f'{chave} = ?' for chave in chaves)
    linha = cursor.execute(f'SELECT {", ".join(nomes)} FROM {acesso("auxiliar", tabela, empresa)} '
                           f'WHERE EMPRESA = ? AND {filtro}', (destino, *(campos[c] for c in chaves))).fetchone()
    esperado = tuple(Decimal(str(parametro_documento(campos[n]))) for n in nomes)
    if linha != esperado:
        raise RuntimeError('Quantidade ou valor da venda divergiu apos a gravacao no auxiliar.')


def marcar_documento(cursor, fase, contratos, documento, *, empresa=1, origem=1, destino=1):
    tabela, _ = validar_documento(fase, contratos, documento, destino)
    cursor.execute(f"""UPDATE {acesso('principal', tabela, empresa)} SET REGIMPORT = 'S', REGDISAB = 'S'
        WHERE EMPRESA = ? AND {CHAVES[tabela]} = ? AND REGIMPORT = 'N' AND REGSTAMP = ?
        RETURNING REGIMPORT, REGDISAB""",
                   (origem, documento['origem'], datetime.fromisoformat(documento['regstamp_origem'])))
    if cursor.fetchall() != [('S', 'N')]:
        raise RuntimeError('Documento de origem mudou ou ja foi marcado.')


def executor_documentos(conectar, lado, *, usuario, caminho, identidade_esperada, contratos,
                        empresa=1, origem=1, destino=1, auxiliar_exclusivo_ivb=False):
    if lado not in ROLES or usuario.upper() in ('SYSDBA', 'RDB$ADMIN'):
        raise ValueError('Use uma conta exclusiva de documentos com role restrita.')

    empresa, origem, destino = map(codigo_empresa, (empresa, origem, destino))

    def executar(pedido, dados):
        fase = pedido['fase']
        if pedido['lado'] != lado or fase not in FASES or pedido.get('empresa', 1) != empresa:
            raise ValueError('Pedido fora das fases de documentos.')
        docs = json.loads(dados)
        if not isinstance(docs, list) or not 1 <= len(docs) <= 100:
            raise ValueError('Numero de documentos fora do limite do lote.')
        prova = hashlib.sha256(serializar(docs).encode()).hexdigest()
        if lado == 'principal' and pedido.get('prova_auxiliar') != prova:
            raise ValueError('Comprovante nao corresponde ao plano de documentos.')
        vistos = set()
        for documento in docs:
            t, _ = validar_documento(fase, contratos, documento, destino)
            vinculo = (t, documento['origem'])
            if vinculo in vistos:
                raise ValueError('Documento repetido no plano.')
            vistos.add(vinculo)
        with closing(conectar()) as con, closing(con.cursor()) as cursor:
            try:
                iniciar_reserva(con, lado, fase, auxiliar_exclusivo_ivb=auxiliar_exclusivo_ivb)
                atual = cursor.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
                if [v.strip().upper() for v in atual] != [usuario.upper(), role_documentos(lado, empresa)]:
                    raise ValueError('Conta ou role fora do escopo.')
                if identidade(cursor, lado, caminho) != identidade_esperada:
                    raise ValueError('Identidade Firebird divergente.')
                if lado == 'auxiliar':
                    efetivos = numerar_documentos(cursor, fase, contratos, docs, empresa=empresa, destino=destino)
                    for documento in efetivos:
                        inserir_documento(cursor, fase, contratos, documento, empresa=empresa, destino=destino)
                else:
                    for documento in docs:
                        marcar_documento(cursor, fase, contratos, documento, empresa=empresa, origem=origem, destino=destino)
                con.commit()
            except BaseException:
                con.rollback()
                raise
        return prova

    return executar
