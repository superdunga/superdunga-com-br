"""Independent catalog-only HTTPS worker. Run one per side and company."""
import hashlib
import json
import logging
import os
import socket
import tempfile
import time
from contextlib import closing
from http.client import IncompleteRead, RemoteDisconnected
from pathlib import Path
from urllib.error import HTTPError, URLError

from agente_producao_ivb import transporte
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import contratos_config, executor_cadastros, identidade, role_cadastro
from plano_cadastros_manual_ivb import preparar, dados_para_agente


MAX_POST = 750 * 1024
MAX_PLANO = 6 * 1024 * 1024


def mensagens_confirmacao(recibo):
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
    estado = Path(os.environ.get('IVB_CAD_ESTADO') or os.environ['LOCALAPPDATA']) / 'SuperDunga-IVB-Cadastros'
    estado.mkdir(parents=True, exist_ok=True)
    trava = estado / ('confirmacao-E%d-%s.bloqueada' % (empresa, lado))
    if trava.exists():
        raise SystemExit('Confirmacao suspensa. Consulte ' + str(trava))
    mapa = json.loads(Path(env('MAPA')).read_text(encoding='utf-8-sig'))
    url = env('URL')
    if not url.endswith('/ivb_cadastros_executor.php'):
        raise ValueError('Use o endpoint exclusivo de cadastros.')
    postar = transporte(url, env('TOKEN'), empresa=empresa, limite=16*1024*1024)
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
    usuario, caminho, banco_id = env('USUARIO'), env('CAMINHO'), env('IDENTIDADE')
    def conectar(leitura=False):
        return fdb.connect(dsn=env('DSN'), user=env('USUARIO_LEITURA') if leitura else usuario,
                           password=env('SENHA_LEITURA') if leitura else env('SENHA'),
                           role=None if leitura else role_cadastro(lado, empresa), charset='UTF8')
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
                            plano = preparar(con,mapa,cfg,empresa=empresa,somente_pendentes=True,views_e1=empresa == 1)
                        if 'esperados' in ctx:
                            conferir_previa(plano['operacoes'],ctx['esperados'])
                        r['plano'] = dados_para_agente(plano,empresa=empresa).decode()
                        if len(r['plano'].encode()) > MAX_PLANO:
                            raise ValueError('Lote excede limite de transporte.')
                    else:
                        b = p['plano'].encode()
                        if hashlib.sha256(b).hexdigest() != p['assinatura']:
                            raise ValueError('Assinatura divergente.')
                        executar = executor_cadastros(conectar,lado,usuario=usuario,caminho=caminho,
                            identidade_esperada=banco_id,contrato=contratos_config(mapa,cfg),empresa=empresa,
                            origem=int(cfg['EmpOrigem']),destino=int(cfg['EmpDestino']))
                        r['prova'] = executar({'empresa':empresa,'lado':lado,'fase':'cadastros',
                            'prova_auxiliar':p['assinatura'] if lado=='principal' else None},b)
                    r['ok'] = True
                except Exception as exc:
                    r = {'id':p['id'],'etapa':etapa,'ok':False,'erro':type(exc).__name__}
                    if isinstance(exc, ValueError) and str(exc).startswith('Previa desatualizada'):
                        r['erro'] = 'Previa desatualizada'
                confirmar(r)
        except Exception as exc:
            logging.warning('Canal de cadastros: %s',type(exc).__name__)
        time.sleep(15)


if __name__ == '__main__':
    main()
