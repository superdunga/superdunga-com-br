"""Process read-only IVB preview requests for company 1."""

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
from gerar_previa_cadastros_ivb import CADASTROS, gerar_previa


MAX_BYTES = 20 * 1024 * 1024


def coletar(usuario, senha, ignorar):
    import fdb

    with redirect_stdout(io.StringIO()):
        from firebird_teste import conectar

    with closing(conectar()) as principal:
        with closing(fdb.connect(dsn=DSN_AUXILIAR_ARMAZEM, user=usuario,
                                 password=senha, charset='UTF8')) as auxiliar:
            return gerar_previa(principal, auxiliar, ignorar)


def postar(sessao, url, acao, corpo=None):
    resposta = sessao.post(url, params={'acao': acao}, data=corpo,
                           timeout=(5, 20), allow_redirects=False)
    if acao == 'concluir' and resposta.status_code == 409:
        return None
    if resposta.status_code != 200:
        raise RuntimeError(f'API da previa retornou HTTP {resposta.status_code}')
    return resposta.json()


def executar_um_pedido(sessao, url, consulta):
    resposta = postar(sessao, url, 'retirar')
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
    publicar_resultado(sessao, url, corpo)


def publicar_resultado(sessao, url, corpo):
    for tentativa in range(3):
        try:
            postar(sessao, url, 'concluir', corpo)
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
    partes = urlsplit(url)
    if partes.scheme != 'https' or not partes.hostname or partes.username is not None or partes.query or partes.fragment:
        raise SystemExit('Configure IVB_PREVIA_AGENTE_URL com o endereco HTTPS do agente.')
    if len(token) < 32 or not usuario or not senha:
        raise SystemExit('Configure o token do agente e a credencial do Firebird auxiliar.')

    with requests.Session() as sessao:
        sessao.headers.update({'X-IVB-Token': token, 'Content-Type': 'application/json', 'X-IVB-Previa-Protocolo': '2'})
        logging.info('Agente de previa IVB ativo, empresa 1, somente leitura.')
        while True:
            try:
                executar_um_pedido(sessao, url, lambda ignorar: coletar(usuario, senha, ignorar))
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
