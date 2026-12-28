"""Independent catalog-only HTTPS worker. Run one per side and company."""
import hashlib
import json
import logging
import os
import socket
import sys
import tempfile
import time
from contextlib import closing, ExitStack
from datetime import datetime
from http.client import IncompleteRead, RemoteDisconnected
from pathlib import Path
from urllib.error import HTTPError, URLError

from agente_producao_ivb import transporte
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import DivergenciaCadastro
from gravar_cadastros_producao_ivb import contratos_config, executor_cadastros, identidade, nome, role_cadastro, view
from plano_cadastros_manual_ivb import preparar, dados_para_agente, assinatura
from plano_cadastros_manual_ivb import selecionar
from coletar_carga_ivb import colunas_origem, linhas
from montar_carga_ivb import registro
from gravar_cadastros_producao_ivb import CONTROLES_AUTOMATICOS, _normalizar, _validar


MAX_POST = 750 * 1024
MAX_PLANO = 6 * 1024 * 1024
MAX_REGISTROS = 200


def conferir_bancos(principal, auxiliar, plano, specs, contrato, origem, destino, registrar, prefixo=''):
    """Compare base tables with each other and with the approved block."""
    primeira = None
    for op in plano:
        tabela, valores, campos = _validar(contrato, op, destino)
        if tabela == 'BNC014':
            continue  # No principal marking for this table.
        chave = op['chave']
        chaves, colunas = contrato[tabela]
        filtro = ' AND '.join(f'{nome(c)} = ?' for c in chaves)
        spec = specs[tabela]
        fontes = colunas_origem(spec, *chaves, 'REGSTAMP', 'REGIMPORT')
        fonte = nome(prefixo + nome(tabela))
        a = linhas(principal, fonte, fontes, filtro, (origem, *valores[1:]))
        sincronizadas = tuple(c for c in colunas if c not in CONTROLES_AUTOMATICOS)
        b = linhas(auxiliar, fonte, sincronizadas, filtro, valores)
        if len(a) != 1 or len(b) != 1:
            erros = [('CHAVE', 'quantidade principal=%d auxiliar=%d' % (len(a), len(b)))]
        else:
            atual = a[0]
            mudou = (atual['REGSTAMP'] != datetime.fromisoformat(op['regstamp_origem'])
                     and atual['REGIMPORT'] == 'N')
            if mudou:
                # The conditional UPDATE also guards against a concurrent edit.
                registrar(tabela, chave, 'REGSTAMP', 'versao pendente')
            esperado = registro(spec, atual, {'EMPRESA': destino})['campos']
            enviado = {**campos, **chave}
            erros = []
            for c in sincronizadas:
                valor = _normalizar(enviado[c])
                if not mudou and _normalizar(esperado[c]) != valor:
                    erros.append((c, 'principal diferente do plano'))
                if _normalizar(b[0][c]) != valor:
                    erros.append((c, 'auxiliar diferente do plano'))
        for campo, motivo in erros:
            registrar(tabela, chave, campo, motivo)
            primeira = primeira or (tabela, chave, campo)
    if primeira:
        tabela, chave, campo = primeira
        raise DivergenciaCadastro(tabela, campo, 'entre bancos')


def _revalidar_auxiliar(ler, renovar, registrar, bloqueadas=None):
    # Repeat the read before isolating rows. Never retry a write.
    for tentativa in range(2):
        eventos = []
        try:
            ler(lambda *evento: eventos.append(evento))
        except DivergenciaCadastro:
            if not tentativa and eventos and (bloqueadas is not None or all(
                    e[3] in ('auxiliar diferente do plano', 'versao pendente') for e in eventos)):
                logging.warning('Divergencia no auxiliar; repetindo leitura em novas transacoes')
                renovar()
                continue
            for evento in eventos:
                registrar(*evento)
            if bloqueadas is not None and eventos:
                bloqueadas.update((t, serializar(k)) for t, k, _, _ in eventos)
                return
            raise
        for evento in eventos:
            registrar(*evento)
            if bloqueadas is not None:
                bloqueadas.add((evento[0], serializar(evento[1])))
        return


def validar_marcacao(fdb, env, estado, lote, plano, mapa, cfg, contrato, empresa, bloqueadas=None):
    origem, destino = int(cfg['EmpOrigem']), int(cfg['EmpDestino'])
    prefixo_view = ''
    cfg_ro = None
    if empresa == 1 or os.environ.get('IVB_CAD_CONF_V1') == 'S':
        arquivo = Path(os.environ['ProgramData']) / f'SuperDungaIVBCadastrosE{empresa}Principal-Secrets' / 'conferencia-v1.dpapi'
        if not arquivo.is_file():
            raise ValueError('Leitura de conferencia nao configurada.')
        cfg_ro = json.loads(dpapi(arquivo.read_bytes(), False))
        prefixo_view = f'SD_IVB_CONF_E{empresa}_'
        if empresa != 1:
            for lado, codigo in (('principal', origem), ('auxiliar', destino)):
                if cfg_ro[lado]['CODIGO'] != codigo:
                    raise ValueError('Conferencia de outra empresa Firebird.')
    def registrar(tabela, chave, campo, motivo):
        evento = dict(lote=lote, empresa=empresa, tabela=tabela, chave=chave,
                      campo=campo, motivo=motivo, data=datetime.now().isoformat())
        with (estado / f'divergencias-E{empresa}.jsonl').open('a', encoding='utf-8') as arquivo:
            arquivo.write(json.dumps(evento, default=str) + '\n')

    with ExitStack() as stack:
        conexoes = []
        tpb = bytes((fdb.isc_tpb_version3, fdb.isc_tpb_read, fdb.isc_tpb_concurrency, fdb.isc_tpb_nowait))
        def abrir(lado):
            prefixo = 'CONF_' + lado.upper() + '_'
            def parametro(k):
                try:
                    return cfg_ro[lado][k] if cfg_ro is not None else env(prefixo + k)
                except KeyError:
                    raise ValueError('Leitura de conferencia nao configurada.') from None
            usuario = parametro('USUARIO').strip().upper()
            if not usuario or usuario in ('SYSDBA', 'RDB$ADMIN'):
                raise ValueError('Conta de leitura invalida.')
            con = stack.enter_context(closing(fdb.connect(
                dsn=env('DSN') if lado == 'principal' else parametro('DSN'),
                user=usuario, password=parametro('SENHA'), charset='UTF8')))
            con.begin(tpb=tpb)
            conexoes.append(con)
            stack.callback(con.rollback)
            cur = stack.enter_context(closing(con.cursor()))
            caminho, banco = ((env('CAMINHO'), env('IDENTIDADE')) if lado == 'principal'
                              else (parametro('CAMINHO'), parametro('IDENTIDADE')))
            if identidade(cur, lado, caminho) != banco:
                raise ValueError('Identidade do Firebird nao corresponde ao plano.')
            return cur
        principal, auxiliar = abrir('principal'), abrir('auxiliar')
        if plano is None:
            # Fail before publishing a plan if SELECT grants are missing.
            for spec, chaves, marcar in selecionar(mapa, cfg):
                if not marcar:
                    continue
                tabela = nome(spec['tabela'])
                fontes = colunas_origem(spec, *chaves, 'REGSTAMP', 'REGIMPORT')
                campos = [c for c in contrato[tabela][1] if c not in CONTROLES_AUTOMATICOS]
                for cur, cols in ((principal, fontes), (auxiliar, campos)):
                    cur.execute(f'SELECT {", ".join(cols)} FROM {prefixo_view}{tabela} WHERE 1=0').fetchall()
            return
        specs = {s['tabela']: s for s, _, _ in selecionar(mapa, cfg)}
        def ler(log):
            conferir_bancos(principal, auxiliar, plano, specs, contrato, origem, destino, log, prefixo_view)
        def renovar():
            nonlocal principal, auxiliar
            for con in conexoes:
                con.rollback()
            time.sleep(2)
            for con in conexoes:
                con.begin(tpb=tpb)
            principal, auxiliar = [stack.enter_context(closing(con.cursor())) for con in conexoes]
        _revalidar_auxiliar(ler, renovar, registrar, bloqueadas)


def planos_cadastros(plano, empresa):
    ops = plano['operacoes']
    if assinatura(ops) != plano['hash_operacoes']:
        raise ValueError('Assinatura divergente.')
    paginas = []
    inicio, tamanho = 0, 2
    for i, op in enumerate(ops):
        n = len(serializar(op).encode())
        if n + 2 > MAX_PLANO:
            raise ValueError('Cadastro individual excede 6 MiB.')
        if i - inicio >= MAX_REGISTROS or tamanho + n + int(i > inicio) > MAX_PLANO:
            paginas.append(ops[inicio:i])
            inicio, tamanho = i, 2
        tamanho += n + int(i > inicio)
    paginas.append(ops[inicio:])
    return [dados_para_agente(dict(plano, operacoes=pagina, hash_operacoes=assinatura(pagina)),
                              empresa=empresa).decode() for pagina in paginas]


def diagnostico_cadastro(etapa, exc):
    # Never pass raw SQL, credentials or field contents to the dashboard.
    import re
    motivo = type(exc).__name__
    if isinstance(exc, DivergenciaCadastro):
        motivo = 'Divergencia ' + exc.fase
    if isinstance(exc, ValueError):
        texto = str(exc)
        if texto in ('Cadastro individual excede 6 MiB.', 'Assinatura divergente.',
                     'Leitura de conferencia nao configurada.',
                     'Identidade da origem divergente.', 'Conta de leitura invalida.',
                     'Codigos Firebird fora do perfil instalado.', 'Cadastros desabilitados.',
                     'Conta ou role ativa nao corresponde ao executor.',
                     'Identidade do Firebird nao corresponde ao plano.',
                     'Servidor sem suporte a blocos.'):
            motivo = texto
        elif 'REGSTAMP de origem invalido' in texto:
            motivo = 'REGSTAMP invalido'
        elif 'Tipo de cadastro nao suportado' in texto:
            motivo = 'Tipo de campo nao suportado'
    local = exc.__traceback__
    while local and local.tb_next:
        local = local.tb_next
    detalhe = ''
    if local:
        dados = local.tb_frame.f_locals
        for campo in ('tabela', 'campo'):
            v = dados.get(campo)
            if isinstance(v, str) and re.fullmatch('[A-Z][A-Z0-9_]{1,30}', v):
                detalhe += ' ' + v
        chave = dados.get('chave')
        if isinstance(chave, dict):
            for k, v in chave.items():
                if k != 'EMPRESA' and re.fullmatch('[0-9]{1,15}', str(v)):
                    detalhe += ' codigo ' + str(v)
        detalhe += ' linha ' + str(local.tb_lineno)
    return (etapa + ': ' + motivo + detalhe)[:160]


def mensagens_confirmacao(recibo):
    if 'paginas' in recibo:
        paginas = recibo['paginas']
        for i, pagina in enumerate(paginas, 1):
            yield from mensagens_confirmacao(dict(id=recibo['id'], etapa='preparar', ok=True,
                                                   bloco=i, blocos=len(paginas), total=recibo['total'], plano=pagina))
        return
    plano = recibo.get('plano')
    if plano is not None and len(plano.encode()) > MAX_PLANO:
        raise ValueError('Plano acima do limite do lote.')
    if len(serializar(recibo).encode()) <= MAX_POST:
        yield recibo
        return
    if recibo.get('etapa') != 'preparar' or recibo.get('ok') is not True or not plano:
        raise ValueError('Recibo fora do limite.')
    # Keep the original JSON text and its hash intact, including Unicode.
    pedacos = []
    def dividir(s):
        if len(serializar(s)) <= MAX_POST - 1024:
            pedacos.append(s)
        else:
            meio = len(s) // 2
            dividir(s[:meio])
            dividir(s[meio:])
    dividir(plano)
    raw = plano.encode()
    meta = dict(id=recibo['id'], etapa='preparar', ok=True, hash=hashlib.sha256(raw).hexdigest(),
                bytes=len(raw), partes=len(pedacos))
    if 'bloco' in recibo:
        meta.update({k: recibo[k] for k in ('bloco', 'blocos', 'total')})
    for indice, s in enumerate(pedacos):
        yield dict(meta, envio='parte_v1', indice=indice, trecho=s)
    yield dict(meta, envio='concluir_v1')


class ConfirmacaoSuspensa(RuntimeError):
    pass


def confirmar_com_limite(postar, recibo, esperar=time.sleep, inicio=0, confirmado=None):
    for pos, msg in enumerate(mensagens_confirmacao(recibo)):
        if pos < inicio:
            continue
        if len(serializar(msg).encode()) > MAX_POST:
            raise ValueError('POST acima do limite.')
        for tentativa in range(4):
            try:
                resp = postar('confirmar', msg)
                if not isinstance(resp, dict) or resp.get('ok') is not True:
                    raise ValueError('Sem confirmacao JSON.')
                if msg.get('envio') == 'parte_v1' and (type(resp.get('indice')) is not int or
                                                        resp['indice'] != msg['indice']):
                    raise ValueError('Sem confirmacao da parte.')
                break
            except Exception as exc:
                if isinstance(exc, HTTPError):
                    codigo = 'HTTP %d' % exc.code
                    temporario = exc.code in (500, 502, 503, 504)
                    exc.close()
                else:
                    motivo = exc.reason if isinstance(exc, URLError) else exc
                    codigo = type(motivo).__name__
                    temporario = (isinstance(motivo, (TimeoutError, ConnectionError, IncompleteRead, RemoteDisconnected))
                                  or isinstance(motivo, socket.gaierror) and motivo.errno == socket.EAI_AGAIN)
                if not temporario or tentativa == 3:
                    raise ConfirmacaoSuspensa('%s; tentativa %d; parte %s' %
                                              (codigo, tentativa + 1, msg.get('indice', 'final'))) from None
                esperar(5 * 2**tentativa)
        if confirmado:
            confirmado(pos + 1)


def dpapi(dados, proteger, *, maquina=False):
    # Receipts remain user-scoped. Machine scope is for the ACL-restricted service secrets only.
    import ctypes as c
    from ctypes import wintypes as w
    class Blob(c.Structure):
        _fields_ = [('cbData', w.DWORD), ('pbData', c.c_void_p)]
    buf = c.create_string_buffer(dados)
    entrada, saida = Blob(len(dados), c.cast(buf,c.c_void_p)), Blob()
    dll = c.WinDLL('crypt32', use_last_error=True)
    fn = dll.CryptProtectData if proteger else dll.CryptUnprotectData
    fn.argtypes = [c.POINTER(Blob), c.c_void_p, c.c_void_p, c.c_void_p, c.c_void_p, w.DWORD, c.POINTER(Blob)]
    if not fn(c.byref(entrada), None, None, None, None, 5 if maquina and proteger else 1, c.byref(saida)):
        raise c.WinError(c.get_last_error())
    try:
        return c.string_at(saida.pbData, saida.cbData)
    finally:
        c.windll.kernel32.LocalFree(c.c_void_p(saida.pbData))


def salvar_recibo(arquivo, recibo, pos):
    blob = dpapi(serializar({'recibo':recibo, 'pos':pos}).encode(), True)
    with tempfile.NamedTemporaryFile(dir=arquivo.parent, delete=False) as t:
        try:
            t.write(blob)
            t.flush()
            os.fsync(t.fileno())
            t.close()
            os.replace(t.name, arquivo)
        finally:
            t.close()
            if os.path.exists(t.name):
                os.unlink(t.name)


def entregar_recibo(postar, arquivo, recibo=None):
    if recibo is None:
        diario = json.loads(dpapi(arquivo.read_bytes(), False))
        recibo, pos = diario['recibo'], diario['pos']
    else:
        if arquivo.exists():
            raise RuntimeError('Ja existe uma confirmacao pendente.')
        pos = 0
        salvar_recibo(arquivo, recibo, pos)
    confirmar_com_limite(postar, recibo, inicio=pos, confirmado=lambda n: salvar_recibo(arquivo, recibo, n))
    arquivo.unlink()


def conferir_previa(ops, esperados):
    def chave(t, ks, stamp):
        return t, tuple(sorted((k, str(v).rstrip()) for k, v in ks.items() if k != 'EMPRESA')), stamp
    atuais = sorted(chave(o['tabela'], o['chave'], o['regstamp_origem']) for o in ops)
    if atuais != sorted(chave(*r) for r in esperados):
        raise ValueError('Previa desatualizada; gere outra previa.')


def main():
    import fdb
    env = lambda k: os.environ['IVB_CAD_' + k]
    empresa, lado = int(env('EMPRESA')), env('LADO')
    if empresa < 1 or lado not in ('principal', 'auxiliar'):
        raise ValueError('Empresa ou lado invalido.')
    if empresa != 1:
        from urllib.parse import urlsplit
        from gerar_previa_cadastros_ivb import codigo_empresa
        origem, destino = (codigo_empresa(env(k)) for k in ('ORIGEM', 'DESTINO'))
        partes = urlsplit(env('URL'))
        if (partes.hostname not in ('www.superdunga.com.br', 'superdunga.com.br')
                or partes.port not in (None, 443)
                or partes.path != '/modulos/fechamentodecaixa/ivb_cadastros_executor.php'):
            raise ValueError('Endpoint de cadastros fora do SuperDunga.')
        fdb.load_api(str(Path(env('FBCLIENT')).resolve(strict=True)))
    usuario, caminho, banco_id = env('USUARIO'), env('CAMINHO'), env('IDENTIDADE')
    def conectar(leitura=False):
        return fdb.connect(dsn=env('DSN'), user=env('USUARIO_LEITURA') if leitura else usuario,
                           password=env('SENHA_LEITURA') if leitura else env('SENHA'),
                           role=None if leitura else role_cadastro(lado, empresa), charset='UTF8')

    url = env('URL')
    if not url.endswith('/ivb_cadastros_executor.php'):
        raise ValueError('Use o endpoint exclusivo de cadastros.')
    postar = transporte(url, env('TOKEN'), empresa=empresa, limite=16*1024*1024)
    if empresa != 1:
        esperado = dict(ok=True, empresa=empresa, lado=lado, fila_consultada=False)
        if postar('conferir_cadastros') != esperado:
            raise ValueError('Canal HTTPS fora do escopo instalado.')
        for leitura in ((True, False) if lado == 'principal' else (False,)):
            with closing(conectar(leitura)) as con:
                con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
                try:
                    cur = con.cursor()
                    atual = cur.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
                    esperados = (env('USUARIO_LEITURA').upper(), 'NONE') if leitura else (usuario.upper(), role_cadastro(lado, empresa))
                    if tuple(v.strip().upper() for v in atual) != esperados or identidade(cur, lado, caminho) != banco_id:
                        raise ValueError('Banco, usuario ou role de cadastros divergente.')
                    codigo = origem if lado == 'principal' else destino
                    if cur.execute(f'SELECT EMPRESA FROM SD_IVB_VR_E{empresa}_EMPRESA').fetchall() != [(codigo,)]:
                        raise ValueError('Codigo de empresa Firebird nao confirmado.')
                    for tabela in filter(None, env('TABELAS').split(',')):
                        tabela = nome(tabela)
                        relacao = f'SD_IVB_L_E{empresa}_{tabela}' if leitura else view(lado, tabela, empresa)
                        cur.execute(f'SELECT EMPRESA FROM {relacao} WHERE 1=0').fetchall()
                finally:
                    con.rollback()
        if lado == 'principal' and os.environ.get('IVB_CAD_CONF_V1') == 'S':
            from conferencia_instalacao_ivb import validar
            arquivo = Path(os.environ['ProgramData']) / f'SuperDungaIVBCadastrosE{empresa}Principal-Secrets' / 'conferencia-v1.dpapi'
            dados = json.loads(dpapi(arquivo.read_bytes(), False))
            if (dados['principal']['DSN'], dados['principal']['CAMINHO'], dados['principal']['IDENTIDADE']) != (
                    env('DSN'), caminho, banco_id):
                raise ValueError('Principal de conferencia inesperado.')
            for chave, codigo in (('principal', origem), ('auxiliar', destino)):
                if dados[chave]['CODIGO'] != codigo or set(dados[chave]['COLUNAS']) != set(env('TABELAS').split(',')):
                    raise ValueError('Escopo de conferencia divergente.')
            validar(fdb, empresa, dados)
        if sys.argv[1:] == ['--conferir']:
            print(json.dumps(esperado))
            return
    if sys.argv[1:]:
        raise ValueError('Argumentos de cadastros invalidos.')
    estado = Path(os.environ.get('IVB_CAD_ESTADO') or os.environ['LOCALAPPDATA']) / 'SuperDunga-IVB-Cadastros'
    estado.mkdir(parents=True, exist_ok=True)
    trava = estado / ('confirmacao-E%d-%s.bloqueada' % (empresa, lado))
    if trava.exists():
        raise SystemExit('Confirmacao suspensa. Consulte ' + str(trava))
    mapa = json.loads(Path(env('MAPA')).read_text(encoding='utf-8-sig'))
    pendente = estado / ('recibo-E%d-%s.dpapi' % (empresa, lado))
    def confirmar(r=None):
        try:
            entregar_recibo(postar, pendente, r)
        except Exception as exc:
            motivo = str(exc) if isinstance(exc, ConfirmacaoSuspensa) else type(exc).__name__
            alerta = 'Lote %s | %s | %s' % ((r or {}).get('id','no diario'), (r or {}).get('etapa','retomada'), motivo)
            logging.error('Confirmacao suspensa: %s', alerta)
            try:
                trava.write_text(alerta, encoding='utf-8')
                # A separate, single metadata-only notice. Never retry the failed POST here.
                if r and isinstance(exc, ConfirmacaoSuspensa) and not motivo.startswith(
                        ('HTTP 3', 'HTTP 401', 'HTTP 403', 'SSL')):
                    try:
                        postar('confirmar', dict(id=r['id'], etapa=r['etapa'], aviso=motivo))
                    except Exception:
                        pass  # The local alert remains authoritative when the channel is unavailable.
            finally:
                raise SystemExit('Confirmacao suspensa; conferir historico antes de retomar.')
    if pendente.exists():
        confirmar()
    while True:
        try:
            p = postar('retirar')['pedido']
            if p:
                etapa = p['etapa']
                r = {'id': p['id'], 'etapa': etapa}
                try:
                    if p['empresa'] != empresa or etapa not in (('preparar','marcar') if lado=='principal' else ('aplicar',)):
                        raise ValueError('Pedido fora do escopo.')
                    ctx = p['contexto']
                    cfg = ctx['config']
                    if empresa != 1 and (codigo_empresa(cfg['EmpOrigem']), codigo_empresa(cfg['EmpDestino'])) != (origem, destino):
                        raise ValueError('Codigos Firebird fora do perfil instalado.')
                    if cfg['IntegraCadastros'] != 'S':
                        raise ValueError('Cadastros desabilitados.')
                    if etapa == 'preparar':
                        validar_marcacao(fdb, env, estado, p['id'], None, mapa, cfg,
                                         contratos_config(mapa, cfg), empresa)
                        if env('USUARIO_LEITURA').upper() in ('SYSDBA','RDB$ADMIN'):
                            raise ValueError('Conta de leitura invalida.')
                        with closing(conectar(True)) as con:
                            with closing(con.cursor()) as cur:
                                if identidade(cur,lado,caminho) != banco_id:
                                    raise ValueError('Identidade da origem divergente.')
                            con.rollback()
                            # O planejador legado da E1 nao aceita views_empresa.
                            views = {'views_e1': True} if empresa == 1 else {'views_e1': False, 'views_empresa': True}
                            plano = preparar(con,mapa,cfg,empresa=empresa,somente_pendentes=True, **views)
                        if 'esperados' in ctx:
                            conferir_previa(plano['operacoes'],ctx['esperados'])
                        paginas = planos_cadastros(plano, empresa)
                        if len(paginas) == 1:
                            r['plano'] = paginas[0]
                        elif p.get('blocos_v1') is True:
                            r.update(paginas=paginas, total=len(plano['operacoes']))
                        else:
                            raise ValueError('Servidor sem suporte a blocos.')
                    else:
                        b = p['plano'].encode()
                        if hashlib.sha256(b).hexdigest() != p['assinatura']:
                            raise ValueError('Assinatura divergente.')
                        contrato = contratos_config(mapa,cfg)
                        bloqueadas = set() if etapa == 'marcar' and empresa == 1 else None
                        if etapa == 'marcar':
                            validar_marcacao(fdb, env, estado, p['id'], json.loads(b), mapa, cfg, contrato, empresa, bloqueadas)
                        executar = executor_cadastros(conectar,lado,usuario=usuario,caminho=caminho,
                            identidade_esperada=banco_id,contrato=contrato,empresa=empresa,
                            origem=int(cfg['EmpOrigem']),destino=int(cfg['EmpDestino']))
                        resumo = dict(pendentes=0, ja_marcados=0) if etapa == 'marcar' else None
                        conferencia = {}
                        def rastro_ncm(chave, anterior, stamp, esperado, lido, versao):
                            evento = dict(lote=p['id'], maquina=socket.gethostname(), banco=banco_id,
                                          chave=chave, anterior=anterior, versao_anterior=stamp,
                                          recebido=esperado, persistido=lido, versao=versao)
                            with (estado / 'ncm-E1.jsonl').open('a', encoding='utf-8') as arquivo:
                                arquivo.write(json.dumps(evento, default=str) + '\n')
                        r['prova'] = executar({'empresa':empresa,'lado':lado,'fase':'cadastros','resumo_marcacao':resumo,
                            'rastro_ncm':rastro_ncm,
                            'bloqueadas':bloqueadas,
                            'conferencia':conferencia,
                            'prova_auxiliar':p['assinatura'] if lado=='principal' else None},b)
                        if conferencia:
                            r['conferencia'] = conferencia
                        if resumo and any(resumo.values()):
                            r['resumo_marcacao'] = resumo
                    r['ok'] = True
                except Exception as exc:
                    r = {'id':p['id'],'etapa':etapa,'ok':False,'erro':diagnostico_cadastro(etapa, exc)}
                    if isinstance(exc, ValueError) and str(exc).startswith('Previa desatualizada'):
                        r['erro'] = 'Previa desatualizada'
                confirmar(r)
        except Exception as exc:
            logging.warning('Canal de cadastros: %s',type(exc).__name__)
        time.sleep(15)


if __name__ == '__main__':
    main()
