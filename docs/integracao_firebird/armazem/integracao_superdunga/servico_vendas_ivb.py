"""Run a company-scoped manual sales worker; --conferir never claims a job."""

import argparse
from contextlib import closing
import json
import logging
from logging.handlers import RotatingFileHandler
import ntpath
import os
from pathlib import Path
import re
import time
from urllib.parse import urlsplit
from zipfile import ZipFile

from agente_producao_ivb import transporte
from executar_vendas_producao_ivb import LOG, conferir_reserva_local, executor_da_fila_vendas, processar_pedido_vendas
from executar_vendas_producao_ivb import arquivar_cancelamento
from gerar_previa_cadastros_ivb import codigo_empresa
from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import acesso, role_documentos
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from parametros_vendas_ivb import tabela_leitura
from planejar_vendas_producao_ivb import role_leitura_vendas


ARQUIVOS_OFICIAIS = {'principal': r'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB',
                    'auxiliar': r'C:\Administrativo\Data\ESTOQUE.FDB'}
HOSTS = {'principal': {'localhost', '127.0.0.1'}, 'auxiliar': {'192.168.2.140'}}
VIEWS = {'principal': ('EST007', 'EST008', 'CR001', 'CR002'), 'auxiliar': ('EST007', 'EST008', 'EST004')}


def configurar_conexoes(fdb, perfil):
    empresa = codigo_empresa(perfil['empresa'])
    if set(perfil['bancos']) != set(ARQUIVOS_OFICIAIS):
        raise ValueError('Configure os dois lados da integracao.')
    conexoes = {}
    destinos = set()
    for lado in ARQUIVOS_OFICIAIS:
        dados = perfil['bancos'][lado]
        host = dados['host'].lower()
        caminho = ntpath.normpath(dados['caminho'])
        if (not re.fullmatch(r'[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?', host)
                or not re.fullmatch(r'[A-Za-z]:\\[^"\r\n]+\.[Ff][Dd][Bb]', caminho)
                or not re.fullmatch('[a-f0-9]{64}', dados['identidade'])):
            raise ValueError('Conexao Firebird invalida.')
        endereco = ('localhost' if host == '127.0.0.1' else host, ntpath.normcase(caminho))
        if endereco in destinos:
            raise ValueError('Principal e auxiliar devem ser distintos.')
        destinos.add(endereco)
        if empresa == 1 and (host not in HOSTS[lado] or endereco[1] != ntpath.normcase(ARQUIVOS_OFICIAIS[lado])):
            raise ValueError('Destino fora do piloto de vendas.')
        leitura, escrita = dados['usuario_leitura'].upper(), dados['usuario_escrita'].upper()
        if leitura == escrita or any(not re.fullmatch(r'[A-Z][A-Z0-9_]{0,30}', u) or u == 'SYSDBA'
                                     for u in (leitura, escrita)):
            raise ValueError('Use contas restritas de leitura e escrita.')

        def conectar(usuario, role, senha, *, servidor=host, arquivo=caminho):
            return fdb.connect(dsn=f'{servidor}/3050:{arquivo}', user=usuario, role=role,
                               password=senha, charset='UTF8')

        senha_ro = os.environ['IVB_VENDAS_' + lado.upper() + '_RO']
        senha_rw = os.environ['IVB_VENDAS_' + lado.upper() + '_RW']
        conexoes[lado] = dict(
            caminho=caminho, identidade=dados['identidade'], usuario_leitura=leitura, usuario_escrita=escrita,
            codigo_empresa=1 if empresa == 1 else codigo_empresa(dados['codigo_empresa']),
            leitura=lambda f=conectar, u=leitura, s=senha_ro: f(u, role_leitura_vendas(empresa), s),
            escrita=lambda f=conectar, u=escrita, s=senha_rw, l=lado: f(u, role_documentos(l, empresa), s),
        )
        if lado == 'auxiliar':
            # The verified Armazem pilot has no POS sales writer on the auxiliary.
            # Other installations must explicitly attest this in their local profile.
            exclusivo = dados.get('vendas_so_ivb', empresa == 1)
            if type(exclusivo) is not bool:
                raise ValueError('vendas_so_ivb deve ser booleano no perfil local do auxiliar.')
            conexoes[lado]['vendas_so_ivb'] = exclusivo
    return conexoes


def conferir_bancos(fdb, conexoes, empresa=1):
    resultado = {}
    for lado, c in conexoes.items():
        for tipo, role in (('leitura', role_leitura_vendas(empresa)), ('escrita', role_documentos(lado, empresa))):
            with closing(c[tipo]()) as con:
                con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
                try:
                    cur = con.cursor()
                    atual = cur.execute('SELECT CURRENT_USER, CURRENT_ROLE FROM RDB$DATABASE').fetchone()
                    if tuple(v.strip().upper() for v in atual) != (c['usuario_' + tipo], role):
                        raise ValueError('Identidade de acesso inesperada.')
                    if identidade(cur, lado, c['caminho']) != c['identidade']:
                        raise ValueError('Identidade Firebird inesperada.')
                    if empresa != 1:
                        escopo = tabela_leitura('EMPRESA', empresa)
                        if cur.execute(f'SELECT EMPRESA FROM {escopo}').fetchall() != [(c['codigo_empresa'],)]:
                            raise ValueError('Codigo de empresa Firebird nao confirmado.')
                    views = ([(t, tabela_leitura(t, empresa)) for t in VIEWS[lado]] if tipo == 'leitura'
                             else [(t, acesso(lado, t, empresa)) for t in VIEWS[lado] if t in ('EST007', 'EST008')
                                   and (t == 'EST007' or lado == 'auxiliar')])
                    for tabela, view in views:
                        campos = {
                            'EST004': 'EMPRESA, PESADO, UNIDADE, SALDO, NCM',
                            'CR001': 'EMPRESA, CRCONTADOR, TIPODOCORIGEM, NUMDOCORIGEM, CMCONTADOR, VLRPARCELA',
                        }.get(tabela, 'EMPRESA')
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
    perfil = json.loads(args.perfil.read_text(encoding='utf-8-sig'))
    empresa = codigo_empresa(perfil['empresa'])
    host_servico = 'SRVARM' if empresa == 1 else perfil['computador']
    if os.environ.get('COMPUTERNAME', '').upper() != host_servico.upper():
        parser.error('Perfil de vendas de outro servidor.')
    origem, destino = (1, 1) if empresa == 1 else (
        codigo_empresa(perfil['bancos'][lado]['codigo_empresa']) for lado in ('principal', 'auxiliar'))
    fdb.load_api(str(Path(perfil['fbclient']).resolve(strict=True)))
    conexoes = configurar_conexoes(fdb, perfil)
    bancos = conferir_bancos(fdb, conexoes, empresa)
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
    if empresa == 1:
        with ZipFile(perfil['jar']) as jar:
            mapa, mapa_vendas = mapear(jar), mapear_vendas(jar)
    else:
        instalado = Path(__file__).resolve().parent
        mapa, mapa_vendas = (json.loads((instalado / arq).read_text(encoding='utf-8'))
                             for arq in ('mapa-cadastros.json', 'mapa-vendas.json'))
    postar = transporte(perfil['url'], os.environ['IVB_VENDAS_TOKEN'], empresa=empresa)
    if empresa != 1 and postar('conferir_vendas') != {'ok': True, 'empresa': empresa, 'fila_consultada': False}:
        raise ValueError('Canal HTTPS nao pertence a empresa instalada.')
    executar = executor_da_fila_vendas(raiz / 'vendas.sqlite', mapa=mapa, mapa_vendas=mapa_vendas,
                                     conexoes=conexoes, empresa=empresa, origem=origem, destino=destino,
                                     postar_progresso=postar)
    # Private service directory; UTC timestamps can be correlated with HTTPS receipts.
    handler = RotatingFileHandler(raiz / 'vendas-diagnostico.log', maxBytes=2_000_000,
                                  backupCount=3, encoding='utf-8')
    formato = logging.Formatter('%(asctime)sZ %(levelname)s %(message)s', '%Y-%m-%dT%H:%M:%S')
    formato.converter = time.gmtime
    handler.setFormatter(formato)
    LOG.addHandler(handler)
    LOG.propagate = False
    LOG.setLevel(logging.INFO)
    LOG.info('empresa=%s etapa=agente_iniciado', empresa)
    exclusivo = conexoes['auxiliar']['vendas_so_ivb']
    def verificar_ausencia(ids):
        binds = ','.join('?' for _ in ids)
        view = tabela_leitura('EST007', empresa)
        for lado, codigo in [('principal', origem), ('auxiliar', destino)]:
            c = conexoes[lado]
            with closing(c['leitura']()) as con:
                con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
                cur = con.cursor()
                if identidade(cur, lado, c['caminho']) != c['identidade']:
                    raise ValueError('Identidade divergente.')
                if lado == 'principal':
                    cur.execute(f'SELECT VENDACONTADOR,TRIM(REGIMPORT),TRIM(REGDISAB) FROM {view} '
                                f'WHERE EMPRESA=? AND VENDACONTADOR IN ({binds})', (codigo, *ids))
                    if sorted(cur.fetchall()) != [(i, 'N', 'N') for i in sorted(ids)]:
                        raise ValueError('Venda ausente ou marcada no principal.')
                else:
                    cur.execute(f'SELECT FIRST 1 1 FROM {view} WHERE EMPRESA=? AND (DOCORIGEMGERADO IN ({binds}) '
                                f'OR NUMDOC IN ({binds}) OR NUMDOC IN ({binds}))',
                                (codigo, *ids, *map(str, ids), *('I'+str(i) for i in ids)))
                    if cur.fetchone():
                        raise ValueError('Venda localizada no auxiliar.')
                con.rollback()

    diario = raiz / 'vendas.sqlite'
    reserva_local = conferir_reserva_local(diario) if exclusivo else None
    while True:
        try:
            processar_pedido_vendas(postar, raiz / 'vendas-recibo.json', executar,
                                    suporta_retomada_reserva=exclusivo, reserva_local=reserva_local,
                                    cancelar=(lambda cmd: arquivar_cancelamento(diario, cmd, verificar_ausencia))
                                    if exclusivo else None)
        except Exception as erro:
            LOG.warning('etapa=canal erro=%s', type(erro).__name__)
        time.sleep(15)


if __name__ == '__main__':
    main()
