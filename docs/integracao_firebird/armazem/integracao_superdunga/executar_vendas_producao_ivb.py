"""Coordinate one manual sales order through the restricted document executors."""

from contextlib import ExitStack, closing
from datetime import date, datetime, timedelta, timezone
import hashlib
import logging
from pathlib import Path
import re
import sqlite3
from traceback import walk_tb

from controle_lote_vendas_ivb import ler_json, salvar_json
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import contratos_documentos, executor_documentos
from gerar_previa_cadastros_ivb import codigo_empresa
from planejar_vendas_producao_ivb import planejar_vendas, role_leitura_vendas
from parametros_vendas_ivb import tabela_leitura
from plano_documentos_manual_ivb import dados_para_agente
from plano_cadastros_manual_ivb import assinatura as assinatura_plano


LOG = logging.getLogger('ivb.vendas.manual')


def registrar_falha(pedido, erro, etapa):
    causa = erro.__cause__ if isinstance(erro, RelatorioVendasInterrompido) and erro.__cause__ else erro
    venda = getattr(erro, 'venda', None)
    mensagem = causa.args[0] if causa.args and isinstance(causa.args[0], str) else ''
    motivo = 'mensagem externa omitida'
    local = '-'
    for frame, linha in walk_tb(causa.__traceback__):
        codigo = frame.f_code
        if Path(codigo.co_filename).parent != Path(__file__).parent:
            continue
        local = f'{Path(codigo.co_filename).name}:{linha}:{codigo.co_name}'
        # Only literal application diagnostics, never query parameters or row values.
        if mensagem and mensagem in codigo.co_consts:
            motivo = mensagem
        if codigo.co_name in ('inserir_documento', 'marcar_documento', 'validar_documento'):
            doc = frame.f_locals.get('documento')
            if isinstance(doc, dict) and type(doc.get('origem')) is int:
                venda = doc['origem']
        if codigo.co_name == 'preparar_vendas_aptas' and isinstance(frame.f_locals.get('venda'), dict):
            venda = frame.f_locals['venda'].get('venda_origem')
    if causa.__class__.__module__.startswith('fdb.'):
        linhas = [s.strip(' -\r') for s in mensagem.splitlines()]
        seguros = [s for s in linhas if re.fullmatch(
            r'(?:SQLCODE: -?\d+|(?:no permission for (?:SELECT|UPDATE|INSERT|EXECUTE) access to '
            r'(?:TABLE|VIEW|COLUMN|PROCEDURE|FUNCTION) [\w.$]+)|(?:deadlock|update conflicts with concurrent update|'
            r'lock conflict on no wait transaction|arithmetic exception, numeric overflow, or string truncation))',
            s, re.I)]
        motivo = '; '.join(seguros) or 'Firebird'
    codigos = [n for n in causa.args[1:] if type(n) is int]
    LOG.error('pedido=%s etapa=%s venda=%s erro=%s motivo=%s codigos=%s local=%s',
              pedido, etapa, venda if type(venda) is int else '-', type(causa).__name__, motivo, codigos, local)


class VendasAguardandoConferencia(RuntimeError):
    pass


class RelatorioVendasInterrompido(RuntimeError):
    def __init__(self, relatorio, pendencias):
        super().__init__('Integracao de vendas sem confirmacao completa.')
        self.relatorio = relatorio
        self.pendencias = pendencias


def novo_relatorio_vendas():
    return dict(etapa='coleta', selecionadas=None, aptas=None, vendas_confirmadas_auxiliar=None)


def processar_pedido_vendas(postar, outbox, executar_pedido, *, suporta_retomada_reserva=False, reserva_local=None,
                           cancelar=None):
    """A lost HTTPS response replays the receipt, never the sale writes."""
    if not outbox.is_file():
        cap = {'retomar_reserva': True, 'por_numero': True}
        if reserva_local is not None:
            if isinstance(reserva_local, tuple):
                cap['role_antes_insert'] = reserva_local[0]
            else:
                cap['conflito_no_begin'] = reserva_local
        if cancelar is not None:
            cap['cancelar'] = True
        resposta = (postar('retirar_vendas_v2', cap) if suporta_retomada_reserva or cancelar is not None
                    else postar('retirar_vendas_v2'))
        if 'cancelar' in resposta and cancelar is not None:
            cmd = resposta['cancelar']
            try:
                cancelar(cmd)
                ok = True
            except Exception as erro:
                LOG.warning('cancelamento recusado pedido=%s erro=%s', cmd.get('id'), type(erro).__name__)
                ok = False
            postar('retirar_vendas_v2', {'cancel_ack': cmd['token'], 'ok': ok})
            return False
        pedido = resposta['pedido']
        if pedido is None:
            return False
        campos = {'id', 'fim', 'config', 'trocas'}
        formatos = [campos, campos | {'modo', 'selecionadas'}]
        if suporta_retomada_reserva:
            formatos.append(campos | {'modo', 'selecionadas', 'reserva_de'})
        if set(pedido) not in formatos or not re.fullmatch(
                r'[a-f0-9]{32}', pedido.get('id', '')):
            raise ValueError('Pedido de vendas invalido.')
        try:
            if pedido.get('modo') == 'gravar' and pedido.get('reserva_de') != pedido['id']:
                LOG.info('pedido=%s etapa=inicio', pedido['id'])
            retorno = executar_pedido(pedido)
            resultado = {'situacao': 'concluido', 'integradas': retorno['integradas'],
                         'pendencias': retorno['pendencias']}
            for campo in ('relatorio', 'previa_vendas', 'previa_recebimentos', 'revisar_previa'):
                if campo in retorno:
                    resultado[campo] = retorno[campo]
        except RelatorioVendasInterrompido as erro:
            registrar_falha(pedido['id'], erro, erro.relatorio['etapa'])
            resultado = dict(situacao='conferencia', integradas=0, pendencias=erro.pendencias,
                             relatorio=erro.relatorio)
        except Exception as erro:
            registrar_falha(pedido['id'], erro, 'executor')
            resultado = dict(situacao='conferencia', integradas=0, pendencias=[], relatorio=novo_relatorio_vendas())
        if pedido.get('modo') == 'previa' and resultado['situacao'] == 'conferencia':
            resultado.update(situacao='concluido', revisar_previa='consulta_falhou')
            resultado['relatorio'].update(etapa='somente_leitura', vendas_confirmadas_auxiliar=[])
        recibo = {'id': pedido['id'], 'resultado': resultado}
        if pedido.get('reserva_de') == pedido['id']:
            recibo['tentativa_role'] = 2
        salvar_json(outbox, recibo)
        if pedido.get('modo') == 'gravar':
            LOG.info('pedido=%s etapa=recibo_local situacao=%s integradas=%s', pedido['id'],
                     resultado['situacao'], resultado['integradas'])
    recibo = ler_json(outbox)
    if postar('concluir_vendas', recibo).get('ok') is not True:
        raise RuntimeError('Servidor nao confirmou o recibo de vendas.')
    LOG.info('pedido=%s etapa=recibo_confirmado', recibo['id'])
    outbox.unlink()
    return True


def executor_da_fila_vendas(diario, *, mapa, mapa_vendas, conexoes, empresa=1, origem=1, destino=1,
                           postar_progresso=None):
    def executar_pedido(pedido):
        modo = pedido.get('modo')
        selecionadas = pedido.get('selecionadas')
        if modo not in ('previa', 'gravar') or not isinstance(selecionadas, list):
            raise ValueError('Pedido anterior ao fluxo de aprovacao.')
        if modo == 'previa' and selecionadas:
            raise ValueError('Previa nao aceita gravacao.')
        aprovadas = {}
        if modo == 'gravar':
            for linha in selecionadas:
                if (not isinstance(linha, dict) or set(linha) != {'origem', 'hash'}
                        or type(linha['origem']) is not int or linha['origem'] < 1 or linha['origem'] in aprovadas
                        or not isinstance(linha['hash'], str) or not re.fullmatch(r'[a-f0-9]{64}', linha['hash'])):
                    raise ValueError('Selecao de vendas invalida.')
                aprovadas[linha['origem']] = linha['hash']
            if not 1 <= len(aprovadas) <= 100:
                raise ValueError('Selecao fora do limite.')
        trocas = pedido['trocas']
        if not isinstance(trocas, list) or len(trocas) > 100:
            raise ValueError('Revisao fora do escopo.')
        escolhas = {}
        for troca in trocas:
            if (not isinstance(troca, dict) or set(troca) not in ({'origem', 'produto', 'codigo'},
                                                                {'origem', 'produto', 'codigo', 'quantidades_auxiliares'})
                    or type(troca['origem']) is not int or troca['origem'] < 1
                    or not all(isinstance(troca[k], str) and re.fullmatch(r'[0-9]{6}', troca[k])
                               for k in ('produto', 'codigo'))
                    or troca['produto'] == troca['codigo']):
                raise ValueError('Codigo de substituicao invalido.')
            da_venda = escolhas.setdefault(troca['origem'], {})
            if troca['produto'] in da_venda:
                raise ValueError('Substituicao repetida.')
            da_venda[troca['produto']] = {'codigo': troca['codigo']}
            if 'quantidades_auxiliares' in troca:
                qtd = troca['quantidades_auxiliares']
                if (not isinstance(qtd, dict) or not qtd or len(qtd) > 100 or not all(
                        re.fullmatch(r'[1-9][0-9]{0,8}', item) and isinstance(valor, str)
                        and re.fullmatch(r'[1-9][0-9]{0,8}', valor) for item, valor in qtd.items())):
                    raise ValueError('Quantidade do auxiliar invalida.')
                escolhas[troca['origem']][troca['produto']]['quantidades_auxiliares'] = qtd
        fim = pedido['fim']
        if isinstance(fim, str) and re.fullmatch(r'[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}', fim):
            fim = datetime.fromisoformat(fim)
        else:
            fim = date.fromisoformat(fim)

        def progresso(etapa):
            try:
                postar_progresso('etapa_previa_vendas', {'id': pedido['id'], 'etapa': etapa})
            except (OSError, ValueError):
                # Telemetry must not prevent delivery of the final receipt.
                pass

        reserva = pedido.get('reserva_de')
        if reserva is not None and (modo != 'gravar' or conexoes['auxiliar'].get('vendas_so_ivb') is not True
                or not isinstance(reserva, str) or not re.fullmatch('[a-f0-9]{32}', reserva)
                or not falha_comprovada_no_begin(diario.parent, reserva, role=reserva == pedido['id'])):
            raise VendasAguardandoConferencia('Sem prova local de conflito antes do primeiro INSERT.')
        return integrar_vendas(diario, pedido['id'], fim, config=pedido['config'],
                               mapa=mapa, mapa_vendas=mapa_vendas, conexoes=conexoes, escolhas=escolhas,
                               empresa=empresa, origem=origem, destino=destino, modo=modo, aprovadas=aprovadas,
                               progresso=progresso if modo == 'previa' and postar_progresso is not None else None,
                               reserva_de=reserva)

    return executar_pedido


def integrar_vendas(diario, pedido, fim, *, config, mapa, mapa_vendas, conexoes, escolhas=None,
                    empresa=1, origem=1, destino=1, modo='previa', aprovadas=None, progresso=None, reserva_de=None):
    """Process a trusted manual request with site-installed connection factories."""
    import fdb

    if config.get('IntegraAuto', 'N') != 'N' or set(conexoes) != {'principal', 'auxiliar'}:
        raise ValueError('Somente integracao manual de vendas com os dois bancos configurados.')
    empresa, origem, destino = map(codigo_empresa, (empresa, origem, destino))
    if not isinstance(fim, date) or (fim.date() if isinstance(fim, datetime) else fim) > datetime.now(timezone(timedelta(hours=-3))).date():
        raise ValueError('Data final de vendas invalida.')
    contratos = contratos_documentos(mapa, mapa_vendas)
    executar = {}
    relatorio = novo_relatorio_vendas()
    detalhes = {} if modo == 'previa' else None
    recebimentos = {}
    if modo != 'previa' and (modo != 'gravar' or not aprovadas):
        raise ValueError('Nenhuma venda explicitamente aprovada.')
    progresso = progresso if modo == 'previa' else None
    with ExitStack() as pilha:
        cursores = {}
        for lado in ('principal', 'auxiliar'):
            if progresso:
                progresso('conexao_' + lado)
            c = conexoes[lado]
            usuario = c['usuario_leitura'].strip().upper()
            if usuario in ('SYSDBA', 'RDB$ADMIN', c['usuario_escrita'].strip().upper()):
                raise ValueError('A coleta exige conta de leitura exclusiva.')
            con = pilha.enter_context(closing(c['leitura']()))
            tp = bytes((fdb.isc_tpb_version3, fdb.isc_tpb_read, fdb.isc_tpb_concurrency, fdb.isc_tpb_nowait))
            con.begin(tpb=tp)
            pilha.callback(con.rollback)
            cur = pilha.enter_context(closing(con.cursor()))
            atual = cur.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
            if tuple(v.strip().upper() for v in atual) != (usuario, role_leitura_vendas(empresa)):
                raise ValueError('Conta ou role de leitura inesperada.')
            if identidade(cur, lado, c['caminho']) != c['identidade']:
                raise ValueError('Identidade Firebird divergente na leitura de vendas.')
            cursores[lado] = cur
            executar[lado] = executor_documentos(c['escrita'], lado, usuario=c['usuario_escrita'],
                                                  caminho=c['caminho'], identidade_esperada=c['identidade'],
                                                  contratos=contratos, empresa=empresa, origem=origem, destino=destino,
                                                  auxiliar_exclusivo_ivb=conexoes['auxiliar'].get('vendas_so_ivb') is True)
        venda_atual = None

        def acompanhar(numero):
            nonlocal venda_atual
            venda_atual = numero

        try:
            if reserva_de is not None:
                ids = sorted(aprovadas)
                tabela = tabela_leitura('EST007', empresa)
                binds = ','.join('?' for _ in ids)
                flags = cursores['principal'].execute(
                    f'SELECT VENDACONTADOR, TRIM(REGIMPORT), TRIM(REGDISAB) FROM {tabela} WHERE EMPRESA=? '
                    f'AND VENDACONTADOR IN ({binds})', (origem, *ids)).fetchall()
                presente = cursores['auxiliar'].execute(
                    f"SELECT FIRST 1 1 FROM {tabela} WHERE EMPRESA=? AND TIPOGERADO='IMP' AND "
                    f'(DOCORIGEMGERADO IN ({binds}) OR NUMDOC IN ({binds}) OR NUMDOC IN ({binds}))',
                    (destino, *ids, *map(str, ids), *('I'+str(i) for i in ids))).fetchone()
                if sorted(flags) != [(i, 'N', 'N') for i in ids] or presente is not None:
                    raise VendasAguardandoConferencia('Existe venda integrada, marcada ou ausente do principal.')
            plano = planejar_vendas(cursores['principal'], cursores['auxiliar'], mapa_vendas,
                                    contratos, fim, config=config, escolhas=escolhas,
                                    empresa=empresa, origem_firebird=origem, destino=destino,
                                    relatorio=relatorio, selecionadas=aprovadas if modo == 'gravar' else None,
                                    detalhes=detalhes, recebimentos=recebimentos, progresso=progresso,
                                    ao_analisar=acompanhar)
        except Exception as erro:
            falha = RelatorioVendasInterrompido(relatorio, [])
            falha.venda = venda_atual
            raise falha from erro
    if progresso:
        progresso('relatorio')
    relatorio.update(etapa='preparacao_gravacao', aptas=len(plano['documentos']))
    por_venda = {g['origem']: g for g in recebimentos.values() if g['motivo'] is None}
    hashes = {doc['origem']: hashlib.sha256(serializar({
        'plano': assinatura_plano(doc), 'recebimento': por_venda[doc['origem']],
    }).encode()).hexdigest() for doc in plano['documentos']}
    if modo == 'previa':
        previa = [dict(origem=numero, hash=hashes.get(numero),
                       itens=[{k: v for k, v in item.items() if v is not None and v is not False}
                              for item in detalhe['itens']],
                       **({'data_venda': detalhe['data_venda']} if 'data_venda' in detalhe else {}))
                  for numero, detalhe in detalhes.items()]
        saida = dict(integradas=0, pendencias=plano['pendentes'], previa_vendas=previa, relatorio=relatorio,
                     previa_recebimentos=list(recebimentos.values()))
        if len(serializar(saida).encode()) > 175_000:
            # Return a small receipt rather than getting stuck on an oversized report.
            relatorio.update(aptas=None, etapa='somente_leitura', vendas_confirmadas_auxiliar=[])
            return dict(integradas=0, pendencias=[], revisar_previa='intervalo_extenso', relatorio=relatorio)
        relatorio.update(etapa='somente_leitura', vendas_confirmadas_auxiliar=[])
        return saida
    if hashes != aprovadas:
        relatorio.update(etapa='somente_leitura', vendas_confirmadas_auxiliar=[])
        return dict(integradas=0, pendencias=plano['pendentes'], revisar_previa='dados_alterados', relatorio=relatorio)
    try:
        resultado = executar_vendas_manual(diario, pedido, plano, executar['auxiliar'], executar['principal'],
                                           empresa=empresa, relatorio=relatorio, reserva_de=reserva_de)
    except Exception as erro:
        raise RelatorioVendasInterrompido(relatorio, plano['pendentes']) from erro
    return {**resultado, 'pendencias': plano['pendentes'], 'relatorio': relatorio}


def falha_comprovada_no_begin(pasta, pedido, *, role=False):
    eventos = []
    prefixo = 'pedido=' + pedido + ' '
    for sufixo in ('.3', '.2', '.1', ''):
        arquivo = pasta / ('vendas-diagnostico.log' + sufixo)
        if not arquivo.is_file():
            continue
        with arquivo.open(encoding='utf-8') as linhas:
            for linha in linhas:
                if prefixo in linha:
                    eventos.append(linha.partition(prefixo)[2].strip())
    erro_role = (r'etapa=gravacao_auxiliar venda=- erro=ValueError motivo=Conta ou role fora do escopo\. '
                 r'codigos=\[\] local=gravar_documentos_producao_ivb\.py:\d+:executar')
    return (sum(e == 'etapa=inicio' for e in eventos) == 1
            and sum(e.startswith('etapa=gravacao_auxiliar aptas=') for e in eventos) == 1
            and sum(' erro=' in e for e in eventos) == 1
            and any(re.fullmatch(erro_role if role else r'etapa=gravacao_auxiliar venda=- erro=DatabaseError motivo=SQLCODE: -901; '
                                 r'lock conflict on no wait transaction codigos=\[-901, 335544345\] '
                                 r'local=gravar_documentos_producao_ivb\.py:\d+:iniciar_reserva', e) for e in eventos)
            and not any(e.startswith('etapa=marcacao_principal') for e in eventos)
            and eventos[-2:] == ['etapa=recibo_local situacao=conferencia integradas=0', 'etapa=recibo_confirmado'])


def conferir_reserva_local(diario):
    if not diario.is_file():
        return None
    with closing(sqlite3.connect(diario.resolve().as_uri() + '?mode=ro', uri=True)) as con:
        if not con.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='vendas_manuais'").fetchone():
            return None
        linhas = con.execute("SELECT pedido FROM vendas_manuais WHERE etapa='aplicando' LIMIT 2").fetchall()
    if len(linhas) == 1 and re.fullmatch('[a-f0-9]{32}', linhas[0][0]) and falha_comprovada_no_begin(diario.parent, linhas[0][0], role=True):
        return (linhas[0][0], 'role')
    if len(linhas) == 1 and re.fullmatch('[a-f0-9]{32}', linhas[0][0]) and falha_comprovada_no_begin(diario.parent, linhas[0][0]):
        return linhas[0][0]
    return None


def arquivar_cancelamento(diario, cmd, conferir_bancos):
    """Serialize reconciliation with writers; keep original journal entries as tombstones."""
    ids = cmd['vendas']
    if (not diario.is_file() or not re.fullmatch('[a-f0-9]{32}', cmd['id'])
            or not 1 <= len(ids) <= 100 or any(type(i) is not int or i <= 0 for i in ids)
            or len(ids) != len(set(ids)) or cmd['id'] not in cmd['permitidos']):
        raise ValueError('Escopo do cancelamento invalido.')
    with closing(sqlite3.connect(diario.resolve().as_uri() + '?mode=rw', uri=True, isolation_level=None)) as con:
        con.execute('BEGIN IMMEDIATE')
        con.execute('CREATE TABLE IF NOT EXISTS vendas_canceladas (pedido TEXT PRIMARY KEY, assinatura TEXT, '
                    'etapa TEXT, quantidade INTEGER, solicitacao TEXT NOT NULL)')
        abertas = con.execute("SELECT pedido,assinatura,etapa,quantidade FROM vendas_manuais "
                              "WHERE etapa <> 'concluido' OR pedido=?", (cmd['id'],)).fetchall()
        for pedido, _, etapa, qtd in abertas:
            if (pedido not in cmd['permitidos'] or etapa != 'aplicando' or qtd != len(ids)
                    or not (falha_comprovada_no_begin(diario.parent, pedido, role=True)
                            or falha_comprovada_no_begin(diario.parent, pedido))):
                raise ValueError('Diario sem prova de falha antes da gravacao.')
        conferir_bancos(ids)
        for row in abertas:
            con.execute('INSERT INTO vendas_canceladas VALUES (?,?,?,?,?)', (*row, cmd['id']))
            con.execute('DELETE FROM vendas_manuais WHERE pedido=?', (row[0],))
        con.execute('INSERT OR IGNORE INTO vendas_canceladas VALUES (?,NULL,NULL,?,?)',
                    (cmd['id'], len(ids), cmd['id']))
        con.commit()


def executar_vendas_manual(diario, pedido, plano, aplicar_auxiliar, marcar_principal, *, empresa=1, relatorio=None,
                           reserva_de=None):
    empresa = codigo_empresa(empresa)
    if (not isinstance(pedido, str) or not re.fullmatch(r'[a-f0-9]{32}', pedido)
            or plano.get('fase') != 'vendas_aptas' or plano.get('empresa') != empresa):
        raise ValueError('Pedido de vendas fora do escopo.')
    documentos = plano['documentos']
    if not isinstance(documentos, list) or len(documentos) > 100:
        raise ValueError('O executor aceita ate 100 vendas por pedido.')
    dados = dados_para_agente(plano, empresa=empresa)
    assinatura = hashlib.sha256(dados).hexdigest()
    relatorio = {} if relatorio is None else relatorio
    vendas = [doc['origem'] for doc in documentos]
    base = {'empresa': empresa, 'fase': 'vendas_aptas'}
    with closing(sqlite3.connect(diario, isolation_level=None, timeout=5)) as con:
        con.execute('PRAGMA synchronous = FULL')
        con.execute("""CREATE TABLE IF NOT EXISTS vendas_manuais (
            pedido TEXT PRIMARY KEY, assinatura TEXT NOT NULL, etapa TEXT NOT NULL,
            quantidade INTEGER NOT NULL
        )""")
        con.execute("""CREATE UNIQUE INDEX IF NOT EXISTS uma_execucao_vendas
                       ON vendas_manuais ((1)) WHERE etapa <> 'concluido'""")
        con.execute('BEGIN IMMEDIATE')
        if (con.execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='vendas_canceladas'").fetchone()
                and con.execute('SELECT 1 FROM vendas_canceladas WHERE pedido IN (?,?)', (pedido, reserva_de)).fetchone()):
            raise VendasAguardandoConferencia('Envio cancelado; recibo preservado.')
        if (con.execute("SELECT 1 FROM sqlite_master WHERE name='retomadas_reserva' AND type='table'").fetchone()
                and con.execute('SELECT 1 FROM retomadas_reserva WHERE novo=?', (pedido,)).fetchone()):
            raise VendasAguardandoConferencia('Retomada de reserva ja utilizada.')
        chave = reserva_de if reserva_de is not None else pedido
        anterior = con.execute('SELECT assinatura, etapa, quantidade FROM vendas_manuais WHERE pedido=?',
                               (chave,)).fetchone()
        if reserva_de is not None:
            if (anterior != (assinatura, 'aplicando', len(documentos)) or not documentos
                    or (chave != pedido and con.execute('SELECT 1 FROM vendas_manuais WHERE pedido=?', (pedido,)).fetchone())):
                raise VendasAguardandoConferencia('Diario ou plano divergente na retomada de reserva.')
            con.execute('CREATE TABLE IF NOT EXISTS retomadas_reserva (anterior TEXT PRIMARY KEY, novo TEXT UNIQUE NOT NULL)')
            # A crash after this point must not open another write attempt.
            con.execute('INSERT INTO retomadas_reserva VALUES (?, ?)', (chave, pedido))
        elif anterior:
            if anterior == (assinatura, 'auxiliar_confirmado', len(documentos)):
                relatorio.update(etapa='marcacao_principal', vendas_confirmadas_auxiliar=vendas)
            if anterior != (assinatura, 'concluido', len(documentos)):
                raise VendasAguardandoConferencia('Pedido alterado ou sem confirmacao nos dois bancos.')
            relatorio.update(etapa='concluido', vendas_confirmadas_auxiliar=vendas)
            return {'integradas': anterior[2], 'repetido': True}
        else:
            try:
                con.execute('INSERT INTO vendas_manuais VALUES (?, ?, ?, ?)',
                            (pedido, assinatura, 'aplicando' if documentos else 'concluido', len(documentos)))
            except sqlite3.IntegrityError as erro:
                raise VendasAguardandoConferencia('Ha uma execucao em andamento ou aguardando conferencia.') from erro
        con.commit()
        if documentos:
            relatorio['etapa'] = 'gravacao_auxiliar'
            LOG.info('pedido=%s etapa=gravacao_auxiliar aptas=%d', pedido, len(documentos))
            prova = aplicar_auxiliar({**base, 'lado': 'auxiliar'}, dados)
            if prova != assinatura:
                raise VendasAguardandoConferencia('Gravacao no auxiliar sem comprovante valido.')
            relatorio.update(etapa='marcacao_principal', vendas_confirmadas_auxiliar=vendas)
            con.execute("UPDATE vendas_manuais SET etapa='auxiliar_confirmado' WHERE pedido=?", (chave,))
            LOG.info('pedido=%s etapa=marcacao_principal confirmadas_auxiliar=%d', pedido, len(documentos))
            prova_origem = marcar_principal({**base, 'lado': 'principal', 'prova_auxiliar': prova}, dados)
            if prova_origem != assinatura:
                raise VendasAguardandoConferencia('Marcacao no principal sem comprovante valido.')
            con.execute("UPDATE vendas_manuais SET etapa='concluido' WHERE pedido=?", (chave,))
    relatorio.update(etapa='concluido', vendas_confirmadas_auxiliar=vendas)
    return {'integradas': len(documentos), 'repetido': False}
