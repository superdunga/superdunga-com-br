"""Opt-in Firebird smoke tests. Only newly created temporary embedded DBs are used."""

import os
import tempfile
import unittest
from decimal import Decimal
from pathlib import Path

import test_montar_carga_ivb
from compilar_carga_ivb import compilar
from montar_carga_ivb import montar_compra
from planejar_reservas_ivb import descrever_consultas, numerar_para_teste


DLL = os.getenv('IVB_FIREBIRD_TEST_DLL')


@unittest.skipUnless(DLL, 'Informe IVB_FIREBIRD_TEST_DLL para rodar os testes Firebird isolados.')
class CargaIvbFirebirdIsoladoTest(unittest.TestCase):
    def setUp(self):
        import fdb

        self.fdb = fdb
        fdb.load_api(str(Path(DLL).resolve(strict=True)))
        self.pasta = tempfile.TemporaryDirectory(prefix='sd-ivb-sintetico-')
        self.addCleanup(self.pasta.cleanup)
        self.origem = self.criar('principal.fdb')
        self.destino = self.criar('auxiliar.fdb')
        self.origem.execute_immediate('''
            CREATE TABLE EST005 (EMPRESA INTEGER NOT NULL, COMPRACONTADOR INTEGER NOT NULL,
                REGIMPORT CHAR(1), REGDISAB CHAR(1), PRIMARY KEY (EMPRESA, COMPRACONTADOR))
        ''')
        self.origem.commit()
        self.origem.execute_immediate("INSERT INTO EST005 VALUES (1, 50, 'N', 'N')")
        self.origem.commit()
        for sql in (
            '''CREATE TABLE EST005 (EMPRESA INTEGER NOT NULL, COMPRACONTADOR INTEGER NOT NULL, FORNECEDOR INTEGER,
                   TIPONOTA CHAR(2), NUMDOC VARCHAR(20), PRIMARY KEY (EMPRESA, COMPRACONTADOR))''',
            '''CREATE TABLE EST006 (EMPRESA INTEGER NOT NULL, ITEMCOMPRACONTADOR INTEGER NOT NULL,
                   COMPRACONTA INTEGER NOT NULL, PRODUTO VARCHAR(6), QTDE NUMERIC(12, 2) CHECK (QTDE > 0),
                   PRIMARY KEY (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA),
                   FOREIGN KEY (EMPRESA, ITEMCOMPRACONTADOR) REFERENCES EST005 (EMPRESA, COMPRACONTADOR))''',
            '''CREATE TABLE CP001 (EMPRESA INTEGER NOT NULL, CPCONTADOR INTEGER NOT NULL, TIPODOCORIGEM VARCHAR(5),
                   NUMDOCORIGEM INTEGER, PRIMARY KEY (EMPRESA, CPCONTADOR))''',
            '''CREATE TABLE BNC001 (EMPRESA INTEGER NOT NULL, MOVCONTADOR INTEGER NOT NULL, TIPODOCORIGEM VARCHAR(5),
                   NUMDOCORIGEM INTEGER CHECK (NUMDOCORIGEM > 0), PRIMARY KEY (EMPRESA, MOVCONTADOR))''',
            '''CREATE TABLE ESTOQUE_TESTE (PRODUTO VARCHAR(6) PRIMARY KEY, SALDO NUMERIC(12, 2))''',
        ):
            self.destino.execute_immediate(sql)
            self.destino.commit()
        self.destino.execute_immediate('''
            CREATE TRIGGER SOMAR_ESTOQUE_TESTE FOR EST006 ACTIVE AFTER INSERT POSITION 0 AS
            BEGIN UPDATE ESTOQUE_TESTE SET SALDO = SALDO + NEW.QTDE WHERE PRODUTO = NEW.PRODUTO; END
        ''')
        self.destino.commit()
        self.destino.execute_immediate("INSERT INTO ESTOQUE_TESTE VALUES ('000001', 0)")
        self.destino.execute_immediate("INSERT INTO EST005 VALUES (1, 99, 2, 'RV', 'ANTIGA')")
        self.destino.execute_immediate("INSERT INTO EST005 VALUES (2, 999, 2, 'RV', 'OUTRA')")
        self.destino.commit()

    def criar(self, nome):
        caminho = Path(self.pasta.name) / nome
        db = self.fdb.create_database(dsn=str(caminho), user='SYSDBA', password='IvbApenasFixture')
        self.addCleanup(db.close)
        return db

    def plano(self, quantidade='0.25'):
        casos = test_montar_carga_ivb.MontarCargaIvbTest()
        casos.setUp()
        casos.mapa['financeiro_compra']['CP001']['chave'] = ['EMPRESA', 'CPCONTADOR']
        casos.mapa['financeiro_compra']['BNC001']['chave'] = ['EMPRESA', 'MOVCONTADOR']
        compra = montar_compra(casos.mapa, casos.nota, [{**casos.itens[0], 'QTDE': quantidade}], casos.fornecedores,
                               '123', [], casos.financeiro('COMPR', 50))
        return casos.mapa, {'gravacao_habilitada': False, 'etapas': [
            {'etapa': 'cadastros', 'registros': []}, {'etapa': 'compras', 'registros': [compra]},
            {'etapa': 'conhecimentos_transporte', 'registros': []},
        ]}

    def tpb(self, tabelas):
        tpb = self.fdb.TPB()
        tpb.lock_resolution = self.fdb.isc_tpb_nowait
        for tabela in tabelas:
            tpb.table_reservation[tabela] = (self.fdb.isc_tpb_protected, self.fdb.isc_tpb_lock_write)
        return tpb

    def preparar_no_auxiliar(self, quantidade='0.25'):
        mapa, plano = self.plano(quantidade)
        numeracao = descrever_consultas(plano)
        self.destino.begin(tpb=self.tpb(numeracao['tabelas_a_reservar']))
        cursor = self.destino.cursor()
        maximos = {tabela: cursor.execute(c['sql'], c['parametros']).fetchone()[0]
                   for tabela, c in numeracao['consultas'].items()}
        reservas = numerar_para_teste(plano, maximos)
        compra = compilar(mapa, plano, reservas)['etapas'][1]['registros'][0]
        return cursor, compra

    def test_reserva_sem_espera_rejeita_segunda_execucao(self):
        segunda = self.fdb.connect(dsn=str(Path(self.pasta.name) / 'auxiliar.fdb'), user='SYSDBA', password='IvbApenasFixture')
        self.addCleanup(segunda.close)
        self.preparar_no_auxiliar()
        with self.assertRaisesRegex(self.fdb.DatabaseError, 'lock conflict on no wait transaction'):
            segunda.begin(tpb=self.tpb(('EST005',)))
        self.destino.rollback()
        segunda.begin(tpb=self.tpb(('EST005',)))
        segunda.rollback()

    def test_compra_atualiza_estoque_e_origem_so_depois_do_commit(self):
        cursor, compra = self.preparar_no_auxiliar()
        for comando in compra['auxiliar']:
            cursor.execute(comando['sql'], comando['parametros'])
        self.assertEqual(self.origem.cursor().execute('SELECT REGIMPORT FROM EST005').fetchone()[0], 'N')
        self.origem.rollback()
        self.destino.commit()
        cursor = self.destino.cursor()
        self.assertEqual(cursor.execute('SELECT ITEMCOMPRACONTADOR FROM EST006').fetchone()[0], 100)
        self.assertEqual(cursor.execute('SELECT NUMDOCORIGEM FROM CP001').fetchone()[0], 100)
        self.assertEqual(cursor.execute('SELECT NUMDOCORIGEM FROM BNC001').fetchone()[0], 50)
        self.assertEqual(cursor.execute('SELECT SALDO FROM ESTOQUE_TESTE').fetchone()[0], Decimal('0.25'))
        marca = compra['origem_apos_commit_auxiliar']
        self.origem.cursor().execute(marca['sql'], marca['parametros'])
        self.origem.commit()
        self.assertEqual(self.origem.cursor().execute('SELECT REGIMPORT FROM EST005').fetchone()[0], 'S')

    def test_falha_no_item_reverte_cabecalho_e_nao_marca_origem(self):
        cursor, compra = self.preparar_no_auxiliar(quantidade='-1')
        with self.assertRaises(self.fdb.DatabaseError):
            for comando in compra['auxiliar']:
                cursor.execute(comando['sql'], comando['parametros'])
        self.destino.rollback()
        c = self.destino.cursor()
        self.assertEqual(c.execute('SELECT MAX(COMPRACONTADOR) FROM EST005 WHERE EMPRESA=1').fetchone()[0], 99)
        self.assertEqual(c.execute('SELECT COUNT(*) FROM CP001').fetchone()[0], 0)
        self.assertEqual(c.execute('SELECT SALDO FROM ESTOQUE_TESTE').fetchone()[0], Decimal('0'))
        self.assertEqual(self.origem.cursor().execute('SELECT REGIMPORT FROM EST005').fetchone()[0], 'N')

    def test_falha_financeira_reverte_inclusive_estoque_ja_movimentado(self):
        cursor, compra = self.preparar_no_auxiliar()
        for comando in compra['auxiliar'][:-1]:
            cursor.execute(comando['sql'], comando['parametros'])
        self.assertEqual(cursor.execute('SELECT SALDO FROM ESTOQUE_TESTE').fetchone()[0], Decimal('0.25'))
        bnc = compra['auxiliar'][-1]
        self.assertTrue(bnc['sql'].startswith('UPDATE OR INSERT INTO BNC001'))
        tipo_doc, _, empresa, contador = bnc['parametros']
        with self.assertRaises(self.fdb.DatabaseError):
            cursor.execute(bnc['sql'], (tipo_doc, -1, empresa, contador))
        self.destino.rollback()
        c = self.destino.cursor()
        self.assertEqual(c.execute('SELECT SALDO FROM ESTOQUE_TESTE').fetchone()[0], Decimal('0'))
        self.assertEqual(c.execute('SELECT COUNT(*) FROM EST006').fetchone()[0], 0)
        self.assertEqual(c.execute('SELECT COUNT(*) FROM CP001').fetchone()[0], 0)
        self.assertEqual(self.origem.cursor().execute('SELECT REGIMPORT FROM EST005').fetchone()[0], 'N')


if __name__ == '__main__':
    unittest.main()
