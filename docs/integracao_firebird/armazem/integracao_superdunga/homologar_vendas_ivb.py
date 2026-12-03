"""Execute and retry the NFCE lot on disposable local Firebird copies only."""

import json
import re
import shutil
import tempfile
from collections import defaultdict
from contextlib import closing, contextmanager
from datetime import date, datetime, time
from decimal import Decimal
from hashlib import sha256
from pathlib import Path

from compilar_carga_ivb import comando_destino
from consultar_estoque_ivb_auxiliar import SQL_ESTOQUE_IVB
from consultar_substitutos_ivb import sugerir
from montar_carga_ivb import igual
from parametros_vendas_ivb import data_inicial_vendas, parametros_vendas, tabela_leitura
from preparar_venda_ivb import ajustar_quantidades_produto, linhas_ativas, preparar_venda, tem_fracao


class MarcacaoVendaPendente(RuntimeError):
    pass


class VendaParaRevisar(ValueError):
    def __init__(self, motivo, mensagem, **detalhes):
        super().__init__(mensagem)
        self.motivo = motivo
        self.detalhes = detalhes


@contextmanager
def criar_auxiliar_teste(modelo):
    modelo = Path(modelo).resolve(strict=True)
    if (modelo.parent.parent != Path(tempfile.gettempdir()).resolve()
            or not modelo.parent.name.startswith('sd-ivb-schema-') or modelo.name.lower() != 'auxiliar_homologacao.fdb'):
        raise ValueError('Somente o modelo local de metadados e aceito.')
    with tempfile.TemporaryDirectory(prefix='sd-ivb-vendas-') as pasta:
        auxiliar = Path(pasta) / 'auxiliar_teste.fdb'
        shutil.copyfile(modelo, auxiliar)
        shutil.copyfile(modelo, auxiliar.with_name('principal_teste.fdb'))
        yield auxiliar


def estoque(cursor, codigo):
    linha = cursor.execute(SQL_ESTOQUE_IVB, (1, codigo)).fetchone()
    if linha is None or linha[1] is None:
        raise ValueError(f'Estoque nao confirmado para {codigo}.')
    return Decimal(str(linha[1]))


def identidade_itens(cursor, numero, *, leitura_producao=False, destino=1):
    tabela = tabela_leitura('EST008', leitura_producao)
    linhas = cursor.execute(f'''
        SELECT VENDACONTA, TRIM(PRODUTO), QTDE, TRIM(CANCELADO)
        FROM {tabela} WHERE EMPRESA = ? AND ITEMVENDACONTADOR = ? ORDER BY VENDACONTA
    ''', (destino, numero)).fetchall()
    return {seq: (codigo, Decimal(str(qtde or 0)), cancelado) for seq, codigo, qtde, cancelado in linhas}


def completar_substituicoes_auxiliar(cursor, entrada, config, *, leitura_producao=False, destino=1):
    tabela = tabela_leitura('EST004', leitura_producao)
    if config['VerificarEstoque'] == 'N' and entrada.get('substituicoes'):
        raise VendaParaRevisar('substituicao_desativada', 'Substituicao desativada com VerificarEstoque=N.')
    substituicoes = {}
    for original, troca in entrada.get('substituicoes', {}).items():
        dados = {'codigo': troca.get('codigo')}
        if leitura_producao:
            linhas = linhas_ativas(entrada['itens'], original)
            if tem_fracao(linhas) or 'quantidades_auxiliares' in troca:
                orig = cursor.execute(f'SELECT UNIDADE FROM {tabela} WHERE EMPRESA=? AND CODPRODUTO=?', (destino, original)).fetchone()
                alvo = cursor.execute(f'SELECT PESADO, UNIDADE FROM {tabela} WHERE EMPRESA=? AND CODPRODUTO=?',
                                      (destino, dados['codigo'])).fetchone()
                if not alvo:
                    raise VendaParaRevisar('substituto_ausente', 'Substituto nao encontrado.', produto=original)
                unidade = (orig[0] or '').strip().upper() if orig else ''
                if 'quantidades_auxiliares' in troca:
                    necessaria = sum((Decimal(str(x['QTDE'])) for x in linhas), Decimal(0))
                    if (not igual(alvo[0], 'N')
                            or sugerir(cursor, original, necessaria, leitura_producao=leitura_producao,
                                       fracionado=True, destino=destino)['situacao'] != 'sem_candidato'):
                        raise VendaParaRevisar('ajuste_quantidade_indisponivel',
                                               'Ajuste manual nao permitido para este produto.', produto=original)
                    try:
                        ajustar_quantidades_produto(linhas, troca['quantidades_auxiliares'])
                    except ValueError as erro:
                        raise VendaParaRevisar('ajuste_quantidade_invalido', str(erro), produto=original) from erro
                    dados['quantidades_auxiliares'] = troca['quantidades_auxiliares']
                elif not (unidade and igual(alvo[0], 'S') and (alvo[1] or '').strip().upper() == unidade):
                    raise VendaParaRevisar('unidade_incompativel', 'Item fracionado exige substituto pesavel compativel.',
                                           produto=original)
        if config['ManterNome'] == 'S':
            linha = cursor.execute(f'SELECT DESCPRODUTO FROM {tabela} WHERE EMPRESA = ? AND CODPRODUTO = ?',
                                   (destino, original)).fetchone()
            if linha is None or not (linha[0] or '').strip():
                raise VendaParaRevisar('descricao_original_indisponivel',
                                       'Descricao do produto original nao encontrada no auxiliar.', produto=original)
            dados['descricao_original_auxiliar'] = linha[0].strip()
        if config['SimplesNacional'] == 'S':
            linha = cursor.execute(f'''
                SELECT CFOPDENTRO, CSOSNCF, TRIBUTACAO FROM {tabela} WHERE EMPRESA = ? AND CODPRODUTO = ?
            ''', (destino, dados['codigo'])).fetchone()
            if linha is None:
                raise VendaParaRevisar('produto_ausente', 'Produto substituto ausente no auxiliar.',
                                       produto=dados['codigo'])
            dados['tributacao_substituto'] = dict(zip(('CFOPVENDA', 'CSTITEM', 'TRIBUTACAO'), linha))
        substituicoes[original] = dados
    return {**entrada, 'substituicoes': substituicoes}


def preparar_no_auxiliar(cursor, mapa, entrada, somente_confirmar, consumos_previstos=None, *, parametros=None,
                        numero_provisorio=None, leitura_producao=False, origem_firebird=1, destino=1,
                        diagnostico=None):
    venda = entrada['venda']
    origem = venda['VENDACONTADOR']
    numdoc = f'I{origem}'
    tabela = tabela_leitura('EST007', leitura_producao)
    linhas = cursor.execute(f'''
        SELECT VENDACONTADOR, TRIM(NUMDOC), DOCORIGEMGERADO, MODELO, TRIM(CLASSIFICACAO)
        FROM {tabela} WHERE EMPRESA = ? AND TIPOGERADO = 'IMP' AND (NUMDOC = ? OR DOCORIGEMGERADO = ?)
    ''', (destino, numdoc, origem)).fetchall()
    if linhas:
        if (len(linhas) != 1 or linhas[0][1:3] != (numdoc, origem)
                or not igual(linhas[0][3], '65') or linhas[0][4] != 'I'):
            raise VendaParaRevisar('referencia_ambigua', f'Referencia de venda ambigua no auxiliar: {origem}.')
        numero = linhas[0][0]
    else:
        if somente_confirmar:
            raise VendaParaRevisar('origem_marcada_sem_destino', f'Venda {origem} marcada na origem, mas ausente no auxiliar.')
        numero = numero_provisorio
        if numero is None:
            numero = cursor.execute('SELECT COALESCE(MAX(VENDACONTADOR), 0) FROM EST007 WHERE EMPRESA = ?', (destino,)).fetchone()[0] + 1
    plano = preparar_venda(mapa, venda, entrada['itens'], numero, entrada.get('substituicoes', {}),
                           entrada.get('cliente_origem'), parametros=parametros,
                           empresa_origem=origem_firebird, empresa_destino=destino)
    esperado = {i['campos']['VENDACONTA']: (str(i['campos']['PRODUTO']).strip(),
                Decimal(str(i['campos'].get('QTDE') or 0)), 'S' if igual(i['campos'].get('CANCELADO'), 'S') else 'N')
                for i in plano['itens']}
    if linhas:
        if identidade_itens(cursor, numero, leitura_producao=leitura_producao, destino=destino) != esperado:
            raise VendaParaRevisar('itens_divergentes', f'Venda {origem} ja existe com itens diferentes no auxiliar.')
        return numero, None, esperado, {}, {}
    if parametros_vendas(parametros)['VerificarEstoque'] == 'N':
        return numero, plano, esperado, {}, {}

    quantidades = defaultdict(Decimal)
    for codigo, quantidade, cancelado in esperado.values():
        if cancelado == 'N':
            quantidades[codigo] += quantidade
    saldos = {}
    problemas = []
    produtos = tabela_leitura('EST004', leitura_producao)
    sql_saldo = (f'SELECT DESCPRODUTO, SALDO FROM {produtos} WHERE EMPRESA = ? AND CODPRODUTO = ?'
                 if leitura_producao else SQL_ESTOQUE_IVB)
    for codigo, quantidade in quantidades.items():
        linha = cursor.execute(sql_saldo, (destino, codigo)).fetchone()
        erro = None
        saldo = None if linha is None or linha[1] is None else Decimal(str(linha[1])) - (consumos_previstos or {}).get(codigo, Decimal(0))
        if diagnostico is not None:
            diagnostico[codigo] = ((linha[0] or '').strip() if linha else '', saldo)
        if saldo is None:
            motivo = 'produto_ausente' if linha is None else 'saldo_indisponivel'
            erro = VendaParaRevisar(motivo, f'Estoque nao confirmado para {codigo}.',
                                   produto=codigo, quantidade=str(quantidade))
        elif saldo < quantidade:
            erro = VendaParaRevisar('saldo_insuficiente', f'Estoque insuficiente para a venda {origem}.',
                                   produto=codigo, saldo=str(saldo), quantidade=str(quantidade))
        if erro is not None:
            if diagnostico is None:
                raise erro
            problemas.append(erro)
        else:
            saldos[codigo] = saldo
    if problemas:
        primeiro = problemas[0]
        primeiro.detalhes.update(outros_problemas=problemas[1:], itens_planejados=esperado)
        raise primeiro
    return numero, plano, esperado, quantidades, saldos


def gravar(cursor, mapa, entrada, somente_confirmar=False, *, parametros=None):
    numero, plano, esperado, quantidades, saldos = preparar_no_auxiliar(
        cursor, mapa, entrada, somente_confirmar, parametros=parametros)
    if plano is None:
        return 'ja_integrada', numero
    origem = plano['venda_origem']
    comando = comando_destino(plano['cabecalho'], mapa['cabecalho'], {}, 1)
    cursor.execute(comando['sql'], comando['parametros'])
    for item in plano['itens']:
        campos = item['campos']
        cancelado = igual(campos.get('CANCELADO'), 'S')
        if cancelado:
            # EST008_MOVESTOQ initially copies CANCELADO from the header; suppress movement first.
            campos['MOVESTOQUE'] = 'N'
        comando = comando_destino(item, mapa['itens'], {}, 1)
        cursor.execute(comando['sql'], comando['parametros'])
        if cancelado:
            cursor.execute('''
                UPDATE EST008 SET CANCELADO = 'S'
                WHERE EMPRESA = 1 AND ITEMVENDACONTADOR = ? AND VENDACONTA = ?
            ''', (numero, campos['VENDACONTA']))
    if identidade_itens(cursor, numero) != esperado:
        raise ValueError(f'Itens gravados diferem da venda {origem}.')
    if any(estoque(cursor, codigo) != saldos[codigo] - quantidade for codigo, quantidade in quantidades.items()):
        raise ValueError(f'O estoque nao baixou conforme a venda {origem}.')
    return 'integrada', numero


def caminho_teste(caminho, nome):
    arquivo = Path(caminho).resolve(strict=True)
    if (arquivo.parent.parent != Path(tempfile.gettempdir()).resolve()
            or not arquivo.parent.name.startswith('sd-ivb-vendas-') or arquivo.name.lower() != nome):
        raise ValueError('Gravacao restrita a uma copia temporaria local de homologacao.')
    return arquivo


def reservar(fdb, con, tabelas):
    tpb = fdb.TPB()
    tpb.lock_resolution = fdb.isc_tpb_nowait
    for tabela in tabelas:
        tpb.table_reservation[tabela] = (fdb.isc_tpb_protected, fdb.isc_tpb_lock_write)
    con.begin(tpb=tpb)


def executar_lote_teste(fdb, auxiliar, mapa, lote):
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    config = parametros_vendas()
    with closing(fdb.connect(dsn=str(arquivo), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
        reservar(fdb, con, ('EST007', 'EST008', 'EST698'))
        try:
            with closing(con.cursor()) as cursor:
                resultado = [gravar(cursor, mapa, completar_substituicoes_auxiliar(cursor, entrada, config))
                             for entrada in lote]
            con.commit()
            return resultado
        finally:
            if con.main_transaction.active:
                con.rollback()


def ler_origem(cursor, mapa, numero, substituicoes, config, *, leitura_producao=False, origem=1):
    if type(numero) is not int or numero <= 0:
        raise ValueError('Numero da venda de origem invalido.')

    def carregar(spec, tabela, chave, extras, ordem=''):
        colunas = sorted(set(extras) | {r['campo_lido'].upper() for r in spec['ligacoes'].values()
                                       if r['tipo'] == 'leitura_jdbc'})
        if not all(re.fullmatch(r'[A-Z][A-Z0-9_]*', campo) for campo in colunas):
            raise ValueError('Campo de origem invalido.')
        tabela = tabela_leitura(tabela, leitura_producao)
        sql = f"SELECT {', '.join(colunas)} FROM {tabela} WHERE EMPRESA = ? AND {chave} = ? {ordem}"
        return [dict(zip(colunas, linha)) for linha in cursor.execute(sql, (origem, numero)).fetchall()]

    vendas = carregar(mapa['cabecalho'], 'EST007', 'VENDACONTADOR', (
        'EMPRESA', 'VENDACONTADOR', 'REGIMPORT', 'REGDISAB', 'FINANCGERADO', 'TIPOVENDA',
        'CMCONTADOR', 'CANCELADO', 'DTCANCELADO', 'CLIENTE', 'DTVENDA',
    ))
    if len(vendas) != 1:
        raise VendaParaRevisar('venda_ausente_na_origem', f'Venda {numero} nao confirmada na origem.')
    venda = vendas[0]
    marcada = igual(venda['REGIMPORT'], 'S') and igual(venda['REGDISAB'], 'N')
    if marcada:
        # The payload builder requires an eligible pending sale; a marked sale may only be checked.
        venda['REGIMPORT'] = 'N'
    elif not igual(venda['REGIMPORT'], 'N') or (venda['REGDISAB'] is not None and not igual(venda['REGDISAB'], 'N')):
        raise VendaParaRevisar('marcacao_origem_inconsistente', f'Marcacao inconsistente na origem: {numero}.')
    itens = carregar(mapa['itens'], 'EST008', 'ITEMVENDACONTADOR',
                     ('EMPRESA', 'ITEMVENDACONTADOR', 'VENDACONTA', 'PRODUTO', 'QTDE', 'CANCELADO',
                      'CFOPVENDA', 'CSTITEM', 'TRIBUTACAO'),
                     'ORDER BY VENDACONTA')
    cliente_origem = None
    if config['DadosClienteNFCE'] == 'S' and venda['CLIENTE'] not in (None, 0, '0', ''):
        clientes = tabela_leitura('CR002', leitura_producao)
        cadastro = cursor.execute(f'''
            SELECT CLICONTADOR, TIPOCLIENTE, NOME, CPF, CGC FROM {clientes} WHERE EMPRESA = ? AND CLICONTADOR = ?
        ''', (origem, venda['CLIENTE'])).fetchone()
        if cadastro is not None:
            cliente_origem = dict(zip(('CLICONTADOR', 'TIPOCLIENTE', 'NOME', 'CPF', 'CGC'), cadastro), EMPRESA=origem)
    return marcada, {'venda': venda, 'itens': itens, 'substituicoes': substituicoes, 'cliente_origem': cliente_origem}


def assinatura_previa(entrada):
    def serializar(valor):
        if isinstance(valor, (date, time)):
            return valor.isoformat()
        if isinstance(valor, Decimal):
            return format(valor, 'f')
        if isinstance(valor, (bytes, memoryview)):
            return bytes(valor).hex()
        raise TypeError(f'Campo de venda sem representacao estavel: {type(valor).__name__}.')

    # Marking the source changes only synchronization metadata, not the approved sale.
    metadados = {'REGIMPORT', 'REGDISAB', 'REGSTAMP'}
    base = {**entrada, 'venda': {k: v for k, v in entrada['venda'].items() if k not in metadados}}
    dados = json.dumps(base, sort_keys=True, separators=(',', ':'), default=serializar, allow_nan=False)
    return sha256(dados.encode('utf-8')).hexdigest()


def executar_e_marcar_teste(fdb, auxiliar, mapa, selecao):
    return _executar_selecao_teste(fdb, auxiliar, mapa, selecao, permitir_pendencias=False)


def executar_aptas_teste(fdb, auxiliar, mapa, selecao):
    return _executar_selecao_teste(fdb, auxiliar, mapa, selecao, permitir_pendencias=True)


def prever_aptas_teste(fdb, auxiliar, mapa, selecao, *, parametros=None):
    return _executar_selecao_teste(fdb, auxiliar, mapa, selecao, permitir_pendencias=True, somente_previa=True,
                                   parametros=parametros)


def confirmar_previa_teste(fdb, auxiliar, mapa, selecao, previa, *, parametros=None):
    por_numero = {item['venda_origem']: item for item in selecao}
    if len(por_numero) != len(selecao):
        raise ValueError('A selecao contem vendas repetidas.')
    aptas = []
    assinaturas = {}
    for item in previa:
        if item['situacao'] != 'apta':
            continue
        numero = item['venda_origem']
        assinatura = item.get('assinatura')
        if (numero in assinaturas or numero not in por_numero
                or not isinstance(assinatura, str) or not re.fullmatch(r'[a-f0-9]{64}', assinatura)):
            raise ValueError('A previa nao corresponde a selecao do lote.')
        aptas.append(por_numero[numero])
        assinaturas[numero] = assinatura
    return _executar_selecao_teste(fdb, auxiliar, mapa, aptas, permitir_pendencias=True,
                                   assinaturas=assinaturas, parametros=parametros)


def iniciar_dupla(fdb, conexao, tabelas, somente_previa):
    if somente_previa:
        conexao.begin(tpb=bytes((fdb.isc_tpb_version3, fdb.isc_tpb_read, fdb.isc_tpb_concurrency, fdb.isc_tpb_nowait)))
    else:
        reservar(fdb, conexao, tabelas)


def _executar_selecao_teste(fdb, auxiliar, mapa, selecao, permitir_pendencias, somente_previa=False,
                           assinaturas=None, parametros=None):
    config = parametros_vendas(parametros)
    inicio = data_inicial_vendas(config)
    arquivo = caminho_teste(auxiliar, 'auxiliar_teste.fdb')
    principal = caminho_teste(arquivo.with_name('principal_teste.fdb'), 'principal_teste.fdb')
    if principal.parent != arquivo.parent or principal.samefile(arquivo):
        raise ValueError('As copias de origem e destino devem ser distintas.')
    numeros = [entrada['venda_origem'] for entrada in selecao]
    if len(set(numeros)) != len(numeros):
        raise ValueError('A selecao contem vendas repetidas.')

    def conectar(caminho):
        return closing(fdb.connect(dsn=str(caminho), user='SYSDBA', charset='UTF8', no_db_triggers=True))

    with conectar(principal) as origem, conectar(arquivo) as destino:
        iniciar_dupla(fdb, origem, ('EST007', 'EST008'), somente_previa)
        try:
            iniciar_dupla(fdb, destino, ('EST007', 'EST008', 'EST698'), somente_previa)
            try:
                with closing(origem.cursor()) as fonte, closing(destino.cursor()) as alvo:
                    resultado = []
                    consumos_previstos = defaultdict(Decimal)
                    for item in selecao:
                        numero = item['venda_origem']
                        substituicoes = item.get('substituicoes', {})
                        try:
                            if permitir_pendencias and substituicoes and item.get('substituicao_aprovada') is not True:
                                raise VendaParaRevisar('substituicao_nao_aprovada', 'Substituicao aguarda aprovacao.')
                            marcada, entrada = ler_origem(fonte, mapa, numero, substituicoes, config)
                            data_venda = entrada['venda']['DTVENDA']
                            if isinstance(data_venda, datetime):
                                data_venda = data_venda.date()
                            if not isinstance(data_venda, date) or data_venda < inicio:
                                raise VendaParaRevisar('venda_fora_da_data_inicial',
                                                       'Venda sem data ou anterior a data inicial configurada.')
                            entrada = completar_substituicoes_auxiliar(alvo, entrada, config)
                            if assinaturas is not None and assinatura_previa(entrada) != assinaturas[numero]:
                                raise VendaParaRevisar('venda_alterada_apos_previa', 'Venda ou substituicao mudou apos a previa.')
                            if somente_previa:
                                numero_auxiliar, plano, _, quantidades, saldos = preparar_no_auxiliar(
                                    alvo, mapa, entrada, marcada, consumos_previstos, parametros=parametros)
                                registro = {'venda_origem': numero, 'situacao': 'apta' if plano is not None else 'ja_integrada',
                                            'marcada_agora': False}
                                if plano is not None:
                                    registro['assinatura'] = assinatura_previa(entrada)
                                    registro['estoque_previsto'] = [
                                        {'produto': codigo, 'antes': str(saldos[codigo]), 'baixa': str(qtde),
                                         'depois': str(saldos[codigo] - qtde)} for codigo, qtde in quantidades.items()]
                                    for codigo, quantidade in quantidades.items():
                                        consumos_previstos[codigo] += quantidade
                                else:
                                    registro['venda_auxiliar'] = numero_auxiliar
                                resultado.append(registro)
                                continue
                            situacao, numero_auxiliar = gravar(alvo, mapa, entrada, somente_confirmar=marcada,
                                                              parametros=parametros)
                        except VendaParaRevisar as pendencia:
                            if not permitir_pendencias:
                                raise
                            resultado.append({'venda_origem': numero, 'situacao': 'pendente_revisao', 'marcada_agora': False,
                                              'motivo': pendencia.motivo, **pendencia.detalhes})
                            continue
                        resultado.append({'venda_origem': numero, 'venda_auxiliar': numero_auxiliar,
                                          'situacao': situacao, 'marcada_agora': not marcada})
                    if somente_previa:
                        return resultado
                    destino.commit()
                    try:
                        for item in resultado:
                            if not item['marcada_agora']:
                                continue
                            # EST007BEFUPD preserves REGIMPORT and resets the temporary REGDISAB flag.
                            chave = (item['venda_origem'],)
                            fonte.execute("""UPDATE EST007 SET REGIMPORT = 'S', REGDISAB = 'S'
                                WHERE EMPRESA = 1 AND VENDACONTADOR = ? AND REGIMPORT = 'N'""", chave)
                            if fonte.rowcount != 1 or fonte.execute("""SELECT TRIM(REGIMPORT), TRIM(REGDISAB)
                                FROM EST007 WHERE EMPRESA = 1 AND VENDACONTADOR = ?""", chave).fetchone() != ('S', 'N'):
                                raise RuntimeError('Marcacao da venda nao confirmada pelo Firebird.')
                        origem.commit()
                    except Exception as erro:
                        raise MarcacaoVendaPendente('Auxiliar confirmado; marcacao da origem nao confirmada.') from erro
                    return resultado
            finally:
                if destino.main_transaction.active:
                    destino.rollback()
        finally:
            if origem.main_transaction.active:
                origem.rollback()
