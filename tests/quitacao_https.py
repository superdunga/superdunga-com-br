"""Servidor HTTPS efêmero do laboratório. Executa apenas a rota copiada, via PHP CGI."""
import json
import os
from ipaddress import IPv4Address, IPv4Network
import shutil
import ssl
import subprocess
from threading import Thread

from werkzeug.serving import make_server
from werkzeug.wrappers import Request, Response

from agente_quitacao import CanalQuitacao, ROTA
from test_rota_7dias import par_teste


def iniciar(pasta, cmd, *, consulta=None, fluxo=None, piloto=False):
    if fluxo and not consulta:
        raise ValueError('Fluxo exige origem dedicada')
    if consulta:
        host, origem, publica, confirmar = consulta
        for ip in (host, origem):
            addr = IPv4Address(ip)
            if not (addr.is_loopback or addr in IPv4Network('100.64.0.0/10')):
                raise ValueError('Somente loopback ou rede privada Tailscale')
    else:
        host = '127.0.0.1'
        publica, assinar = par_teste(pasta)
    cert_dir = pasta/'consulta' if consulta else pasta
    crt = cert_dir/'localhost.crt'
    chave = cert_dir/'localhost.key'
    cfg = cert_dir/'cert.cnf'
    cfg.write_text(f'[req]\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\n[ext]\nsubjectAltName=IP:{host}\n')
    subprocess.run([shutil.which('openssl') or 'C:/xampp/apache/bin/openssl.exe',
                    'req','-new','-x509','-newkey','rsa:2048','-nodes','-days','1',
                    '-config',cfg,'-subj','/CN=localhost','-keyout',chave,'-out',crt],
                   check=True, stderr=subprocess.DEVNULL)
    tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(crt, chave)
    cgi = [cmd[0].with_name('php-cgi.exe'), *cmd[1:], '-d','extension=php_openssl.dll']

    @Request.application
    def atender(req):
        especial = fluxo and req.path in ('/pacote','/incremental')
        if req.path != ROTA and not especial:
            return Response(status=404)
        if consulta and (req.remote_addr != origem or req.method != 'POST'
                         or not 0 < (req.content_length or 0) <= (500000 if especial else 1024)):
            return Response(status=403)
        corpo = req.headers.get('X-Lab','').encode() if especial else req.get_data()
        if consulta:
            try:
                pedido = json.loads(corpo)
                if not isinstance(pedido, dict) or (pedido.get('acao') != 'listar' and
                        not (fluxo and not especial and pedido.get('acao') in ('retirar','conflito','gravado'))):
                    return Response(status=403)
                # O CGI recebe apenas a ação de leitura, sem chaves duplicadas.
                if json.dumps(pedido, separators=(',', ':')).encode() != corpo:
                    return Response(status=400)
            except ValueError:
                return Response(status=400)
        env = dict(os.environ, SD_QUIT_AMBIENTE='isolado' if piloto else 'homologacao', SD_QUIT_E1_PUBLIC=publica,
                   HTTP_X_SD_QUITACAO=req.headers.get('X-SD-Quitacao',''), HTTPS='on',
                   SCRIPT_FILENAME=str(pasta/ROTA[1:]), REQUEST_METHOD=req.method,
                   REDIRECT_STATUS='200', CONTENT_TYPE='application/json', CONTENT_LENGTH=str(len(corpo)))
        raw = subprocess.check_output(cgi, env=env, cwd=pasta, input=corpo, timeout=20)
        head, _, body = raw.partition(b'\r\n\r\n')
        status = next((int(h.split()[1]) for h in head.splitlines() if h.startswith(b'Status:')), 200)
        if especial and status == 200:
            return fluxo(req, pedido)
        if consulta:
            confirmar(status, pedido, body)
        return Response(body, status=status, content_type='application/json')

    srv = make_server(host, 0, atender, ssl_context=tls)
    Thread(target=srv.serve_forever, daemon=True).start()
    if consulta:
        return srv, crt
    if piloto:
        return srv, publica, assinar, str(crt)
    return srv, CanalQuitacao(f'https://127.0.0.1:{srv.server_port}', assinar, str(crt))
