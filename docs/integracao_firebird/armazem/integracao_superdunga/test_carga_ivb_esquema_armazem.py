"""Opt-in tests against a fresh copy of a metadata-only local Firebird restore."""

import json
import os
import shutil
import tempfile
import unittest
from contextlib import closing
from datetime import date, datetime, timedelta, timezone
from decimal import Decimal
from pathlib import Path
from unittest.mock import patch
from zipfile import ZipFile

from coletar_carga_ivb import coletar_carga_ivb, colunas_origem
from compilar_carga_ivb import compilar
from controle_producao_ivb import ControleProducao, LoteBloqueado
from coordenar_conectores_ivb import executar_fase
from controle_lote_vendas_ivb import confirmar_lote_teste
from disparar_ivb_teste import ExecucaoIvbOcupada, confirmar_execucao_teste, disparar_fluxo_teste, trava_execucao_teste
from executar_ivb_homologacao import acompanhar, executar as executar_config_salva
from gerar_previa_cadastros_ivb import CADASTROS
from homologar_cadastros_ivb import ConfirmacaoInconclusiva, criar_copias, executar_nas_copias
from homologar_fluxo_ivb import preparar_fluxo_teste, selecionar_vendas_teste
from homologar_vendas_ivb import criar_auxiliar_teste
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from montar_carga_ivb import montar_botao_cadastros
from planejar_reservas_ivb import descrever_consultas, numerar_para_teste
from parametros_entradas_ivb import PARAMETROS_ENTRADAS
from prever_entradas_ivb_armazem import relatorio_entradas


DLL = os.getenv('IVB_FIREBIRD_TEST_DLL')
MODELO = os.getenv('IVB_FIREBIRD_MODELO_METADADOS')
JAR = os.getenv('IVB_TEST_JAR')
PRODUTO = '000987'
TABELAS = ('EST004', 'CP003', 'EST005', 'EST006', 'EST022', 'EST043', 'CP001', 'BNC001', 'EST698', 'ZCONFIG008')


def linha(spec, **valores):
    return {**{v['campo_lido'].upper(): None for v in spec['ligacoes'].values() if v['tipo'] == 'leitura_jdbc'}, **valores}


def snapshot_teste(mapa):
    specs = {d['tabela']: d for d in mapa['cadastros']}
    cadastros = {t: [] for t in CADASTROS}
    base = {'EMPRESA': 1, 'REGIMPORT': 'N', 'REGDISAB': 'N'}
    cgc = '00000000000000'
    cadastros['EST004'] = [linha(specs['EST004'], **base, CODPRODUTO=PRODUTO, DESCPRODUTO='IVB TESTE', PRODUTOFINAL='N')]
    cadastros['CP003'] = [linha(specs['CP003'], **base, FCONTADOR=10, CGC=cgc, NOME='FORNECEDOR FICTICIO')]

    def financeiro(tipo, origem):
        return {t: [linha(mapa['financeiro_compra'][t], **base, TIPODOCORIGEM=tipo, NUMDOCORIGEM=origem, **{chave: origem})]
                for t, chave in [('CP001', 'CPCONTADOR'), ('BNC001', 'MOVCONTADOR')]}

    compras = []
    for spec, tipo, doc, numero in zip(mapa['compras'], ('RV', 'CS'), ('COMPR', 'COMCS'), (101, 102), strict=True):
        nota = linha(spec['cabecalho'], **base, TIPONOTA=tipo, COMPRACONTADOR=numero, NUMDOC=f'TESTE-{numero}',
                     FORNECEDOR=10, CLASSIFICACAO='1', TIPONF='EN', BAIXAESTOQUE='S', CANCELADO='N', DTCOMPRA=datetime.now())
        item = linha(spec['itens'], **base, ITEMCOMPRACONTADOR=numero, COMPRACONTA=1, PRODUTO=PRODUTO,
                     QTDE=Decimal('1.25'), MOVESTOQUE='S', CANCELADO='N')
        compras.append({'nota': nota, 'itens': [item], 'cgc_origem': cgc, 'conflitos_chave_auxiliar': [],
                        'financeiro': financeiro(doc, numero)})
    frete = linha(mapa['conhecimento_transporte'], **base, FRETECONTADOR=30, NUMDOC='TESTE-CTE',
                  TRANSPORTADORA=10, CLASSIFICACAO='1')
    return {'cadastros': cadastros, 'compras': compras, 'fornecedores_auxiliar': [],
            'fretes': [{'frete': frete, 'duplicatas_auxiliar': [], 'financeiro': financeiro('FRETE', 30)}]}


def preparar(mapa):
    return montar_botao_cadastros(mapa, snapshot_teste(mapa))


@unittest.skipUnless(DLL and MODELO and JAR, 'Requer DLL, restaure somente os metadados e informe o JAR do IVB.')
class CargaIvbEsquemaArmazemTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        import fdb

        cls.fdb = fdb
        fdb.load_api(str(Path(DLL).resolve(strict=True)))
        cls.modelo = Path(MODELO).resolve(strict=True)
        raiz = Path(tempfile.gettempdir()).resolve()
        if (not cls.modelo.is_relative_to(raiz) or cls.modelo.name.lower() != 'auxiliar_homologacao.fdb'
                or not cls.modelo.parent.name.startswith('sd-ivb-schema-')):
            raise ValueError('Somente um modelo de homologacao local, em pasta temporaria, e aceito.')
        with ZipFile(JAR) as jar:
            cls.mapa = mapear(jar)
            cls.mapa_vendas = mapear_vendas(jar)

    def setUp(self):
        pasta = tempfile.TemporaryDirectory(prefix='sd-ivb-run-')
        self.addCleanup(pasta.cleanup)
        self.arquivo = Path(pasta.name) / 'teste.fdb'
        shutil.copyfile(self.modelo, self.arquivo)
        self.con = self.conectar()
        self.con.begin(tpb=self.fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        self.assertEqual([self.consultar(f'SELECT COUNT(*) FROM {t}') for t in TABELAS], [0] * len(TABELAS))
        self.con.rollback()

    def conectar(self):
        con = self.fdb.connect(dsn=str(self.arquivo), user='SYSDBA', charset='UTF8', no_db_triggers=True)
        self.addCleanup(con.close)
        return con

    def consultar(self, sql, params=()):
        cursor = self.con.cursor()
        try:
            return cursor.execute(sql, params).fetchone()[0]
        finally:
            cursor.close()

    def test_produto_atualiza_por_codigo_mesmo_com_descricao_diferente(self):
        with criar_copias(self.modelo) as pasta:
            def abrir(nome):
                return self.fdb.connect(dsn=str(pasta / nome), user='SYSDBA', charset='UTF8', no_db_triggers=True)

            sql = ('INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT, REGDISAB) '
                   "VALUES (1, ?, ?, 'N', 'N')")
            with closing(abrir('principal.fdb')) as principal, closing(abrir('auxiliar.fdb')) as auxiliar:
                with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                    origem.execute(sql, (PRODUTO, 'IVB TESTE 80GR'))
                    destino.execute(sql, (PRODUTO, 'IVB TESTE 90GR'))
                    destino.execute(sql, ('000988', 'IVB TESTE 80GR'))
                principal.commit()
                auxiliar.commit()

            primeiro = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(primeiro['totais']['cadastros']['gravados'], 1)
            self.assertEqual(primeiro['marcacoes_origem'], 1)
            segundo = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(segundo['totais']['cadastros']['gravados'], 0)
            self.assertEqual(segundo['marcacoes_origem'], 0)
            with closing(abrir('auxiliar.fdb')) as auxiliar, closing(auxiliar.cursor()) as destino:
                registros = destino.execute('SELECT TRIM(CODPRODUTO), TRIM(DESCPRODUTO) FROM EST004 '
                                            'WHERE EMPRESA = 1 ORDER BY CODPRODUTO').fetchall()
                self.assertEqual(registros, [(PRODUTO, 'IVB TESTE 80GR'), ('000988', 'IVB TESTE 80GR')])

    def test_cadastros_opcionais_incluem_atualizam_e_nao_duplicam(self):
        with ZipFile(JAR) as jar:
            mapa = mapear(jar, incluir_opcionais=True)
        descricoes = {'REP001': 'NOMEFUNC', 'BNC003': 'NOME', 'BNC004': 'DESCBANCO', 'BNC002': 'DESCABREV',
                      'BNC005': 'DESCES', 'BNC008': 'DESCGRBNC', 'BNC014': 'DESCIDENT'}
        with criar_copias(self.modelo) as pasta:
            def abrir(nome):
                return self.fdb.connect(dsn=str(pasta / nome), user='SYSDBA', charset='UTF8', no_db_triggers=True)

            with closing(abrir('principal.fdb')) as principal, closing(abrir('auxiliar.fdb')) as auxiliar:
                with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                    for spec in mapa['cadastros_opcionais']:
                        tabela, chave = spec['tabela'], spec['chave'][1]
                        campo = descricoes[tabela]
                        flags = ", REGIMPORT, REGDISAB" if tabela != 'BNC014' else ''
                        valores = ", 'N', 'N'" if flags else ''
                        for codigo in (41, 42):
                            origem.execute(f"INSERT INTO {tabela} (EMPRESA, {chave}, {campo}{flags}) "
                                           f"VALUES (1, ?, 'NOVO'{valores})", (codigo,))
                        destino.execute(f"INSERT INTO {tabela} (EMPRESA, {chave}, {campo}) VALUES (1, 42, 'ANTIGO')")
                    principal.commit()
                    auxiliar.commit()
            primeiro = executar_nas_copias(self.fdb, pasta, mapa)
            self.assertEqual(primeiro['totais']['cadastros']['gravados'], 14)
            self.assertEqual(primeiro['marcacoes_origem'], 12)
            segundo = executar_nas_copias(self.fdb, pasta, mapa)
            self.assertEqual(segundo['totais']['cadastros']['gravados'], 2)
            self.assertEqual(segundo['marcacoes_origem'], 0)
            with closing(abrir('principal.fdb')) as principal, closing(abrir('auxiliar.fdb')) as auxiliar:
                with closing(principal.cursor()) as origem, closing(auxiliar.cursor()) as destino:
                    for spec in mapa['cadastros_opcionais']:
                        tabela, chave = spec['tabela'], spec['chave'][1]
                        campo = descricoes[tabela]
                        registros = destino.execute(f'SELECT {chave}, {campo} FROM {tabela} ORDER BY {chave}').fetchall()
                        self.assertEqual([(codigo, nome.strip()) for codigo, nome in registros], [(41, 'NOVO'), (42, 'NOVO')])
                        if tabela != 'BNC014':
                            # The table trigger restores REGDISAB after the import marker.
                            self.assertEqual(origem.execute(f'SELECT REGIMPORT, REGDISAB FROM {tabela}').fetchall(),
                                             [('S', 'N'), ('S', 'N')])

    def estoque(self):
        return self.consultar('''
            SELECT CAST(ZTOTALESTOQUE AS NUMERIC(18,8))
            FROM SP_CALCESTOQUE_LOJA(1, '01.01.3000', '01.01.1000', ?)
        ''', (PRODUTO,))

    def iniciar(self):
        plano = preparar(self.mapa)
        consultas = descrever_consultas(plano)
        tpb = self.fdb.TPB()
        tpb.lock_resolution = self.fdb.isc_tpb_nowait
        for tabela in consultas['tabelas_a_reservar']:
            tpb.table_reservation[tabela] = (self.fdb.isc_tpb_protected, self.fdb.isc_tpb_lock_write)
        self.con.begin(tpb=tpb)
        self.con.cursor().execute('INSERT INTO ZCONFIG008 (EMPRESA, CONFIGCONTA, VALOR) VALUES (1, 10011, ?) ', ('3',))
        maximos = {t: self.consultar(c['sql'], c['parametros']) for t, c in consultas['consultas'].items()}
        return compilar(self.mapa, plano, numerar_para_teste(plano, maximos)), tpb

    def test_grava_lote_com_gatilhos_originais_e_consulta_estoque_apos_commit(self):
        plano, tpb = self.iniciar()
        outra = self.conectar()
        with self.assertRaisesRegex(self.fdb.DatabaseError, 'lock conflict on no wait transaction'):
            outra.begin(tpb=tpb)
        for etapa in plano['etapas']:
            for registro in etapa['registros']:
                for comando in registro['auxiliar']:
                    self.con.cursor().execute(comando['sql'], comando['parametros'])
        self.con.commit()
        self.assertEqual([self.consultar(f'SELECT COUNT(*) FROM {t}') for t in TABELAS[:8]], [1, 1, 2, 1, 1, 1, 3, 3])
        self.assertEqual(self.estoque(), Decimal('1.25'))
        self.assertEqual(self.consultar("SELECT NUMDOCORIGEM FROM CP001 WHERE TIPODOCORIGEM='COMPR'"), 1)
        self.assertEqual(self.consultar("SELECT NUMDOCORIGEM FROM BNC001 WHERE TIPODOCORIGEM='COMPR'"), 101)

    def test_falha_financeira_reverte_tambem_os_gatilhos_reais(self):
        plano, _ = self.iniciar()
        cursor = self.con.cursor()
        for registro in plano['etapas'][0]['registros']:
            for comando in registro['auxiliar']:
                cursor.execute(comando['sql'], comando['parametros'])
        compra = plano['etapas'][1]['registros'][0]['auxiliar']
        for comando in compra[:-1]:
            cursor.execute(comando['sql'], comando['parametros'])
        self.assertEqual(self.estoque(), Decimal('1.25'))
        bnc = compra[-1]
        self.assertTrue(bnc['sql'].startswith('UPDATE OR INSERT INTO BNC001 (EMPRESA,'))
        with self.assertRaises(self.fdb.DatabaseError):
            cursor.execute(bnc['sql'], (None, *bnc['parametros'][1:]))
        self.con.rollback()
        self.assertEqual([self.consultar(f'SELECT COUNT(*) FROM {t}') for t in TABELAS], [0] * len(TABELAS))

    def semear_origem(self, pasta, fornecedor_ja_importado=False, nome='principal.fdb'):
        snap = snapshot_teste(self.mapa)
        if fornecedor_ja_importado:
            snap['cadastros']['CP003'][0]['REGIMPORT'] = 'S'
            snap['cadastros']['CP003'][0]['REGDISAB'] = 'S'
        with closing(self.fdb.connect(dsn=str(pasta / nome), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
            cursor = con.cursor()

            def inserir(tabela, registros):
                for dados in registros:
                    colunas = ', '.join(dados)
                    params = ', '.join('?' for _ in dados)
                    cursor.execute(f'INSERT INTO {tabela} ({colunas}) VALUES ({params})', tuple(dados.values()))

            for tabela, registros in snap['cadastros'].items():
                inserir(tabela, registros)
            for entrada, spec in zip(snap['compras'], self.mapa['compras'], strict=True):
                inserir('EST005', [entrada['nota']])
                campos = set(colunas_origem(spec['itens'], 'EMPRESA', 'ITEMCOMPRACONTADOR', 'COMPRACONTA'))
                inserir(spec['itens']['tabela'], [{k: v for k, v in item.items() if k in campos} for item in entrada['itens']])
                for tabela, registros in entrada['financeiro'].items():
                    inserir(tabela, registros)
            for entrada in snap['fretes']:
                inserir('EST043', [entrada['frete']])
                for tabela, registros in entrada['financeiro'].items():
                    inserir(tabela, registros)
            con.commit()

    def semear_auxiliar(self, pasta, comandos, nome='auxiliar.fdb'):
        with closing(self.fdb.connect(dsn=str(pasta / nome), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
            for sql, params in comandos:
                con.cursor().execute(sql, params)
            con.commit()

    def estado(self, pasta, lado, consultas):
        with closing(self.fdb.connect(dsn=str(pasta / (lado + '.fdb')), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
            con.begin(tpb=self.fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            return [con.cursor().execute(q).fetchone()[0] for q in consultas]

    def test_fluxo_duas_copias_grava_marca_e_nao_duplica_na_reexecucao(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['situacao'], 'concluida_em_homologacao')
            self.assertEqual(resultado['marcacoes_origem'], 5)
            consultas = [f"SELECT COUNT(*) FROM {t} WHERE REGIMPORT='S'" for t in ('EST004', 'CP003', 'EST005', 'EST043')]
            self.assertEqual(self.estado(pasta, 'principal', consultas), [1, 1, 2, 1])
            outra = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(outra['marcacoes_origem'], 0)
            self.assertEqual(self.estado(pasta, 'auxiliar', [f'SELECT COUNT(*) FROM {t}' for t in ('EST005', 'EST006', 'EST022', 'EST043', 'CP001', 'BNC001')]), [2, 1, 1, 1, 3, 3])

    def test_previa_revenda_expoe_a_dependencia_sem_gravar(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            config = dict.fromkeys(PARAMETROS_ENTRADAS, 'S')
            with closing(self.fdb.connect(dsn=str(pasta / 'principal.fdb'), user='SYSDBA', charset='UTF8')) as origem, \
                    closing(self.fdb.connect(dsn=str(pasta / 'auxiliar.fdb'), user='SYSDBA', charset='UTF8')) as destino:
                snapshot = coletar_carga_ivb(origem, destino, self.mapa, parametros=config, auditar_produtos=True)
                relatorio = relatorio_entradas(self.mapa, snapshot, config)
                self.assertEqual(relatorio['lote'], 'aguarda_cadastros')
                dependencia, = relatorio['dependem_de_cadastro']
                self.assertEqual(dependencia['origem'], 101)
                self.assertEqual(dependencia['produtos_pendentes'], [{'codigo': PRODUTO, 'previsto_nos_cadastros': True}])
                sem_cadastro = relatorio_entradas(self.mapa, snapshot, {**config, 'ImportProduto': 'N'})
                self.assertEqual(sem_cadastro['lote'], 'bloqueado_sem_gravacao')
                self.assertEqual(sem_cadastro['bloqueados'][0]['motivo'], 'produto_ausente_sem_cadastro_previsto')
                self.semear_auxiliar(pasta, [('INSERT INTO EST004 (EMPRESA, CODPRODUTO) VALUES (1, ?)', (PRODUTO,))])
                atualizado = coletar_carga_ivb(origem, destino, self.mapa, parametros=config, auditar_produtos=True)
                pronto = relatorio_entradas(self.mapa, atualizado, config)
                self.assertEqual(pronto['totais']['seriam_importados']['RV'], 1)
            self.assertEqual(self.estado(pasta, 'principal', ['SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR=101']), ['N'])
            self.assertEqual(self.estado(pasta, 'auxiliar', ['SELECT COUNT(*) FROM EST005']), [0])

    def test_cte_confere_financeiro_original_e_reexecucao_com_origem_pendente(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            self.semear_auxiliar(pasta, [
                ("UPDATE EST043 SET VALORFRETE=200.00, REGIMPORT='N', REGDISAB='S' WHERE FRETECONTADOR=30", ()),
                ("UPDATE CP001 SET VLRPARCELA=150.00, DTVENC=? WHERE TIPODOCORIGEM='FRETE'", (datetime(2026, 12, 15),)),
                ("UPDATE BNC001 SET VALORMOV=50.00 WHERE TIPODOCORIGEM='FRETE'", ()),
            ], nome='principal.fdb')
            config = {'ImportNTRevenda': 'N', 'ImportNTConsumo': 'N'}
            self.assertEqual(self.estado(pasta, 'principal', [
                "SELECT VALORMOV FROM BNC001 WHERE TIPODOCORIGEM='FRETE'",
            ]), [Decimal('50')])
            with closing(self.fdb.connect(dsn=str(pasta / 'principal.fdb'), user='SYSDBA', charset='UTF8')) as origem, \
                    closing(self.fdb.connect(dsn=str(pasta / 'auxiliar.fdb'), user='SYSDBA', charset='UTF8')) as destino:
                completo = {**dict.fromkeys(PARAMETROS_ENTRADAS, 'S'), **config}
                snapshot = coletar_carga_ivb(origem, destino, self.mapa, parametros=completo, auditar_produtos=True)
                previa = relatorio_entradas(self.mapa, snapshot, completo)
                frete, = previa['seriam_importados']
                self.assertTrue(any('preserva NUMDOCORIGEM' in aviso for aviso in frete['alertas']))
            primeira = executar_nas_copias(self.fdb, pasta, self.mapa, parametros=config)
            self.assertEqual(primeira['totais']['conhecimentos_transporte']['gravados'], 1)
            consultas = [
                'SELECT COUNT(*) FROM EST043',
                "SELECT COUNT(*) FROM CP001 C JOIN EST043 F ON F.EMPRESA=C.EMPRESA AND F.FRETECONTADOR=C.NUMDOCORIGEM"
                " WHERE C.TIPODOCORIGEM='FRETE' AND C.VLRPARCELA=150 AND C.DTVENC=CAST('2026-12-15' AS DATE)",
                "SELECT COUNT(*) FROM BNC001 B JOIN EST043 F ON F.EMPRESA=B.EMPRESA AND F.FRETECONTADOR=B.NUMDOCORIGEM"
                " WHERE B.TIPODOCORIGEM='FRETE' AND B.VALORMOV=50",
                "SELECT COUNT(*) FROM BNC001 WHERE TIPODOCORIGEM='FRETE' AND NUMDOCORIGEM=30 AND VALORMOV=50",
                'SELECT COUNT(*) FROM CP001', 'SELECT COUNT(*) FROM BNC001',
            ]
            self.assertEqual(self.estado(pasta, 'auxiliar', consultas), [1, 1, 0, 1, 1, 1])
            normal = executar_nas_copias(self.fdb, pasta, self.mapa, parametros=config)
            self.assertEqual(normal['marcacoes_origem'], 0)
            self.semear_auxiliar(pasta, [
                ("UPDATE EST043 SET REGIMPORT='N', REGDISAB='S' WHERE FRETECONTADOR=30", ()),
            ], nome='principal.fdb')
            repetida = executar_nas_copias(self.fdb, pasta, self.mapa, parametros=config)
            self.assertEqual(repetida['totais']['conhecimentos_transporte'], {'gravados': 0, 'ja_existentes': 1})
            self.assertEqual(self.estado(pasta, 'auxiliar', consultas), [1, 1, 0, 1, 1, 1])

    def test_parametros_de_entradas_controlam_tabelas_e_marcacao(self):
        casos = (
            ('ImportNTRevenda', [0, 1, 1, 2, 2], ['N', 'S', 'S']),
            ('ImportNTConsumo', [1, 0, 1, 2, 2], ['S', 'N', 'S']),
            ('ImportConhTransporte', [1, 1, 0, 2, 2], ['S', 'S', 'N']),
            ('FinancNotaCompra', [1, 1, 1, 0, 0], ['S', 'S', 'S']),
        )
        for opcao, totais, marcacoes in casos:
            with self.subTest(opcao=opcao), criar_copias(self.modelo) as pasta:
                self.semear_origem(pasta)
                resultado = executar_nas_copias(self.fdb, pasta, self.mapa, parametros={opcao: 'N'})
                self.assertEqual(resultado['situacao'], 'concluida_em_homologacao')
                consultas = [f'SELECT COUNT(*) FROM {t}' for t in ('EST006', 'EST022', 'EST043', 'CP001', 'BNC001')]
                self.assertEqual(self.estado(pasta, 'auxiliar', consultas), totais)
                self.assertEqual(self.estado(pasta, 'principal', [
                    'SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR = 101',
                    'SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR = 102', 'SELECT REGIMPORT FROM EST043',
                ]), marcacoes)

    def test_sem_verificar_fornecedor_usa_codigo_original(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta, fornecedor_ja_importado=True)
            self.semear_auxiliar(pasta, [
                ("INSERT INTO CP003 (EMPRESA, FCONTADOR, CGC) VALUES (1, 7, '00000000000000')", ()),
            ])
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa, parametros={'VerificarFornecedor': 'N'})
            self.assertEqual(resultado['situacao'], 'concluida_em_homologacao')
            self.assertEqual(self.estado(pasta, 'auxiliar', [
                "SELECT FORNECEDOR FROM EST005 WHERE NUMDOC = 'TESTE-101'",
                "SELECT FORNECEDOR FROM EST005 WHERE NUMDOC = 'TESTE-102'",
                'SELECT COUNT(*) FROM CP003',
            ]), [10, 10, 1])

    def test_falha_na_marcacao_nao_oculta_commit_confirmado_do_auxiliar(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            with closing(self.fdb.connect(dsn=str(pasta / 'principal.fdb'), user='SYSDBA', charset='UTF8', no_db_triggers=True)) as con:
                con.execute_immediate("CREATE EXCEPTION IVB_TESTE_FALHA 'Falha simulada na marcacao'")
                con.commit()
                con.execute_immediate('''CREATE TRIGGER IVB_TESTE_MARCA FOR EST005 ACTIVE BEFORE UPDATE AS
                    BEGIN IF (NEW.REGIMPORT = 'S') THEN EXCEPTION IVB_TESTE_FALHA; END''')
                con.commit()
            with self.assertRaises(ConfirmacaoInconclusiva) as erro:
                executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(erro.exception.etapa, 'auxiliar_confirmado_marcacao_origem_inconclusiva')
            self.assertEqual(self.estado(pasta, 'principal', ["SELECT COUNT(*) FROM EST005 WHERE REGIMPORT = 'N'"]), [2])
            self.assertEqual(self.estado(pasta, 'auxiliar', ['SELECT COUNT(*) FROM EST005']), [2])
            self.assertTrue((pasta / 'confirmacao_pendente.json').is_file())
            with self.assertRaises(ConfirmacaoInconclusiva) as nova:
                executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(nova.exception.etapa, 'reexecucao_bloqueada_por_confirmacao_pendente')

    def test_coordenador_retem_confirmacao_auxiliar_quando_firebird_principal_rejeita_marcacao(self):
        with criar_copias(self.modelo) as pasta:
            def abrir(lado):
                return closing(self.fdb.connect(dsn=str(pasta / f'{lado}.fdb'), user='SYSDBA',
                                                charset='UTF8', no_db_triggers=True))

            insert = ("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT, REGDISAB) "
                      "VALUES (1, ?, 'PRODUTO TESTE', 'N', 'N')")
            with abrir('principal') as con, closing(con.cursor()) as cur:
                cur.execute(insert, (PRODUTO,))
                con.commit()
                con.execute_immediate("CREATE EXCEPTION IVB_TESTE_FALHA 'Falha na origem'")
                con.commit()
                con.execute_immediate("""CREATE TRIGGER IVB_TESTE_BLOQUEIO FOR EST004 ACTIVE BEFORE UPDATE AS
                    BEGIN EXCEPTION IVB_TESTE_FALHA; END""")
                con.commit()

            identidades = {'principal': 'a' * 64, 'auxiliar': 'b' * 64}
            diario = pasta / 'coordenador.sqlite'
            controle = ControleProducao(diario)
            lote = controle.aprovar(empresa=1, automatico=False, previa='c' * 64,
                                     identidades=identidades, aprovado_por='teste')
            operacoes = [{'tabela': 'EST004', 'codigo': PRODUTO}]

            def auxiliar(pedido):
                with abrir('auxiliar') as con, closing(con.cursor()) as cur:
                    cur.execute(insert, (PRODUTO,))
                    con.commit()
                return {**pedido, 'lado': 'auxiliar', 'situacao': 'confirmado',
                        'integrados': operacoes, 'pendentes': []}

            def principal(pedido, recebidas):
                persistido = ControleProducao(diario).relatorio(pedido['lote'])
                self.assertEqual(recebidas, persistido['confirmacoes_auxiliar'][0]['operacoes'])
                with abrir('principal') as con, closing(con.cursor()) as cur:
                    cur.execute("""UPDATE EST004 SET REGIMPORT = 'S', REGDISAB = 'S'
                        WHERE EMPRESA = 1 AND CODPRODUTO = ?""", (PRODUTO,))
                    con.commit()
                self.fail('A marcacao deveria ser recusada pelo Firebird.')

            r = executar_fase(controle, lote, 'cadastros', identidades=identidades,
                              auxiliar=auxiliar, principal=principal)
            self.assertEqual('conferencia_manual', r['situacao'])
            self.assertEqual('confirmacao_principal', r['fases'][0]['etapa'])
            self.assertEqual('DatabaseError', r['fases'][0]['diagnostico'])
            novo = ControleProducao(diario)
            with self.assertRaises(LoteBloqueado):
                executar_fase(novo, lote, 'cadastros', identidades=identidades,
                              auxiliar=auxiliar, principal=principal)
            self.assertEqual([1], self.estado(pasta, 'auxiliar', ['SELECT COUNT(*) FROM EST004']))
            self.assertEqual(['N'], self.estado(pasta, 'principal', ['SELECT REGIMPORT FROM EST004']))

    def test_importa_fornecedor_pontual_e_reusa_codigo_alocado_nas_duas_compras(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta, fornecedor_ja_importado=True)
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['totais']['compras']['fornecedores_pontuais'], 1)
            self.assertEqual(resultado['totais']['compras']['gravados'], 2)
            self.assertEqual(self.estado(pasta, 'auxiliar', [
                'SELECT COUNT(*) FROM CP003', 'SELECT FCONTADOR FROM CP003',
                'SELECT COUNT(*) FROM EST005 WHERE FORNECEDOR = 1',
            ]), [1, 1, 2])
            self.assertEqual(self.estado(pasta, 'principal', ["SELECT REGIMPORT FROM CP003 WHERE FCONTADOR = 10",
                                                              "SELECT REGDISAB FROM CP003 WHERE FCONTADOR = 10"]), ['S', 'N'])

    def test_cte_ja_existente_so_marca_origem_e_nao_recria_financeiro(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            self.semear_auxiliar(pasta, [('INSERT INTO EST043 (EMPRESA, FRETECONTADOR, TRANSPORTADORA, NUMDOC) VALUES (1, 77, 10, ?)',
                                         ('TESTE-CTE',))])
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['totais']['conhecimentos_transporte'], {'gravados': 0, 'ja_existentes': 1})
            self.assertEqual(self.estado(pasta, 'principal', ["SELECT REGIMPORT FROM EST043 WHERE FRETECONTADOR = 30"]), ['S'])
            self.assertEqual(self.estado(pasta, 'auxiliar', [
                'SELECT COUNT(*) FROM EST043', "SELECT COUNT(*) FROM CP001 WHERE TIPODOCORIGEM='FRETE'",
                "SELECT COUNT(*) FROM BNC001 WHERE TIPODOCORIGEM='FRETE'",
            ]), [1, 0, 0])

    def semear_compra_direta(self, pasta, chave):
        self.semear_auxiliar(pasta, [
            ("INSERT INTO ZCONFIG008 (EMPRESA, CONFIGCONTA, VALOR) VALUES (1, 10011, '3')", ()),
            ("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO) VALUES (1, ?, 'DIRETO')", (PRODUTO,)),
            ("""INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, NUMDOC, TIPONOTA, TIPONF, FORNECEDOR,
                CHAVENFE, BAIXAESTOQUE, CANCELADO, DTCOMPRA, CLASSIFICACAO)
                VALUES (1, 77, 'TESTE-101', 'RV', 'EN', 10, ?, 'S', 'N', ?, '1')""", (chave, datetime.now())),
            ("""INSERT INTO EST006 (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA, PRODUTO, QTDE, MOVESTOQUE, CANCELADO)
                VALUES (1, 77, 1, ?, 2, 'S', 'N')""", (PRODUTO,)),
        ])

    def test_compra_direta_com_mesmo_numero_e_fornecedor_fica_intocada(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            self.semear_compra_direta(pasta, None)
            consultas = [
                "SELECT COUNT(*) FROM EST005 WHERE NUMDOC = 'TESTE-101' AND FORNECEDOR = 10",
                'SELECT TRIM(CHAVENFE) FROM EST005 WHERE COMPRACONTADOR = 77',
                'SELECT QTDE FROM EST006 WHERE ITEMCOMPRACONTADOR = 77',
                f"SELECT ZTOTALESTOQUE FROM SP_CALCESTOQUE_LOJA(1, '01.01.3000', '01.01.1000', '{PRODUTO}')",
                'SELECT COUNT(*) FROM CP001',
            ]
            self.assertEqual(self.estado(pasta, 'auxiliar', consultas), [1, None, Decimal('2'), Decimal('2'), 0])
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['totais']['compras'], {'gravados': 1, 'ja_existentes': 1})
            esperado = [1, None, Decimal('2'), Decimal('2'), 2]
            self.assertEqual(self.estado(pasta, 'auxiliar', consultas), esperado)
            self.assertEqual(self.estado(pasta, 'principal', ['SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR = 101']), ['S'])
            self.assertEqual(executar_nas_copias(self.fdb, pasta, self.mapa)['totais']['compras']['gravados'], 0)
            self.assertEqual(self.estado(pasta, 'auxiliar', consultas), esperado)

    def test_mesma_chave_e_mesmo_documento_so_marcam_a_origem(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            chave = '1' * 44
            self.semear_compra_direta(pasta, chave)
            self.semear_auxiliar(pasta, [('UPDATE EST005 SET CHAVENFE = ? WHERE COMPRACONTADOR = 101', (chave,))],
                                 nome='principal.fdb')
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['totais']['compras'], {'gravados': 1, 'ja_existentes': 1})
            self.assertEqual(self.estado(pasta, 'principal', ['SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR = 101']), ['S'])
            self.assertEqual(self.estado(pasta, 'auxiliar', [
                "SELECT COUNT(*) FROM EST005 WHERE TIPONOTA = 'RV'",
                'SELECT QTDE FROM EST006 WHERE ITEMCOMPRACONTADOR = 77',
                "SELECT COUNT(*) FROM CP001 WHERE TIPODOCORIGEM = 'COMPR'",
                "SELECT COUNT(*) FROM BNC001 WHERE TIPODOCORIGEM = 'COMPR'",
            ]), [1, Decimal('2'), 0, 0])

    def test_documento_igual_com_chave_divergente_para_sem_gravacao(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            self.semear_compra_direta(pasta, '1' * 44)
            self.semear_auxiliar(pasta, [('UPDATE EST005 SET CHAVENFE = ? WHERE COMPRACONTADOR = 101', ('2' * 44,))],
                                 nome='principal.fdb')
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['situacao'], 'pendencias_sem_gravacao')
            self.assertEqual(resultado['pendencias'], [
                {'etapa': 'compras', 'origem': 101, 'motivo': 'chave_nfe_conflitante_na_compra_existente'},
            ])
            self.assertEqual(self.estado(pasta, 'principal', ['SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR = 101']), ['N'])
            self.assertEqual(self.estado(pasta, 'auxiliar', ['SELECT COMPRACONTADOR FROM EST005', 'SELECT COUNT(*) FROM CP001']), [77, 0])

    def test_mesma_chave_sem_mesmo_documento_nao_marca_a_origem(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta)
            chave = '1' * 44
            self.semear_compra_direta(pasta, chave)
            with closing(self.fdb.connect(dsn=str(pasta / 'principal.fdb'), user='SYSDBA', charset='UTF8',
                                          no_db_triggers=True)) as con:
                con.cursor().execute("UPDATE EST005 SET CHAVENFE = ?, NUMDOC = 'OUTRO' WHERE COMPRACONTADOR = 101", (chave,))
                con.commit()
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['situacao'], 'pendencias_sem_gravacao')
            self.assertEqual(resultado['pendencias'], [
                {'etapa': 'compras', 'origem': 101, 'motivo': 'chave_nfe_ja_presente_no_auxiliar'},
            ])
            self.assertEqual(self.estado(pasta, 'principal', ["SELECT REGIMPORT FROM EST005 WHERE COMPRACONTADOR = 101"]), ['N'])
            self.assertEqual(self.estado(pasta, 'auxiliar', ['SELECT COMPRACONTADOR FROM EST005', 'SELECT COUNT(*) FROM CP001']), [77, 0])

    def test_correspondencias_ambiguas_ficam_pendentes_sem_gravar(self):
        with criar_copias(self.modelo) as pasta:
            self.semear_origem(pasta, fornecedor_ja_importado=True)
            self.semear_auxiliar(pasta, [
                ('INSERT INTO CP003 (EMPRESA, FCONTADOR, CGC) VALUES (1, ?, ?)', (i, '00000000000000')) for i in (6, 7)
            ] + [('INSERT INTO EST043 (EMPRESA, FRETECONTADOR, TRANSPORTADORA, NUMDOC) VALUES (1, ?, 10, ?)',
                  (i, 'TESTE-CTE')) for i in (77, 78)])
            resultado = executar_nas_copias(self.fdb, pasta, self.mapa)
            self.assertEqual(resultado['situacao'], 'pendencias_sem_gravacao')
            self.assertEqual({p['motivo'] for p in resultado['pendencias']}, {'fornecedor_ambiguo', 'possivel_frete_duplicado_no_auxiliar'})
            self.assertEqual(self.estado(pasta, 'auxiliar', ['SELECT COUNT(*) FROM EST005', 'SELECT COUNT(*) FROM CP001']), [0, 0])
            self.assertEqual(self.estado(pasta, 'principal', ['SELECT REGIMPORT FROM EST043']), ['N'])

    def semear_venda_do_fluxo(self, auxiliar, chave_nfe):
        self.semear_origem(auxiliar.parent, nome='principal_teste.fdb')
        with closing(self.fdb.connect(dsn=str(auxiliar.with_name('principal_teste.fdb')), user='SYSDBA',
                                      charset='UTF8', no_db_triggers=True)) as con:
            cursor = con.cursor()
            cursor.execute('UPDATE EST005 SET CHAVENFE = ? WHERE EMPRESA = 1 AND COMPRACONTADOR = 101', (chave_nfe,))
            cursor.execute("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, TIPOVENDA, FINANCGERADO, CMCONTADOR,
                REGIMPORT, CANCELADO, DTVENDA, MOVIMENTAESTOQUE)
                VALUES (1, 200, 'VE', 'S', 2, 'N', 'N', ?, 'S')""", (datetime(2026, 11, 30, 12),))
            cursor.execute("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, QTDE, PRODUTO,
                TIPOVENDA, MOVESTOQUE, CANCELADO) VALUES (1, 200, 1, 1, ?, 'V', 'S', 'N')""", (PRODUTO,))
            con.commit()
        self.semear_auxiliar(auxiliar.parent, [
            ("INSERT INTO ZCONFIG008 (EMPRESA, CONFIGCONTA, VALOR) VALUES (1, 10011, '3')", ()),
            ("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO) VALUES (1, ?, 'SEM SALDO')", (PRODUTO,)),
        ], nome=auxiliar.name)

    def test_fluxo_compra_atualiza_estoque_antes_de_prever_e_confirmar_venda(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            chave = '1' * 44
            self.semear_venda_do_fluxo(auxiliar, chave)
            selecao = [{'venda_origem': 200}]
            sql_estoque = f"SELECT ZTOTALESTOQUE FROM SP_CALCESTOQUE_LOJA(1, '01.01.3000', '01.01.1000', '{PRODUTO}')"
            antes = self.estado(auxiliar.parent, 'auxiliar_teste', [sql_estoque, 'SELECT COUNT(*) FROM EST007'])
            self.assertEqual(antes, [Decimal('0'), 0])
            fluxo = preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, selecao)
            self.assertEqual(fluxo['situacao'], 'aguardando_confirmacao_das_vendas')
            self.assertEqual(fluxo['cadastros']['totais']['compras']['gravados'], 2)
            previa = fluxo['previa_vendas']
            self.assertEqual(previa['vendas'][0]['situacao'], 'apta')
            self.assertEqual(Decimal(previa['vendas'][0]['estoque_previsto'][0]['antes']), Decimal('1.25'))
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', [
                sql_estoque, 'SELECT COUNT(*) FROM EST007', "SELECT TRIM(CHAVENFE) FROM EST005 WHERE NUMDOC = 'TESTE-101'",
            ]), [Decimal('1.25'), 0, chave])
            self.assertEqual(self.estado(auxiliar.parent, 'principal_teste', ['SELECT REGIMPORT FROM EST007']), ['N'])

            relatorio = confirmar_lote_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'])
            self.assertEqual(relatorio['totais']['integradas'], 1)
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', [
                sql_estoque, 'SELECT COUNT(*) FROM EST007', 'SELECT CHAVENFCE FROM EST007',
            ]), [Decimal('0.25'), 1, None])
            self.assertEqual(confirmar_lote_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id']), relatorio)
            novo = preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, selecao)
            self.assertEqual(novo['cadastros']['totais']['compras']['gravados'], 0)
            self.assertEqual(novo['previa_vendas']['vendas'][0]['situacao'], 'ja_integrada')
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', [sql_estoque]), [Decimal('0.25')])

    def test_lote_completo_empresa_1_preserva_documentos_diretos_e_nao_duplica(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            pasta = auxiliar.parent
            self.semear_auxiliar(pasta, [
                ("UPDATE CP001 SET VLRPARCELA=CASE TIPODOCORIGEM WHEN 'COMPR' THEN 120 "
                 "WHEN 'COMCS' THEN 25 ELSE 150 END", ()),
                ("UPDATE BNC001 SET VALORMOV=CASE TIPODOCORIGEM WHEN 'COMPR' THEN 20 "
                 "WHEN 'COMCS' THEN 5 ELSE 50 END", ()),
                ("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, TIPOVENDA, FINANCGERADO, CMCONTADOR,
                    REGIMPORT, CANCELADO, DTVENDA, MOVIMENTAESTOQUE)
                    VALUES (1, 201, 'VE', 'S', 2, 'N', 'N', ?, 'S')""", (datetime(2026, 11, 30, 13),)),
                ("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, QTDE, PRODUTO,
                    TIPOVENDA, MOVESTOQUE, CANCELADO) VALUES (1, 201, 1, 2, ?, 'V', 'S', 'N')""", (PRODUTO,)),
            ], nome='principal_teste.fdb')
            self.semear_auxiliar(pasta, [
                ("""INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, NUMDOC, TIPONOTA, TIPONF, FORNECEDOR,
                    BAIXAESTOQUE, CANCELADO, DTCOMPRA, CLASSIFICACAO)
                    VALUES (1, 77, 'COMP-DIR', 'RV', 'EN', 10, 'S', 'N', ?, '1')""", (datetime(2026, 11, 29),)),
                ("""INSERT INTO EST006 (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA, PRODUTO, QTDE,
                    MOVESTOQUE, CANCELADO) VALUES (1, 77, 1, ?, 0.25, 'S', 'N')""", (PRODUTO,)),
                ("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, NUMDOC, TIPOVENDA, CHAVENFCE)
                    VALUES (1, 90, 'VENDA-DIR', 'VE', ?)""", ('2' * 44,)),
            ], nome=auxiliar.name)
            estoque = f"SELECT ZTOTALESTOQUE FROM SP_CALCESTOQUE_LOJA(1, '01.01.3000', '01.01.1000', '{PRODUTO}')"
            consultas = [estoque, "SELECT TRIM(DESCPRODUTO) FROM EST004", "SELECT COUNT(*) FROM CP003",
                         "SELECT COUNT(*) FROM EST005", "SELECT COUNT(*) FROM EST006", "SELECT COUNT(*) FROM EST022",
                         "SELECT COUNT(*) FROM EST043", "SELECT COUNT(*) FROM CP001",
                         "SELECT CAST(SUM(VLRPARCELA) AS NUMERIC(18,2)) FROM CP001",
                         "SELECT COUNT(*) FROM BNC001", "SELECT CAST(SUM(VALORMOV) AS NUMERIC(18,2)) FROM BNC001",
                         "SELECT COUNT(*) FROM EST007",
                         "SELECT COUNT(*) FROM EST008", "SELECT QTDE FROM EST006 WHERE ITEMCOMPRACONTADOR=77",
                         "SELECT TRIM(NUMDOC) FROM EST005 WHERE COMPRACONTADOR=77",
                         "SELECT TRIM(CHAVENFCE) FROM EST007 WHERE VENDACONTADOR=90",
                         "SELECT COUNT(*) FROM EST007 WHERE DOCORIGEMGERADO=201"]

            def estado():
                return self.estado(pasta, 'auxiliar_teste', consultas)

            def disparar(modo, quando, confirmar=False):
                return disparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, modo=modo,
                                            instante=quando, fim=quando.date(), parametros=config,
                                            confirmar_aptas=confirmar, publicar_pendencias=True)

            antes = estado()
            self.assertEqual(antes[0], Decimal('0.25'))
            config = {'IntegraAuto': 'S', 'TempoVerifica': '30', 'DataInicialVendas': '2026-11-30'}
            inicio = datetime(2026, 11, 30, 14, tzinfo=timezone(timedelta(hours=-3)))
            primeiro = disparar('automatico', inicio)
            self.assertEqual(primeiro['situacao'], 'aguardando_confirmacao_das_vendas')
            self.assertEqual(primeiro['cadastros']['marcacoes_origem'], 5)
            totais = primeiro['cadastros']['totais']
            self.assertEqual(totais['compras'], {'gravados': 2, 'ja_existentes': 0})
            self.assertEqual(totais['conhecimentos_transporte'], {'gravados': 1, 'ja_existentes': 0})
            previa = primeiro['previa_vendas']
            apta, pendente = previa['vendas']
            self.assertEqual((apta['venda_origem'], apta['situacao']), (200, 'apta'))
            self.assertEqual(Decimal(apta['estoque_previsto'][0]['antes']), Decimal('1.50'))
            self.assertEqual((pendente['venda_origem'], pendente['situacao'], pendente['motivo']),
                             (201, 'pendente_revisao', 'saldo_insuficiente'))
            self.assertEqual((Decimal(pendente['saldo']), Decimal(pendente['quantidade'])),
                             (Decimal('0.50'), Decimal('2')))
            pos_entradas = estado()
            self.assertEqual(pos_entradas, [Decimal('1.50'), 'IVB TESTE', 1, 3, 2, 1, 1, 3, Decimal('295'),
                                           3, Decimal('75'), 1, 0, *antes[13:16], 0])

            snapshot = pasta / 'divergencias-web.json'
            publicado = json.loads(snapshot.read_text(encoding='utf-8'))
            self.assertEqual([v['venda'] for v in publicado['vendas']], [201])
            self.assertEqual(publicado['vendas'][0]['cm'], 2)
            with self.assertRaisesRegex(ValueError, 'resultado da execucao mudou'):
                confirmar_execucao_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'],
                                          parametros=config, relatorio_gerado_em='relatorio anterior')
            self.assertEqual(estado(), pos_entradas)
            resultado = confirmar_execucao_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'],
                                                 parametros=config, relatorio_gerado_em=publicado['gerado_em'])
            self.assertEqual((resultado['totais']['integradas'], resultado['totais']['pendentes']), (1, 1))
            self.assertEqual([v['venda'] for v in json.loads(snapshot.read_text(encoding='utf-8'))['vendas']], [201])
            pos_vendas = estado()
            self.assertEqual(pos_vendas, [Decimal('0.50'), *pos_entradas[1:11], 2, 1, *antes[13:16], 0])
            self.assertEqual(antes[13:16], [Decimal('0.25'), 'COMP-DIR', '2' * 44])
            self.assertEqual(self.estado(pasta, 'principal_teste', [
                'SELECT REGIMPORT FROM EST007 WHERE VENDACONTADOR=200',
                'SELECT REGIMPORT FROM EST007 WHERE VENDACONTADOR=201',
            ]), ['S', 'N'])
            self.assertEqual(confirmar_execucao_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'],
                                                      parametros=config), resultado)

            for modo, minutos in (('manual', 1), ('automatico', 30)):
                repeticao = disparar(modo, inicio + timedelta(minutes=minutos), confirmar=True)
                self.assertEqual(repeticao['situacao'], 'sem_vendas_aptas')
                self.assertEqual(repeticao['cadastros']['marcacoes_origem'], 0)
                self.assertEqual(repeticao['previa_vendas']['vendas'][0]['venda_origem'], 201)
                self.assertEqual(estado(), pos_vendas)

    def test_fluxo_para_antes_de_vendas_se_entrada_tem_chave_nfe_repetida(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            chave = '1' * 44
            self.semear_venda_do_fluxo(auxiliar, chave)
            self.semear_auxiliar(auxiliar.parent, [
                ("INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, CHAVENFE) VALUES (1, 77, ?)", (chave,)),
            ], nome=auxiliar.name)
            fluxo = preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, [{'venda_origem': 200}])
            self.assertEqual(fluxo['situacao'], 'entradas_pendentes')
            self.assertEqual(fluxo['cadastros']['pendencias'][0]['motivo'], 'chave_nfe_ja_presente_no_auxiliar')
            self.assertIsNone(fluxo['previa_vendas'])
            self.assertFalse(list(auxiliar.parent.glob('lote-*')))
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [0])

    def test_selecao_automatica_aplica_corte_e_criterios_do_ivb(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            with closing(self.fdb.connect(dsn=str(auxiliar.with_name('principal_teste.fdb')), user='SYSDBA',
                                          charset='UTF8', no_db_triggers=True)) as con:
                sql = """INSERT INTO EST007 (EMPRESA, VENDACONTADOR, DTVENDA, TIPOVENDA, CMCONTADOR,
                    FINANCGERADO, CANCELADO, REGIMPORT, REGDISAB) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"""
                dia = datetime(2026, 11, 30, 23, 59, 59)
                extras = [
                    (1, 201, datetime(2026, 11, 29, 23, 59), 'VE', 2, 'S', 'N', 'N', 'N'),
                    (1, 202, datetime(2026, 12, 1), 'VE', 2, 'S', 'N', 'N', 'N'),
                    (1, 203, dia, 'VE', 9, 'S', 'N', 'N', 'N'),
                    (1, 204, dia, 'VE', 2, 'N', 'N', 'N', 'N'),
                    (1, 205, dia, 'VE', 2, 'S', 'S', 'N', 'N'),
                    (1, 206, dia, 'VE', 2, 'S', 'N', 'S', 'S'),
                    (1, 207, dia, 'OR', 2, 'S', 'N', 'N', 'N'),
                    (2, 208, dia, 'VE', 2, 'S', 'N', 'N', 'N'),
                    (1, 209, dia, 'VE', 3, 'S', 'N', 'N', 'N'),
                    (1, 210, dia, 'VE', 12, 'S', 'N', 'N', 'N'),
                ]
                with closing(con.cursor()) as cur:
                    cur.executemany(sql, extras)
                    for numero in (209, 210):
                        cur.execute("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA,
                            QTDE, PRODUTO, TIPOVENDA, MOVESTOQUE, CANCELADO)
                            VALUES (1, ?, 1, 1, ?, 'V', 'S', 'N')""", (numero, PRODUTO))
                con.commit()
            fim = date(2026, 11, 30)
            with self.assertRaisesRegex(ValueError, 'data final'):
                preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, fim=date(2026, 11, 29))
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST005']), [0])
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim),
                             [{'venda_origem': n} for n in (200, 209, 210)])
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim,
                                                    parametros={'DataInicialVendas': '2026-11-29'}),
                             [{'venda_origem': n} for n in (200, 201, 209, 210)])
            with self.assertRaisesRegex(ValueError, 'DataInicialVendas'):
                selecionar_vendas_teste(self.fdb, auxiliar, fim, parametros={'DataInicialVendas': '2026-02-29'})
            fluxo = preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, fim=fim)
            previa = fluxo['previa_vendas']
            self.assertEqual([(v['venda_origem'], v['situacao']) for v in previa['vendas']], [
                (200, 'apta'), (209, 'pendente_revisao'), (210, 'pendente_revisao'),
            ])
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [0])
            confirmar_lote_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'])
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim),
                             [{'venda_origem': n} for n in (209, 210)])

    def test_parametros_de_vendas_sao_os_mesmos_na_selecao_e_na_confirmacao(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            with closing(self.fdb.connect(dsn=str(auxiliar.with_name('principal_teste.fdb')), user='SYSDBA',
                                          charset='UTF8', no_db_triggers=True)) as con:
                con.cursor().execute("""UPDATE EST007 SET TIPOVENDA = 'OR', CMCONTADOR = 9, FINANCGERADO = 'N'
                    WHERE EMPRESA = 1 AND VENDACONTADOR = 200""")
                con.commit()
            fim = date(2026, 11, 30)
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim), [])
            config = {'TipoVenda': 'OR', 'TiposReceb': '09, 9', 'SometeFinanceiroGerado': 'N'}
            sem_filtro_cm = {**config, 'FiltroReceb': 'N', 'TiposReceb': ''}
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim, parametros=sem_filtro_cm),
                             [{'venda_origem': 200}])
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim, parametros={**config, 'TiposReceb': '2'}), [])
            self.assertEqual(selecionar_vendas_teste(self.fdb, auxiliar, fim,
                                                    parametros={**config, 'SometeFinanceiroGerado': 'S'}), [])
            with self.assertRaisesRegex(ValueError, 'ImportarVBStatusCancelado'):
                preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, fim=fim,
                                     parametros={**config, 'ImportarVBStatusCancelado': 'S'})
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST005']), [0])

            fluxo = preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, fim=fim, parametros=config)
            previa = fluxo['previa_vendas']
            self.assertEqual(previa['parametros_vendas']['TiposReceb'], '9')
            self.assertEqual(previa['vendas'][0]['situacao'], 'apta')
            with self.assertRaisesRegex(ValueError, 'nova previa'):
                confirmar_lote_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'], parametros=sem_filtro_cm)
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [0])
            resultado = confirmar_lote_teste(self.fdb, auxiliar, self.mapa_vendas, previa['lote_id'], parametros=config)
            self.assertEqual(resultado['totais']['integradas'], 1)
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT CMCONTADOR FROM EST007']), [9])

    def test_fluxo_respeita_opcionais_e_data_manual(self):
        with ZipFile(JAR) as jar:
            mapa = mapear(jar, incluir_opcionais=True)
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            with closing(self.fdb.connect(dsn=str(auxiliar.with_name('principal_teste.fdb')), user='SYSDBA',
                                          charset='UTF8', no_db_triggers=True)) as con:
                with closing(con.cursor()) as cur:
                    cur.execute("INSERT INTO REP001 (EMPRESA, FUNCCONTADOR, NOMEFUNC, REGIMPORT, REGDISAB) "
                                "VALUES (1, 41, 'TESTE', 'N', 'S')")
                    cur.execute("INSERT INTO BNC014 (EMPRESA, IDENTCONTADOR, DESCIDENT) VALUES (1, 41, 'TESTE')")
                con.commit()
            config = {'ImportFuncionarios': 'S', 'DataInicialVendas': '2026-12-01'}
            selecao = [{'venda_origem': 200}]
            with self.assertRaisesRegex(ValueError, 'Faltam contratos.*REP001'):
                preparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, selecao, parametros=config)
            consultas = ['SELECT COUNT(*) FROM EST005', 'SELECT COUNT(*) FROM REP001', 'SELECT COUNT(*) FROM BNC014']
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', consultas), [0, 0, 0])
            fluxo = preparar_fluxo_teste(self.fdb, auxiliar, mapa, self.mapa_vendas, selecao, parametros=config)
            self.assertEqual(fluxo['situacao'], 'sem_vendas_aptas')
            self.assertEqual(fluxo['previa_vendas']['vendas'][0]['motivo'], 'venda_fora_da_data_inicial')
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', consultas), [2, 1, 0])

    def test_executor_com_config_salva_integra_aptas_e_preserva_pendentes(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            self.semear_auxiliar(auxiliar.parent, [
                ("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, TIPOVENDA, FINANCGERADO, CMCONTADOR,
                     REGIMPORT, CANCELADO, DTVENDA, MOVIMENTAESTOQUE)
                     VALUES (1, 201, 'VE', 'S', 2, 'N', 'N', ?, 'S')""", (datetime(2026, 11, 30, 13),)),
                ("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, QTDE, PRODUTO,
                     TIPOVENDA, MOVESTOQUE, CANCELADO) VALUES (1, 201, 1, 2, ?, 'V', 'S', 'N')""", (PRODUTO,)),
            ], nome='principal_teste.fdb')
            inicio = datetime(2026, 11, 30, 14, tzinfo=timezone(timedelta(hours=-3)))
            parametros = {'TipoVenda': 'VE', 'FiltroReceb': 'S', 'TiposReceb': '2,3,12',
                          'SometeFinanceiroGerado': 'S', 'DataInicialVendas': '2026-11-30',
                          'ImportFuncionarios': 'N', 'ImportCaixaBanco': 'N', 'ImportTipoMovimetacao': 'N',
                          'IntegraAuto': 'S', 'TempoVerifica': '30'}
            with patch('executar_ivb_homologacao.ler_configuracao', return_value=parametros) as leitura:
                def rodar(modo, minutos=0):
                    return executar_config_salva(self.fdb, 'php.exe', JAR, auxiliar, modo=modo,
                                                 instante=inicio + timedelta(minutes=minutos), fim=inicio.date())

                primeiro = rodar('automatico')
                self.assertIs(primeiro['gravacao_producao'], False)
                self.assertEqual(primeiro['vendas']['totais']['integradas'], 1)
                self.assertEqual(primeiro['vendas']['totais']['pendentes'], 1)
                self.assertEqual(primeiro['vendas']['vendas'][1]['motivo'], 'saldo_insuficiente')
                self.assertEqual(rodar('automatico', 29)['situacao'], 'aguardando_intervalo')
                self.assertEqual(rodar('manual', 29)['situacao'], 'sem_vendas_aptas')
                self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [1])
                self.assertEqual(leitura.call_count, 3)

    def test_modo_continuo_registra_execucoes_e_para_se_recuperacao_pendente(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            inicio = datetime(2026, 11, 30, 14, tzinfo=timezone(timedelta(hours=-3)))
            relogio = iter(inicio + timedelta(minutes=n) for n in (0, 29, 30, 31))
            eventos, pausas = [], []

            def aguardar(segundos):
                pausas.append(segundos)
                if len(pausas) == 3:
                    (auxiliar.parent / 'confirmacao_pendente.json').write_text('{}', encoding='utf-8')

            parametros = {'IntegraAuto': 'S', 'TempoVerifica': '30'}
            with patch('executar_ivb_homologacao.ler_configuracao', return_value=parametros) as leitura:
                acompanhar(self.fdb, 'php.exe', JAR, auxiliar, emitir=eventos.append,
                           aguardar=aguardar, relogio=lambda: next(relogio))
                self.assertEqual(leitura.call_count, 4)
            self.assertEqual([e['situacao'] for e in eventos], [
                'concluido_em_homologacao', 'aguardando_intervalo', 'sem_vendas_pendentes', 'recuperacao_pendente',
            ])
            self.assertEqual(eventos[0]['vendas']['totais']['integradas'], 1)
            self.assertEqual(pausas, [60, 60, 60])
            self.assertEqual(len(list(auxiliar.parent.glob('relatorio-ivb-*.json'))), 3)
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [1])

    def test_automatico_e_manual_usam_mesmo_fluxo_sem_mudar_a_cadencia(self):
        with criar_auxiliar_teste(self.modelo) as auxiliar:
            self.semear_venda_do_fluxo(auxiliar, '1' * 44)
            inicio = datetime(2026, 11, 30, 13, tzinfo=timezone(timedelta(hours=-3)))
            config = {'IntegraAuto': 'S', 'TempoVerifica': '30', 'DataInicialVendas': '2026-11-29'}

            def disparar(modo, minuto=0, parametros=config):
                return disparar_fluxo_teste(self.fdb, auxiliar, self.mapa, self.mapa_vendas, modo=modo,
                                            instante=inicio + timedelta(minutes=minuto), fim=inicio.date(),
                                            parametros=parametros)

            self.assertEqual(disparar('automatico', parametros=None)['situacao'], 'automatico_desativado')
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST005']), [0])
            primeiro = disparar('automatico')
            self.assertEqual(primeiro['situacao'], 'aguardando_confirmacao_das_vendas')
            self.assertEqual(primeiro['cadastros']['totais']['compras']['gravados'], 2)
            self.assertEqual(primeiro['previa_vendas']['parametros_vendas']['DataInicialVendas'], '2026-11-29')
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', ['SELECT COUNT(*) FROM EST007']), [0])
            lote = primeiro['previa_vendas']['lote_id']
            with trava_execucao_teste(auxiliar):
                self.assertEqual(disparar('manual', 10)['situacao'], 'execucao_em_andamento')
                self.assertEqual(disparar('automatico', 30)['situacao'], 'execucao_em_andamento')
                with self.assertRaises(ExecucaoIvbOcupada):
                    confirmar_execucao_teste(self.fdb, auxiliar, self.mapa_vendas, lote)
            relatorio = confirmar_execucao_teste(self.fdb, auxiliar, self.mapa_vendas, lote, parametros=config)
            self.assertEqual(relatorio['totais']['integradas'], 1)

            manual = disparar('manual', 10)
            self.assertEqual(manual['situacao'], 'sem_vendas_pendentes')
            self.assertEqual(manual['cadastros']['totais']['compras']['gravados'], 0)
            self.assertEqual(disparar('automatico', 29), {
                'modo': 'automatico', 'situacao': 'aguardando_intervalo', 'espera_segundos': 60,
            })
            automatico = disparar('automatico', 30)
            self.assertEqual(automatico['situacao'], 'sem_vendas_pendentes')
            self.assertEqual(self.estado(auxiliar.parent, 'auxiliar_teste', [
                'SELECT COUNT(*) FROM EST005', 'SELECT COUNT(*) FROM EST007',
            ]), [2, 1])


if __name__ == '__main__':
    unittest.main()
