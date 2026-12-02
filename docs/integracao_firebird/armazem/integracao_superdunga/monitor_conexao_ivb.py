"""One local read-only check. No integration queue, schedule or Firebird writes."""
import argparse
import json
import os
import re
import ssl
from contextlib import ExitStack
from urllib.parse import urlencode
from urllib.request import HTTPSHandler, Request, build_opener

from conector_prontidao_ivb import (SemRedirecionamento, abrir_leitura, caminho_conector,
                                   carregar_cliente_local, conectar_local)

URL = 'https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_monitor.php'


def consultar(lado, caminho, conectar):
    with ExitStack() as pilha:
        cursor, _ = abrir_leitura(pilha, conectar, lado, caminho)
        cursor.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        nome, = cursor.fetchone()
        return nome.strip()


def notificar(empresa, lado, token, dados):
    url = URL + '?' + urlencode({'empresa': empresa, 'lado': lado})
    req = Request(url, data=json.dumps(dados).encode('utf-8'), headers={
        'Content-Type': 'application/json', 'X-IVB-Monitor': token})
    opener = build_opener(HTTPSHandler(context=ssl.create_default_context()), SemRedirecionamento())
    with opener.open(req, timeout=15) as resposta:
        if resposta.status != 204:
            raise ValueError('O painel nao aceitou o informe.')


def testar(leitura, envio, erros_leitura):
    try:
        dados = {'estado': 'ok', 'caminho': leitura()}
    except erros_leitura:
        dados = {'estado': 'falha'}
    envio(dados)  # Transport errors must not be reported as failed Firebird reads.
    return dados['estado']


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('lado', choices=('principal', 'auxiliar'))
    parser.add_argument('--empresa', type=int, required=True)
    args = parser.parse_args()
    sufixo = 'ORIGEM_RO' if args.lado == 'principal' else 'AUX_RO'
    esperado = 'SD_IVB_' + ('' if args.empresa == 1 else f'E{args.empresa}_') + sufixo
    usuario = os.environ.get('IVB_CONECTOR_USUARIO', '').upper()
    senha = os.environ.get('IVB_CONECTOR_SENHA')
    token = os.environ.get('IVB_MONITOR_TOKEN', '')
    if usuario != esperado or not senha or not re.fullmatch(r'[a-f0-9]{64}', token):
        parser.exit(2, 'Monitor sem conta de leitura ou token dedicado deste lado.\n')
    try:
        import fdb
        caminho = caminho_conector(args.lado, args.empresa, os.environ.get('IVB_CONECTOR_BANCO'))
        with ExitStack() as pilha:
            carregar_cliente_local(fdb, os.environ.get('IVB_CONECTOR_FBCLIENT'), pilha)
            def conectar(lado):
                return conectar_local(fdb.connect, lado, usuario, senha, banco=caminho)
            estado = testar(lambda: consultar(args.lado, caminho, conectar),
                            lambda dados: notificar(args.empresa, args.lado, token, dados),
                            (fdb.DatabaseError, ValueError))
    except Exception as erro:
        parser.exit(1, 'Monitor nao confirmado: ' + type(erro).__name__ + '.\n')
    print(json.dumps({'empresa': args.empresa, 'lado': args.lado, 'estado_recebido': estado}))
    return 0 if estado == 'ok' else 1


if __name__ == '__main__':
    raise SystemExit(main())
