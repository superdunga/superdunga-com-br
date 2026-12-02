"""Process read-only IVB preview requests for the configured company."""

from contextlib import closing, redirect_stdout
import io
import json
import logging
from logging.handlers import RotatingFileHandler
import os
import re
import time
from urllib.parse import urlsplit

from consultar_estoque_ivb_auxiliar import DSN_AUXILIAR_ARMAZEM
from gerar_previa_cadastros_ivb import CADASTROS, codigo_empresa, gerar_previa


MAX_BYTES = 20 * 1024 * 1024


def coletar(usuario, senha, ignorar):
    import fdb

    with redirect_stdout(io.StringIO()):
        from firebird_teste import conectar

    with closing(conectar()) as principal:
        with closing(fdb.connect(dsn=DSN_AUXILIAR_ARMAZEM, user=usuario,
                                 password=senha, charset='UTF8')) as auxiliar:
            return gerar_previa(principal, auxiliar, ignorar)


def coleta_configurada(empresa):
    import fdb

    conexoes = {}
    for lado in ('PRINCIPAL', 'AUXILIAR'):
        prefixo = 'IVB_FIREBIRD_' + lado + '_'
        conexao = {k.lower(): os.environ.get(prefixo + k, '') for k in ('DSN', 'USUARIO', 'SENHA')}
        if not all(conexao.values()) or conexao['usuario'].upper() in ('SYSDBA', 'RDB$ADMIN'):
            raise ValueError(f'Configure a conta de leitura do Firebird {lado.lower()}.')
        conexoes[lado] = conexao
    origem, destino = (codigo_empresa(os.environ.get('IVB_FIREBIRD_EMP_' + lado))
                       for lado in ('ORIGEM', 'DESTINO'))

    def consultar(ignorar):
        def conectar(lado):
            c = conexoes[lado]
            return fdb.connect(dsn=c['dsn'], user=c['usuario'], password=c['senha'],
                               charset='UTF8', no_db_triggers=True)
        with closing(conectar('PRINCIPAL')) as principal, closing(conectar('AUXILIAR')) as auxiliar:
            return gerar_previa(principal, auxiliar, ignorar, empresa=empresa,
                                codigo_origem=origem, codigo_destino=destino)
    return consultar


def postar(sessao, url, acao, corpo=None, *, empresa=1):
    resposta = sessao.post(url, params={'acao': acao, 'empresa': empresa}, data=corpo,
                           timeout=(5, 20), allow_redirects=False)
    if acao == 'concluir' and resposta.status_code == 409:
        return None
    if resposta.status_code != 200:
        raise RuntimeError(f'API da previa retornou HTTP {resposta.status_code}')
    return resposta.json()


def executar_um_pedido(sessao, url, consulta, *, empresa=1):
    resposta = postar(sessao, url, 'retirar', empresa=empresa)
    pedido = resposta['pedido']
    if pedido is None:
        return
    if not isinstance(pedido, str) or not re.fullmatch(r'[a-f0-9]{32}', pedido):
        raise ValueError('ID de pedido invalido.')
    try:
        ignorar = resposta.get('ignorar', [])
        if (not isinstance(ignorar, list) or len(ignorar) > len(CADASTROS)
                or any(not isinstance(tabela, str) or tabela not in CADASTROS for tabela in ignorar)
                or len(set(ignorar)) != len(ignorar)):
            raise ValueError('Filtro de cadastros invalido.')
        corpo = json.dumps({'id': pedido, 'previa': consulta(ignorar)}, ensure_ascii=False,
                           separators=(',', ':')).encode('utf-8')
        if len(corpo) > MAX_BYTES:
            raise ValueError('Previa acima do limite.')
    except Exception as erro:
        logging.error('Falha na consulta da previa: %s', type(erro).__name__)
        corpo = json.dumps({'id': pedido, 'previa': None}).encode('utf-8')
    publicar_resultado(sessao, url, corpo, empresa=empresa)


def publicar_resultado(sessao, url, corpo, *, empresa=1):
    for tentativa in range(3):
        try:
            postar(sessao, url, 'concluir', corpo, empresa=empresa)
            return
        except Exception:
            if tentativa == 2:
                raise
            time.sleep(2)


def main():
    import requests

    log = os.environ.get('IVB_PREVIA_LOG')
    handlers = [RotatingFileHandler(log, maxBytes=1024 * 1024, backupCount=2, encoding='utf-8')] if log else None
    logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s', handlers=handlers)
    url = os.environ.get('IVB_PREVIA_AGENTE_URL', '')
    token = os.environ.get('IVB_PREVIA_TOKEN', '')
    usuario = os.environ.get('IVB_FIREBIRD_AUXILIAR_USUARIO', '')
    senha = os.environ.get('IVB_FIREBIRD_AUXILIAR_SENHA', '')
    empresa = codigo_empresa(os.environ.get('IVB_EMPRESA', '1'))
    partes = urlsplit(url)
    if partes.scheme != 'https' or not partes.hostname or partes.username is not None or partes.query or partes.fragment:
        raise SystemExit('Configure IVB_PREVIA_AGENTE_URL com o endereco HTTPS do agente.')
    if len(token) < 32:
        raise SystemExit('Configure o token do conector.')
    if empresa != 1 or os.environ.get('IVB_FIREBIRD_PRINCIPAL_DSN'):
        consulta = coleta_configurada(empresa)
    else:
        if not usuario or not senha:
            raise SystemExit('Configure a credencial do Firebird auxiliar.')
        consulta = lambda ignorar: coletar(usuario, senha, ignorar)

    with requests.Session() as sessao:
        sessao.headers.update({'X-IVB-Token': token, 'Content-Type': 'application/json', 'X-IVB-Previa-Protocolo': '2'})
        logging.info('Conector IVB em somente leitura, empresa %s.', empresa)
        while True:
            try:
                executar_um_pedido(sessao, url, consulta, empresa=empresa)
            except Exception as erro:
                logging.warning('Comunicacao da previa indisponivel: %s', type(erro).__name__)
                time.sleep(15)
            else:
                time.sleep(4)


if __name__ == '__main__':
    try:
        main()
    except KeyboardInterrupt:
        pass
