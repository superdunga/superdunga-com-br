"""Run the company 1 manual sales worker; --conferir never claims a job."""

import argparse
from contextlib import closing
import json
import logging
import ntpath
import os
from pathlib import Path
import re
import time
from urllib.parse import urlsplit
from zipfile import ZipFile

from agente_producao_ivb import transporte
from executar_vendas_producao_ivb import executor_da_fila_vendas, processar_pedido_vendas
from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import acesso, role_documentos
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from planejar_vendas_producao_ivb import ROLE_LEITURA_VENDAS


ARQUIVOS_OFICIAIS = {'principal': r'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB',
                    'auxiliar': r'C:\Administrativo\Data\ESTOQUE.FDB'}
HOSTS = {'principal': {'localhost', '127.0.0.1'}, 'auxiliar': {'192.168.2.140'}}
VIEWS = {'principal': ('EST007', 'EST008', 'CR002'), 'auxiliar': ('EST007', 'EST008', 'EST004')}


def configurar_conexoes(fdb, perfil):
    conexoes = {}
    for lado, caminho in ARQUIVOS_OFICIAIS.items():
        dados = perfil['bancos'][lado]
        host = dados['host'].lower()
        if (host not in HOSTS[lado] or ntpath.normcase(ntpath.normpath(dados['caminho'])) != ntpath.normcase(caminho)
                or not re.fullmatch('[a-f0-9]{64}', dados['identidade'])):
            raise ValueError('Destino fora do piloto de vendas.')
        leitura, escrita = dados['usuario_leitura'].upper(), dados['usuario_escrita'].upper()
        if leitura == escrita or any(not u or u in ('SYSDBA', 'RDB$ADMIN') for u in (leitura, escrita)):
            raise ValueError('Use contas restritas de leitura e escrita.')

        def conectar(usuario, role, senha, *, servidor=host, arquivo=caminho):
            return fdb.connect(dsn=f'{servidor}/3050:{arquivo}', user=usuario, role=role,
                               password=senha, charset='UTF8')

        senha_ro = os.environ['IVB_VENDAS_' + lado.upper() + '_RO']
        senha_rw = os.environ['IVB_VENDAS_' + lado.upper() + '_RW']
        conexoes[lado] = dict(
            caminho=caminho, identidade=dados['identidade'], usuario_leitura=leitura, usuario_escrita=escrita,
            leitura=lambda f=conectar, u=leitura, s=senha_ro: f(u, ROLE_LEITURA_VENDAS, s),
            escrita=lambda f=conectar, u=escrita, s=senha_rw, l=lado: f(u, role_documentos(l, 1), s),
        )
    return conexoes


def conferir_bancos(fdb, conexoes):
    resultado = {}
    for lado, c in conexoes.items():
        for tipo, role in (('leitura', ROLE_LEITURA_VENDAS), ('escrita', role_documentos(lado, 1))):
            with closing(c[tipo]()) as con:
                con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
                try:
                    cur = con.cursor()
                    atual = cur.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
                    if tuple(v.strip().upper() for v in atual) != (c['usuario_' + tipo], role):
                        raise ValueError('Identidade de acesso inesperada.')
                    if identidade(cur, lado, c['caminho']) != c['identidade']:
                        raise ValueError('Identidade Firebird inesperada.')
                    views = (['SD_IVB_VR_E1_' + t for t in VIEWS[lado]] if tipo == 'leitura'
                             else [acesso(lado, 'EST007')] + ([acesso(lado, 'EST008')] if lado == 'auxiliar' else []))
                    for view in views:
                        campos = 'EMPRESA, PESADO, UNIDADE' if view == 'SD_IVB_VR_E1_EST004' else 'EMPRESA'
                        cur.execute(f'SELECT {campos} FROM {view} WHERE 1=0').fetchall()
                finally:
                    con.rollback()
        resultado[lado] = 'identidade e acesso conferidos'
    return resultado


def main():
    import fdb

    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('perfil', type=Path)
    parser.add_argument('--conferir', action='store_true')
    args = parser.parse_args()
    if os.environ.get('COMPUTERNAME', '').upper() != 'SRVARM':
        parser.error('Servico restrito ao SRVARM.')
    perfil = json.loads(args.perfil.read_text(encoding='utf-8-sig'))
    if perfil['empresa'] != 1:
        parser.error('Empresa fora do piloto.')
    fdb.load_api(str(Path(perfil['fbclient']).resolve(strict=True)))
    conexoes = configurar_conexoes(fdb, perfil)
    bancos = conferir_bancos(fdb, conexoes)
    if args.conferir:
        print(json.dumps(bancos))
        return
    if os.environ.get('IVB_VENDAS_ATIVAR') != 'S':
        parser.error('Execucao de vendas desabilitada no servico.')
    url = urlsplit(perfil['url'])
    if (url.hostname not in ('www.superdunga.com.br', 'superdunga.com.br') or url.port not in (None, 443)
            or url.path != '/modulos/fechamentodecaixa/ivb_producao_agente.php'):
        parser.error('Endpoint de vendas fora do SuperDunga.')
    raiz = (args.perfil.resolve().parent / 'fila').resolve(strict=True)
    with ZipFile(perfil['jar']) as jar:
        mapa, mapa_vendas = mapear(jar), mapear_vendas(jar)
    postar = transporte(perfil['url'], os.environ['IVB_VENDAS_TOKEN'])
    executar = executor_da_fila_vendas(raiz / 'vendas.sqlite', mapa=mapa, mapa_vendas=mapa_vendas, conexoes=conexoes)
    while True:
        try:
            processar_pedido_vendas(postar, raiz / 'vendas-recibo.json', executar)
        except Exception as erro:
            logging.warning('Canal de vendas: %s', type(erro).__name__)
        time.sleep(15)


if __name__ == '__main__':
    main()
