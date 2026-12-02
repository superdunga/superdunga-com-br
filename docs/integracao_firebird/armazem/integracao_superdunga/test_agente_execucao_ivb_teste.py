"""Exercise the real agent, PHP queue and Firebird copies through local TLS."""

import hashlib
import http.client
import json
import os
import secrets
import socket
import ssl
import subprocess
import tempfile
import threading
import time
import unittest
from contextlib import closing
from datetime import date, datetime
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.error import HTTPError
from urllib.request import Request, urlopen
from unittest.mock import patch
from zipfile import ZipFile

from agente_execucao_ivb_teste import BASE, executar, processar, transporte
import conector_prontidao_ivb as conector
from homologar_vendas_ivb import criar_auxiliar_teste
from mapear_campos_ivb import mapear
import test_carga_ivb_esquema_armazem as fixtures


PHP = os.getenv('IVB_TEST_PHP')
OPENSSL = os.getenv('IVB_TEST_OPENSSL')
APP = Path(__file__).resolve().parents[4] / 'modulos' / 'fechamentodecaixa'
ROTEADOR = """<?php
$base = getenv('IVB_TEST_APP');
if (hash_equals(getenv('IVB_TEST_PROXY'), $_SERVER['HTTP_X_FIXTURE_TLS'] ?? '')) {
    $_SERVER['HTTPS'] = 'on';
}
$rota = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($rota === '/agente') {
    require $base . '/ivb_execucao_agente.php';
} elseif ($rota === '/conector') {
    require $base . '/ivb_conector_agente.php';
} elseif ($rota === '/cadastros') {
    require $base . '/ivb_cadastros_agente.php';
} elseif ($rota === '/operador') {
    require $base . '/ivb_execucao_operador.php';
    ivbExecucaoOperador((int)($_SERVER['HTTP_X_EMPRESA'] ?? 1), $_SERVER['HTTP_X_PERFIL'] ?? 'MASTER',
        (int)($_SERVER['HTTP_X_USUARIO'] ?? 7), 'csrf-da-sessao-de-teste');
} else {
    http_response_code(404);
}
"""


def porta():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


class AgenteExecucaoIvbTest(unittest.TestCase):
    def test_falha_inconclusiva_e_reenvio_nao_executam_de_novo(self):
        with tempfile.TemporaryDirectory() as tmp:
            caixa = Path(tmp) / 'saida.json'
            corpo = []

            def postar(acao, dados=None):
                if acao == 'retirar':
                    self.assertFalse(corpo)
                    return {'pedido': {**BASE, 'id': 'a' * 32}}
                corpo.append(dados)
                if len(corpo) == 1:
                    raise OSError('rede interrompida')
                return {'ok': True}

            def falhar(_):
                raise RuntimeError('nao confirmado')

            with self.assertRaises(OSError):
                processar(postar, caixa, falhar)
            self.assertTrue(processar(postar, caixa, lambda _: self.fail('reexecutou')))
            self.assertEqual(corpo[0], corpo[1])
            self.assertEqual(corpo[0]['resultado']['situacao'], 'inconclusivo')
            self.assertFalse(caixa.exists())

    @unittest.skipUnless(PHP and OPENSSL and fixtures.DLL and fixtures.MODELO and fixtures.JAR,
                         'Requer PHP, OpenSSL, Firebird local e JAR.')
    def test_prepara_e_confirma_por_https_real(self):
        fixtures.CargaIvbEsquemaArmazemTest.setUpClass()
        fixture = fixtures.CargaIvbEsquemaArmazemTest()
        with tempfile.TemporaryDirectory(prefix='sd-ivb-https-') as tmp, criar_auxiliar_teste(fixture.modelo) as auxiliar:
            fixture.semear_venda_do_fluxo(auxiliar, '1' * 44)
            fixture.semear_auxiliar(auxiliar.parent, [
                ("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, TIPOVENDA, FINANCGERADO, CMCONTADOR,
                    REGIMPORT, CANCELADO, DTVENDA, MOVIMENTAESTOQUE)
                    VALUES (1, ?, 'VE', 'S', 2, 'N', 'N', ?, 'S')""", (v, datetime(2026, 11, 30, 13)))
                for v in (201, 202)
            ] + [
                ("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, QTDE, PRODUTO,
                    TIPOVENDA, MOVESTOQUE, CANCELADO) VALUES (1, ?, 1, 2, '000988', 'V', 'S', 'N')""", (v,))
                for v in (201, 202)
            ], nome='principal_teste.fdb')
            fixture.semear_auxiliar(auxiliar.parent, [
                ("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO) VALUES (1, ?, ?)", (p, p))
                for p in ('000988', '000989')
            ] + [
                ("""INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, TIPONOTA, TIPONF, CLASSIFICACAO,
                    NUMDOC, BAIXAESTOQUE, CANCELADO, DTCOMPRA)
                    VALUES (1, 77, 'RV', 'EN', '1', 'ESTOQUE', 'S', 'N', ?)""", (datetime(2026, 11, 29),)),
                ("""INSERT INTO EST006 (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA, PRODUTO, QTDE, MOVESTOQUE, CANCELADO)
                    VALUES (1, 77, 1, '000989', 3, 'S', 'N')""", ()),
            ], nome=auxiliar.name)
            raiz = Path(tmp)
            web, fila = raiz / 'web', raiz / 'privado'
            web.mkdir()
            fila.mkdir()
            estado_conector = raiz / 'conectores'
            estado_conector.mkdir()
            router = web / 'router.php'
            router.write_text(ROTEADOR, encoding='ascii')
            cert, chave = raiz / 'cert.pem', raiz / 'key.pem'
            cnf = raiz / 'openssl.cnf'
            cnf.write_text('[req]\ndistinguished_name=dn\n[dn]\n', encoding='ascii')
            comando = subprocess.run([OPENSSL, 'req', '-config', str(cnf), '-x509', '-newkey', 'rsa:2048',
                                      '-nodes', '-days', '1', '-subj', '/CN=localhost',
                                      '-addext', 'subjectAltName=DNS:localhost,IP:127.0.0.1',
                                      '-keyout', str(chave), '-out', str(cert)], capture_output=True)
            self.assertEqual(comando.returncode, 0, comando.stderr.decode(errors='replace'))
            segredo, proxy = secrets.token_hex(32), secrets.token_hex(32)
            tokens = {lado: secrets.token_hex(32) for lado in ('principal', 'auxiliar')}
            env = {**os.environ, 'IVB_TEST_APP': str(APP), 'IVB_TEST_PROXY': proxy, 'IVB_EXECUCAO_HOMOLOGACAO': 'S',
                   'IVB_EXECUCAO_FILA_DIR': str(fila), 'IVB_EXECUCAO_TOKEN_SHA256': hashlib.sha256(segredo.encode()).hexdigest(),
                   'IVB_CONECTOR_PRONTIDAO': 'S', 'IVB_CONECTOR_ESTADO_DIR': str(estado_conector),
                   'IVB_CADASTROS_HTTPS': 'S',
                   **{f'IVB_CONECTOR_{lado.upper()}_SHA256': hashlib.sha256(token.encode()).hexdigest()
                      for lado, token in tokens.items()}}
            php_porta = porta()
            with subprocess.Popen([PHP, '-S', f'127.0.0.1:{php_porta}', '-t', str(web), str(router)],
                                  env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                  creationflags=getattr(subprocess, 'CREATE_NO_WINDOW', 0)) as php:
                try:
                    for _ in range(80):
                        try:
                            with socket.create_connection(('127.0.0.1', php_porta), timeout=0.1):
                                break
                        except OSError:
                            time.sleep(0.025)
                    else:
                        self.fail('PHP de teste nao iniciou.')

                    class Proxy(BaseHTTPRequestHandler):
                        def log_message(self, *args):
                            pass

                        def repassar(self):
                            tamanho = int(self.headers.get('Content-Length', 0))
                            dados = self.rfile.read(tamanho) if tamanho else None
                            headers = dict(self.headers)
                            headers['X-Fixture-Tls'] = proxy
                            conn = http.client.HTTPConnection('127.0.0.1', php_porta, timeout=10)
                            try:
                                conn.request(self.command, self.path, dados, headers)
                                resp = conn.getresponse()
                                self.send_response(resp.status)
                                self.send_header('Content-Type', 'application/json')
                                self.end_headers()
                                self.wfile.write(resp.read())
                            finally:
                                conn.close()

                        do_GET = do_POST = repassar

                    with ThreadingHTTPServer(('127.0.0.1', 0), Proxy) as server:
                        ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                        ctx.load_cert_chain(cert, chave)
                        server.socket = ctx.wrap_socket(server.socket, server_side=True)
                        net = threading.Thread(target=server.serve_forever, daemon=True)
                        net.start()
                        try:
                            url = f'https://127.0.0.1:{server.server_port}'
                            self.conferir_conectores(url, cert, php_porta, tokens, estado_conector, fixture, auxiliar)
                            self.conferir_fila(url, cert, segredo, php_porta, fixture, auxiliar)
                        finally:
                            server.shutdown()
                            net.join()
                finally:
                    php.terminate()

    def conferir_conectores(self, url, cert, php_porta, tokens, estado, fixture, auxiliar):
        arquivos = {'principal': auxiliar.with_name('principal_teste.fdb'), 'auxiliar': auxiliar}
        usuarios = {'principal': 'SD_IVB_ORIGEM_RO', 'auxiliar': 'SD_IVB_AUX_RO'}

        def conectar(lado, usuario=None):
            return fixture.fdb.connect(dsn=str(arquivos[lado]), user=usuario or usuarios[lado],
                                       charset='UTF8', no_db_triggers=True)

        for lado, usuario in usuarios.items():
            with closing(conectar(lado, 'SYSDBA')) as con, closing(con.cursor()) as cur:
                cur.execute('CREATE ROLE SD_TESTE_CONECTOR SET SYSTEM PRIVILEGES TO IGNORE_DB_TRIGGERS')
                cur.execute(f'GRANT DEFAULT SD_TESTE_CONECTOR TO USER {usuario}')
                con.commit()

        with self.assertRaises(HTTPError) as erro:
            urlopen(f'http://127.0.0.1:{php_porta}/conector', data=b'{}', timeout=5)
        self.assertEqual(erro.exception.code, 404)
        erro.exception.close()
        cliente = ssl.create_default_context(cafile=cert)
        bancos = {lado: ('localhost', str(arq)) for lado, arq in arquivos.items()}
        with patch.object(conector, 'URL', url + '/conector'), patch.object(conector, 'BANCOS', bancos), \
                patch.object(conector.ssl, 'create_default_context', return_value=cliente):
            for codigo, token, dados in (
                (403, secrets.token_hex(32), {}),
                (400, tokens['principal'], {'identidade': 'a' * 64, 'somente_leitura': True, 'acao': 'integrar'}),
            ):
                with self.assertRaises(HTTPError) as erro:
                    conector.publicar(token, dados)
                self.assertEqual(erro.exception.code, codigo)
                erro.exception.close()
            for lado, token in tokens.items():
                resultado = conector.conferir(lado, conectar, lambda dados: conector.publicar(token, dados))
                self.assertEqual(resultado['lado'], lado)
                self.assertTrue(resultado['somente_leitura'])
        self.assertEqual(sorted(p.name for p in estado.iterdir()),
                         ['prontidao-auxiliar.json', 'prontidao-principal.json'])
        dados = [json.loads((estado / f'prontidao-{lado}.json').read_text()) for lado in arquivos]
        self.assertNotEqual(dados[0]['identidade'], dados[1]['identidade'])

        for lado, codigos in [('principal', (71, 72)), ('auxiliar', (72, 73))]:
            with closing(conectar(lado, 'SYSDBA')) as con, closing(con.cursor()) as cur:
                for codigo in codigos:
                    cur.execute("INSERT INTO EST002 (EMPRESA, GRUPOCONTADOR, DESCGRUPO, REGIMPORT) "
                                "VALUES (1, ?, 'TESTE', 'N')", (codigo,))
                pendente = " AND REGIMPORT = 'N'" if lado == 'principal' else ''
                cur.execute('CREATE VIEW SD_IVB_CAD_E1_EST002 AS SELECT GRUPOCONTADOR FROM EST002 '
                            f'WHERE EMPRESA=1{pendente}')
                cur.execute('GRANT SELECT ON SD_IVB_CAD_E1_EST002 TO ROLE SD_TESTE_CONECTOR')
                con.commit()
        rotina = ('require $argv[1]; $ids = json_decode($argv[3], true); '
                  '$res = ivbCadastrosFila($argv[2], static function (&$estado, $agora) use ($ids) { '
                  '$ignorar = array_diff(array_keys(IVB_CADASTROS_TABELAS), ["EST002"]); '
                  'return ivbCadastrosAbrir($estado, $agora, $ignorar, $ids); }); exit($res[0] === 201 ? 0 : 1);')
        criar = subprocess.run([PHP, '-r', rotina, str(APP / 'ivb_cadastros_https.php'), str(estado),
                               json.dumps({d['lado']: d['identidade'] for d in dados})], capture_output=True)
        self.assertEqual(criar.returncode, 0, criar.stderr.decode(errors='replace'))
        with patch.object(conector, 'URL_CADASTROS', url + '/cadastros'), patch.object(conector, 'BANCOS', bancos), \
                patch.object(conector.ssl, 'create_default_context', return_value=cliente):
            for lado, token in tokens.items():
                resultado = conector.conferir_cadastros(lado, conectar,
                                                       lambda acao, dados: conector.publicar(token, dados, acao))
                self.assertEqual(resultado['chaves_enviadas'], 2)
        comparar = ('require $argv[1]; echo json_encode(ivbCadastrosFila($argv[2], "ivbCadastrosResumo"));')
        resultado = subprocess.run([PHP, '-r', comparar, str(APP / 'ivb_cadastros_https.php'), str(estado)],
                                   capture_output=True, check=True)
        totais = json.loads(resultado.stdout)['tabelas']['EST002']
        self.assertEqual([totais[chave] for chave in ('incluir', 'atualizar', 'sem_acao')], [1, 1, 1])

    def conferir_fila(self, url, cert, segredo, php_porta, fixture, auxiliar):
        cliente = ssl.create_default_context(cafile=cert)
        preparar, confirmar, bloqueado, validar = '1' * 32, '2' * 32, '3' * 32, '5' * 32
        consultar = f'/operador?id={preparar}'

        def req(path, dados=None, **headers):
            request = Request(url + path, data=None if dados is None else json.dumps(dados).encode(), headers=headers)
            try:
                with urlopen(request, context=cliente, timeout=10) as resp:
                    return resp.status, json.load(resp)
            except HTTPError as erro:
                with erro:
                    return erro.code, json.load(erro)

        csrf = {'X-IVB-CSRF': 'csrf-da-sessao-de-teste'}
        comando = {'id': preparar, 'tipo': 'preparar', 'fim': date(2026, 11, 30).isoformat()}
        with self.assertRaises(HTTPError) as erro:
            urlopen(f'http://127.0.0.1:{php_porta}/agente?acao=retirar', data=b'{}', timeout=5)
        self.assertEqual(erro.exception.code, 404)
        erro.exception.close()
        with socket.create_connection(('127.0.0.1', int(url.rsplit(':', 1)[1])), timeout=3) as conn:
            with self.assertRaises(ssl.SSLError):
                ssl.create_default_context().wrap_socket(conn, server_hostname='localhost')
        self.assertEqual(req('/agente?acao=retirar', {})[0], 403)
        self.assertEqual(req('/operador', comando)[0], 403)
        self.assertEqual(req('/operador', comando, **csrf, **{'X-Empresa': '4'})[0], 403)
        self.assertEqual(req('/operador', comando, **csrf, **{'X-Perfil': 'CONSULTA'})[0], 403)
        self.assertEqual(req('/operador', {**comando, 'dsn': 'invalido'}, **csrf)[0], 400)
        self.assertEqual(req('/operador', comando, **csrf, **{'X-Perfil': 'OPERADOR'})[0], 202)
        self.assertEqual(req('/operador', comando, **csrf)[0], 202)
        self.assertEqual(req(consultar, **{'X-Usuario': '8'})[0], 404)
        self.assertEqual(req('/operador', {'id': confirmar, 'tipo': 'confirmar', 'preparacao': preparar}, **csrf)[0], 409)
        postar = transporte(url + '/agente', segredo, cert)
        cfg = {'DataInicialVendas': '2026-11-30'}
        with ZipFile(fixtures.JAR) as jar:
            mapas = mapear(jar, incluir_opcionais=True), fixture.mapa_vendas

        def executar_pedido(pedido):
            self.assertIsNone(postar('retirar')['pedido'])
            return executar(fixture.fdb, auxiliar, mapas, cfg, pedido)

        saida = auxiliar.with_name('saida-teste.json')
        self.assertTrue(processar(postar, saida, executar_pedido))
        self.assertEqual(fixture.estado(auxiliar.parent, 'auxiliar_teste', [
            'SELECT COUNT(*) FROM EST005', 'SELECT COUNT(*) FROM EST007']), [3, 0])
        r = req(consultar)[1]
        self.assertEqual(r['resultado']['situacao'], 'aguardando_confirmacao_das_vendas')
        self.assertTrue(r['revisavel'])
        self.assertEqual([v['situacao'] for v in r['resultado']['vendas']], ['apta', 'pendente_revisao', 'pendente_revisao'])
        self.assertEqual([o['sugestao']['codigo'] for o in r['resultado']['divergencias']], ['000989', '000989'])
        trocas = [{'venda': v, 'produto': '000988', 'substituto': '000989'} for v in (201, 202)]
        revisao = {'id': validar, 'tipo': 'validar', 'preparacao': preparar, 'trocas': trocas}
        self.assertEqual(req('/operador', {**revisao, 'trocas': [{**trocas[0], 'venda': 909}]}, **csrf)[0], 422)
        self.assertEqual(req('/operador', revisao, **csrf)[0], 202)
        self.assertTrue(processar(postar, saida, executar_pedido))
        self.assertEqual(fixture.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [0])
        revisado = req(f'/operador?id={validar}')[1]
        self.assertTrue(revisado['confirmavel'])
        self.assertEqual([v['situacao'] for v in revisado['resultado']['vendas']], ['apta', 'apta', 'pendente_revisao'])
        self.assertEqual(revisado['resultado']['vendas'][1]['substituicoes'], {'000988': '000989'})
        self.assertEqual(revisado['resultado']['divergencias'][0]['produto'], '000988')
        self.assertEqual(req('/operador', {'id': confirmar, 'tipo': 'confirmar', 'preparacao': preparar}, **csrf)[0], 409)
        self.assertEqual(req('/operador', {'id': confirmar, 'tipo': 'confirmar', 'preparacao': validar}, **csrf)[0], 202)

        def perder_recibo(acao, dados=None):
            retorno = postar(acao, dados)
            if acao == 'concluir':
                raise OSError('recibo perdido apos aceitar o resultado')
            return retorno

        with self.assertRaises(OSError):
            processar(perder_recibo, saida, executar_pedido)
        self.assertTrue(processar(postar, saida, lambda _: self.fail('gravacao repetida')))
        self.assertEqual(req(f'/operador?id={confirmar}')[1]['resultado']['totais']['integradas'], 2)
        self.assertEqual(fixture.estado(auxiliar.parent, 'auxiliar_teste', [
            'SELECT COUNT(*) FROM EST007', "SELECT COUNT(*) FROM EST008 WHERE PRODUTO='000989' AND QTDE=2",
            "SELECT COUNT(*) FROM EST007 WHERE DOCORIGEMGERADO=202",
        ]), [2, 1, 0])
        self.assertEqual(req('/operador', {'id': bloqueado, 'tipo': 'confirmar', 'preparacao': preparar}, **csrf)[0], 409)
        self.assertEqual(req('/operador', {**comando, 'id': bloqueado}, **csrf)[0], 202)
        self.assertTrue(processar(postar, saida, lambda _: {**BASE, 'situacao': 'inconclusivo'}))
        self.assertEqual(req(f'/operador?id={bloqueado}')[1]['situacao'], 'inconclusivo')
        self.assertEqual(req('/operador', {**comando, 'id': '4' * 32}, **csrf)[0], 409)


if __name__ == '__main__':
    unittest.main()
