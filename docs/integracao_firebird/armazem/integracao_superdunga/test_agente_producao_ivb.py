import hashlib
import http.client
import json
import os
from pathlib import Path
import secrets
import socket
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
from contextlib import closing, contextmanager
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.error import HTTPError

from agente_producao_ivb import AgenteProducao, conferir_pedido, transporte
from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import ROLES, contratos, executor_cadastros, identidade, permissoes
from homologar_cadastros_ivb import criar_copias
import test_carga_ivb_esquema_armazem as fixture
from test_agente_execucao_ivb_teste import porta


PHP, OPENSSL = os.getenv('IVB_TEST_PHP'), os.getenv('IVB_TEST_OPENSSL')
ENDPOINT = Path(__file__).resolve().parents[4] / 'modulos/fechamentodecaixa/ivb_producao_agente.php'
AGENDAR = """require $argv[1];
$_SERVER['DOCUMENT_ROOT'] = $argv[2];
putenv('IVB_PRODUCAO_CANAL_DIR=' . $argv[3]);
$plano = json_decode(stream_get_contents(STDIN), true);
$r = ivbProducaoCanalTransacao(static function (&$estado) use ($plano) {
    return ivbProducaoCanalAgendar($estado, $plano);
});
echo $r[0];"""


def agendar(privado, pedido):
    return subprocess.run([PHP, '-r', AGENDAR, str(ENDPOINT.with_name('ivb_producao_canal.php')),
                           str(privado.parent / 'web'), str(privado)],
                          input=json.dumps(pedido), text=True, capture_output=True, check=True).stdout


@contextmanager
def canal(raiz, tokens, endpoint=ENDPOINT, extra_env=None):
    web, privado = raiz / 'web', raiz / 'privado'
    web.mkdir()
    privado.mkdir()
    proxy = secrets.token_hex(32)
    router = web / 'router.php'
    router.write_text("""<?php
if (hash_equals(getenv('IVB_TEST_PROXY'), $_SERVER['HTTP_X_FIXTURE_TLS'] ?? '')) {
    $_SERVER['HTTPS'] = 'on';
}
require getenv('IVB_TEST_ENDPOINT');
""", encoding='ascii')
    cert, chave, cnf = [raiz / nome for nome in ('cert.pem', 'key.pem', 'openssl.cnf')]
    cnf.write_text('[req]\ndistinguished_name=dn\n[dn]\n', encoding='ascii')
    subprocess.run([OPENSSL, 'req', '-config', str(cnf), '-x509', '-newkey', 'rsa:2048',
                    '-nodes', '-days', '1', '-subj', '/CN=localhost',
                    '-addext', 'subjectAltName=IP:127.0.0.1', '-keyout', str(chave), '-out', str(cert)],
                   capture_output=True, check=True)
    env = {**os.environ, 'IVB_TEST_PROXY': proxy, 'IVB_TEST_ENDPOINT': str(endpoint),
           'IVB_PRODUCAO_CANAL': 'S', 'IVB_PRODUCAO_CANAL_DIR': str(privado),
           **{f'IVB_PRODUCAO_{lado.upper()}_SHA256': hashlib.sha256(t.encode()).hexdigest()
              for lado, t in tokens.items()}, **(extra_env or {})}
    php_porta = porta()
    with subprocess.Popen([PHP, '-S', f'127.0.0.1:{php_porta}', '-t', str(web), str(router)], env=env,
                          stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                          creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0)) as php:
        try:
            for _ in range(80):
                try:
                    with socket.create_connection(('127.0.0.1', php_porta), timeout=0.1):
                        break
                except OSError:
                    if php.poll() is not None:
                        raise RuntimeError('PHP de teste encerrou.')
                    time.sleep(0.025)
            else:
                raise RuntimeError('PHP de teste nao iniciou.')

            class Proxy(BaseHTTPRequestHandler):
                def log_message(self, *args):
                    pass

                def do_POST(self):
                    headers = dict(self.headers)
                    headers['X-Fixture-Tls'] = proxy
                    dados = self.rfile.read(int(self.headers.get('Content-Length', 0)))
                    with closing(http.client.HTTPConnection('127.0.0.1', php_porta, timeout=10)) as conn:
                        conn.request('POST', self.path, dados, headers)
                        resp = conn.getresponse()
                        self.send_response(resp.status)
                        self.end_headers()
                        self.wfile.write(resp.read())

            with ThreadingHTTPServer(('127.0.0.1', 0), Proxy) as server:
                ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                ctx.load_cert_chain(cert, chave)
                server.socket = ctx.wrap_socket(server.socket, server_side=True)
                net = threading.Thread(target=server.serve_forever, daemon=True)
                net.start()
                try:
                    yield f'https://127.0.0.1:{server.server_port}/{endpoint.name}', cert, privado
                finally:
                    server.shutdown()
                    net.join()
        finally:
            php.terminate()


class AgenteProducaoTest(unittest.TestCase):
    def test_rejeita_empresa_modo_e_sql_fornecido_pela_rede(self):
        pedido = {'empresa': 1, 'automatico': False, 'fase': 'cadastros',
                  'lote': 'a' * 32, 'tentativa': 'b' * 32, 'plano': 'c' * 64,
                  'lado': 'auxiliar', 'passo': 'aplicar_auxiliar'}
        conferir_pedido('auxiliar', pedido)
        for extra in ({'empresa': 4}, {'automatico': True}, {'sql': 'SELECT 1'}, {'lado': 'principal'}):
            with self.assertRaises(ValueError):
                conferir_pedido('auxiliar', {**pedido, **extra})

    @unittest.skipUnless(PHP and OPENSSL and fixture.DLL and fixture.MODELO and fixture.JAR,
                         'Requer PHP, OpenSSL, Firebird de teste e JAR.')
    def test_https_com_duas_copias_e_falha_na_origem(self):
        fixture.CargaIvbEsquemaArmazemTest.setUpClass()
        teste = fixture.CargaIvbEsquemaArmazemTest()
        mapa_piloto = {'cadastros': [{'tabela': 'EST004', 'chave': ['EMPRESA', 'CODPRODUTO'],
                                      'colunas_destino': ['EMPRESA', 'CODPRODUTO', 'DESCPRODUTO']}]}
        contrato = contratos(mapa_piloto, ('EST004',))
        usuarios = {'principal': 'SD_TESTE_MARCA', 'auxiliar': 'SD_TESTE_GRAVA'}
        tokens = {l: secrets.token_hex(32) for l in ('principal', 'auxiliar')}
        with tempfile.TemporaryDirectory(prefix='sd-ivb-canal-') as tmp, criar_copias(teste.modelo) as db:
            raiz = Path(tmp)

            def abrir(lado):
                return closing(teste.fdb.connect(dsn=str(db / f'{lado}.fdb'), user='SYSDBA',
                                                 charset='UTF8', no_db_triggers=True))

            def conectar(lado):
                return teste.fdb.connect(dsn=str(db / f'{lado}.fdb'), user=usuarios[lado],
                                         role=ROLES[lado], charset='UTF8')

            insert = ("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT, REGDISAB) "
                      "VALUES (1, ?, 'PRODUTO TESTE', 'N', 'N')")
            codigos = ('000801', '000802')
            stamps = {}
            with abrir('principal') as con, closing(con.cursor()) as cur:
                for codigo in codigos:
                    cur.execute(insert, (codigo,))
                    stamp = cur.execute('SELECT REGSTAMP FROM EST004 WHERE EMPRESA = 1 AND CODPRODUTO = ?',
                                        (codigo,)).fetchone()[0]
                    stamps[codigo] = stamp.isoformat(sep=' ')
                con.commit()
                con.execute_immediate("CREATE EXCEPTION IVB_TESTE_FALHA 'Falha na origem'")
                con.commit()
                con.execute_immediate("""CREATE TRIGGER IVB_TESTE_BLOQUEIO FOR EST004 ACTIVE BEFORE UPDATE AS
                    BEGIN IF (NEW.CODPRODUTO = '000802') THEN EXCEPTION IVB_TESTE_FALHA; END""")
                con.commit()

            executores = {}
            for lado in usuarios:
                caminho = str(db / f'{lado}.fdb')
                with abrir(lado) as con, closing(con.cursor()) as cur:
                    for comando in permissoes(lado, contrato):
                        cur.execute(comando)
                    cur.execute(f'GRANT {ROLES[lado]} TO USER {usuarios[lado]}')
                    con.commit()
                    id_banco = identidade(cur, lado, caminho)
                executores[lado] = executor_cadastros(lambda lado=lado: conectar(lado), lado,
                                                     usuario=usuarios[lado], caminho=caminho,
                                                     identidade_esperada=id_banco, contrato=contrato)

            with canal(raiz, tokens) as (url, cert, privado):
                post = {l: transporte(url, t, str(cert)) for l, t in tokens.items()}
                with self.assertRaises(HTTPError) as negado:
                    transporte(url, secrets.token_hex(32), str(cert))('retirar')
                self.assertEqual(403, negado.exception.code)
                negado.exception.close()
                arquivo = privado / 'producao.json'
                for i, codigo in enumerate(codigos, 1):
                    chave = {'tabela': 'EST004', 'chave': {'EMPRESA': 1, 'CODPRODUTO': codigo}}
                    plano = serializar([{**chave, 'regstamp_origem': stamps[codigo],
                                         'acao': 'upsert', 'campos': {'DESCPRODUTO': 'PRODUTO TESTE'}}]).encode()
                    pedido = {'empresa': 1, 'automatico': False, 'lote': str(i) * 32,
                              'tentativa': str(i + 2) * 32, 'fase': 'cadastros',
                              'plano': hashlib.sha256(plano).hexdigest()}
                    self.assertEqual('201', agendar(privado, pedido))
                    self.assertEqual('409', agendar(privado, {**pedido, 'tentativa': '8' * 32}))
                    self.assertIsNone(post['principal']('retirar')['pedido'])
                    escritas_aux = []

                    def auxiliar(req, dados):
                        self.assertEqual(plano, dados)
                        prova = executores['auxiliar'](req, dados)
                        escritas_aux.append(codigo)
                        return prova

                    def principal(req, dados):
                        self.assertEqual(hashlib.sha256(plano).hexdigest(), req['prova_auxiliar'])
                        return executores['principal'](req, dados)

                    def perder_recibo(acao, dados=None):
                        resposta = post['auxiliar'](acao, dados)
                        if acao == 'confirmar':
                            raise TimeoutError('Resposta perdida depois da entrega.')
                        return resposta

                    diario = raiz / 'auxiliar.sqlite'
                    with self.assertRaises(TimeoutError):
                        AgenteProducao('auxiliar', diario, perder_recibo, lambda _: plano, auxiliar).processar_uma()
                    aux = AgenteProducao('auxiliar', diario, post['auxiliar'], lambda _: plano, auxiliar)
                    self.assertTrue(aux.processar_uma())
                    self.assertEqual([codigo], escritas_aux)
                    origem = AgenteProducao('principal', raiz / 'principal.sqlite', post['principal'],
                                            lambda _: plano, principal)
                    self.assertTrue(origem.processar_uma())
                    estado = json.loads(arquivo.read_text(encoding='ascii'))
                    self.assertEqual('concluido' if i == 1 else 'conferencia_manual', estado['passo'])
                    self.assertFalse(aux.processar_uma())
                    self.assertFalse(origem.processar_uma())
                    self.assertEqual('409', agendar(privado, pedido))
                self.assertEqual('409', agendar(privado, {**pedido, 'tentativa': '9' * 32}))
                self.assertEqual([2], teste.estado(db, 'auxiliar', ['SELECT COUNT(*) FROM EST004']))
                self.assertEqual(['S', 'N'], teste.estado(db, 'principal', [
                    f"SELECT REGIMPORT FROM EST004 WHERE EMPRESA = 1 AND CODPRODUTO = '{c}'" for c in codigos]))


if __name__ == '__main__':
    unittest.main()
