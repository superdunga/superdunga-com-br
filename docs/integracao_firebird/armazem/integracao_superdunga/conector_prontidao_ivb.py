"""Report the local Firebird identity or collect the approved read-only catalog manifest."""

import argparse
import json
import os
import re
import ssl
from contextlib import ExitStack
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode
from urllib.request import HTTPRedirectHandler, HTTPSHandler, Request, build_opener

from executor_ivb_armazem import BANCOS, abrir_leitura
from gerar_previa_cadastros_ivb import CADASTROS


URL = 'https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_conector_agente.php'
URL_CADASTROS = 'https://www.superdunga.com.br/modulos/fechamentodecaixa/ivb_cadastros_agente.php'
LIMITE_CADASTROS = 4 * 1024 * 1024


class SemRedirecionamento(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def _codigo(valor):
    if type(valor) is not int or not 1 <= valor <= 999999999:
        raise ValueError('Codigo de empresa invalido.')
    return valor


def publicar(token, dados, acao=None, *, empresa=1):
    if acao is not None and acao not in ('manifesto', 'entregar'):
        raise ValueError('Acao de cadastros invalida.')
    parametros = {'empresa': _codigo(empresa)}
    if acao is not None:
        parametros['acao'] = acao
    url = (URL if acao is None else URL_CADASTROS) + '?' + urlencode(parametros)
    corpo = json.dumps(dados, separators=(',', ':')).encode('ascii')
    if acao is not None and len(corpo) > LIMITE_CADASTROS:
        raise ValueError('A leitura de cadastros excede o limite do piloto.')
    req = Request(url, data=corpo,
                  headers={'Content-Type': 'application/json', 'X-IVB-Conector-Token': token},
                  method='POST')
    opener = build_opener(HTTPSHandler(context=ssl.create_default_context()), SemRedirecionamento())
    with opener.open(req, timeout=15) as resposta:
        return json.loads(resposta.read(2049 if acao is not None else 513))


def conectar_local(connect, lado, usuario, senha, *, banco=None):
    return connect(host='localhost', port=3050, database=banco or BANCOS[lado][1], user=usuario,
                   password=senha, charset='UTF8', no_db_triggers=True)


def carregar_cliente_local(fdb, caminho, pilha):
    if caminho:
        dll = Path(caminho).resolve(strict=True)
        if not dll.is_file() or dll.name.casefold() != 'fbclient.dll':
            raise ValueError('Biblioteca Firebird local invalida.')
        if hasattr(os, 'add_dll_directory'):
            pilha.enter_context(os.add_dll_directory(str(dll.parent)))
        fdb.load_api(str(dll))


def conferir(lado, conectar, transmitir, *, empresa=1, banco=None):
    caminho = caminho_conector(lado, empresa, banco)
    with ExitStack() as pilha:
        cur, identidade = abrir_leitura(pilha, conectar, lado, caminho)
        cur.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        linha = cur.fetchone()
        if not linha or not isinstance(linha[0], str) or not linha[0].strip():
            raise ValueError('O Firebird nao informou o caminho do banco.')
        caminho_confirmado = linha[0].strip()
    resposta = transmitir({'identidade': identidade, 'somente_leitura': True, 'caminho_banco': caminho_confirmado})
    if (not isinstance(resposta, dict) or resposta.get('lado') != lado
            or resposta.get('empresa') != empresa or resposta.get('somente_leitura') is not True
            or not isinstance(resposta.get('recebido_em_utc'), str)):
        raise ValueError('A resposta HTTPS nao confirma o conector esperado.')
    return {'lado': lado, 'recebido_em_utc': resposta['recebido_em_utc'], 'somente_leitura': True}


def caminho_conector(lado, empresa, banco):
    _codigo(empresa)
    if banco:
        return banco
    if empresa != 1:
        raise ValueError('Informe o arquivo Firebird local do conector.')
    return BANCOS[lado][1]


def visoes_cadastros(lado, empresa, codigo_firebird):
    """Provisioning statements for a dedicated read-only connector; not executed here."""
    _codigo(empresa)
    _codigo(codigo_firebird)
    if lado not in BANCOS:
        raise ValueError('Lado do conector invalido.')
    filtro = " AND REGIMPORT = 'N'" if lado == 'principal' else ''
    for tabela, (chaves, _) in CADASTROS.items():
        yield (f'CREATE VIEW SD_IVB_CAD_E{empresa}_{tabela} AS SELECT {", ".join(chaves)} '
               f'FROM {tabela} WHERE EMPRESA = {codigo_firebird}{filtro}')


def conferir_cadastros(lado, conectar, transmitir, *, empresa=1, banco=None):
    caminho = caminho_conector(lado, empresa, banco)
    manifesto = transmitir('manifesto', {})
    if not isinstance(manifesto, dict) or manifesto.get('empresa') != empresa or manifesto.get('lado') != lado:
        raise ValueError('Manifesto fora do escopo deste conector.')
    lote = manifesto.get('lote')
    if lote is None:
        return {'lado': lado, 'situacao': 'sem_lote_pendente'}
    if not isinstance(lote, dict) or set(lote) != {'id', 'tabelas'}:
        raise ValueError('Manifesto de cadastros invalido.')
    ident, tabelas = lote['id'], lote['tabelas']
    if (not isinstance(ident, str) or not re.fullmatch(r'[a-f0-9]{32}', ident)
            or not isinstance(tabelas, list) or not tabelas
            or any(not isinstance(t, str) or t not in CADASTROS for t in tabelas)
            or len(set(tabelas)) != len(tabelas)):
        raise ValueError('Manifesto de cadastros invalido.')
    resultados = {}
    total = 0
    with ExitStack() as pilha:
        cur, assinatura = abrir_leitura(pilha, conectar, lado, caminho, snapshot=True)
        for tabela in tabelas:
            chaves, _ = CADASTROS[tabela]
            campos = ', '.join(chaves)
            cur.execute(f'SELECT {campos} FROM SD_IVB_CAD_E{empresa}_{tabela} ORDER BY {campos}')
            lista = []
            for valores in cur:
                total += 1
                if total > 50000:
                    raise ValueError('A leitura de cadastros excede o limite de chaves do piloto.')
                if any(valor is None for valor in valores):
                    raise ValueError('Chave de cadastro ausente.')
                lista.append('|'.join(str(valor).rstrip() for valor in valores))
            resultados[tabela] = lista
    resposta = transmitir('entregar', {'id': ident, 'identidade': assinatura,
                                         'somente_leitura': True, 'tabelas': resultados})
    if (not isinstance(resposta, dict) or resposta.get('empresa') != empresa or resposta.get('lado') != lado
            or resposta.get('id') != ident or resposta.get('somente_leitura') is not True):
        raise ValueError('Entrega da previa nao confirmada.')
    return {'lado': lado, 'lote': ident, 'chaves_enviadas': total, 'somente_leitura': True}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('lado', choices=tuple(BANCOS))
    parser.add_argument('--empresa', type=int, default=1, help='ID da empresa no SuperDunga')
    parser.add_argument('--previa-cadastros', action='store_true')
    args = parser.parse_args()
    if os.environ.get('IVB_CONECTOR_PRONTIDAO') != 'S':
        parser.exit(1, 'Conector de prontidao desabilitado.\n')
    usuario = os.environ.get('IVB_CONECTOR_USUARIO', '').strip()
    senha = os.environ.get('IVB_CONECTOR_SENHA', '')
    token = os.environ.get('IVB_CONECTOR_TOKEN', '')
    sufixo = 'ORIGEM_RO' if args.lado == 'principal' else 'AUX_RO'
    usuario_esperado = 'SD_IVB_' + ('' if args.empresa == 1 else f'E{args.empresa}_') + sufixo
    if usuario.upper() != usuario_esperado or not senha or not re.fullmatch(r'[a-f0-9]{64}', token):
        parser.exit(1, 'Configure a conta dedicada deste lado, senha e token.\n')
    try:
        banco = caminho_conector(args.lado, args.empresa, os.environ.get('IVB_CONECTOR_BANCO'))
        import fdb
        with ExitStack() as pilha:
            carregar_cliente_local(fdb, os.environ.get('IVB_CONECTOR_FBCLIENT'), pilha)
            def conectar(lado):
                return conectar_local(fdb.connect, lado, usuario, senha, banco=banco)

            if args.previa_cadastros:
                resultado = conferir_cadastros(args.lado, conectar,
                    lambda acao, dados: publicar(token, dados, acao, empresa=args.empresa),
                    empresa=args.empresa, banco=banco)
            else:
                resultado = conferir(args.lado, conectar, lambda dados: publicar(token, dados, empresa=args.empresa),
                                      empresa=args.empresa, banco=banco)
        print(json.dumps(resultado))
    except HTTPError as exc:
        parser.exit(1, f'SuperDunga publicado respondeu HTTP {exc.code}.\n')
    except URLError:
        parser.exit(1, 'Falha na conexao HTTPS com o SuperDunga publicado.\n')
    except Exception as exc:
        parser.exit(1, f'Conferencia interrompida ({type(exc).__name__}).\n')


if __name__ == '__main__':
    main()
