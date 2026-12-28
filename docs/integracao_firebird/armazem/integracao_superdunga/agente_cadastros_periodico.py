"""Independent catalog-only HTTPS worker. Run one per side and company."""
import hashlib
import json
import logging
import os
import socket
import sys
import tempfile
import time
from contextlib import closing
from http.client import IncompleteRead, RemoteDisconnected
from pathlib import Path
from urllib.error import HTTPError, URLError

from agente_producao_ivb import transporte
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import DivergenciaCadastro
from gravar_cadastros_producao_ivb import contratos_config, executor_cadastros, identidade, nome, role_cadastro, view
from plano_cadastros_manual_ivb import preparar, dados_para_agente, assinatura


MAX_POST = 750 * 1024
MAX_PLANO = 6 * 1024 * 1024
MAX_REGISTROS = 200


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


def dpapi(dados, proteger):
    # Current Windows service account only; no machine-wide scope and no UI.
    import ctypes as c
    from ctypes import wintypes as w
    class Blob(c.Structure):
        _fields_ = [('cbData', w.DWORD), ('pbData', c.c_void_p)]
    buf = c.create_string_buffer(dados)
    entrada, saida = Blob(len(dados), c.cast(buf,c.c_void_p)), Blob()
    dll = c.WinDLL('crypt32', use_last_error=True)
    fn = dll.CryptProtectData if proteger else dll.CryptUnprotectData
    fn.argtypes = [c.POINTER(Blob), c.c_void_p, c.c_void_p, c.c_void_p, c.c_void_p, w.DWORD, c.POINTER(Blob)]
    if not fn(c.byref(entrada), None, None, None, None, 1, c.byref(saida)):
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
                        if env('USUARIO_LEITURA').upper() in ('SYSDBA','RDB$ADMIN'):
                            raise ValueError('Conta de leitura invalida.')
                        with closing(conectar(True)) as con:
                            with closing(con.cursor()) as cur:
                                if identidade(cur,lado,caminho) != banco_id:
                                    raise ValueError('Identidade da origem divergente.')
                            con.rollback()
                            plano = preparar(con,mapa,cfg,empresa=empresa,somente_pendentes=True,
                                             views_e1=empresa == 1,views_empresa=empresa != 1)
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
                        executar = executor_cadastros(conectar,lado,usuario=usuario,caminho=caminho,
                            identidade_esperada=banco_id,contrato=contratos_config(mapa,cfg),empresa=empresa,
                            origem=int(cfg['EmpOrigem']),destino=int(cfg['EmpDestino']))
                        resumo = dict(pendentes=0, ja_marcados=0) if etapa == 'marcar' else None
                        conferencia = {}
                        r['prova'] = executar({'empresa':empresa,'lado':lado,'fase':'cadastros','resumo_marcacao':resumo,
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
