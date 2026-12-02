"""Exercise both least-privilege scripts only on disposable Firebird copies."""

import unittest
from contextlib import closing
from pathlib import Path

import test_carga_ivb_esquema_armazem as modelo
import conector_prontidao_ivb as conector
from gerar_previa_cadastros_ivb import CADASTROS
from homologar_cadastros_ivb import criar_copias
from unittest.mock import patch


@unittest.skipUnless(modelo.DLL and modelo.MODELO and modelo.JAR, 'Requer Firebird isolado e modelo de homologacao.')
class PermissoesPreviaCadastrosTest(unittest.TestCase):
    def test_views_expoem_so_chaves_autorizadas_e_nao_permitem_escrita(self):
        fixture = modelo.CargaIvbEsquemaArmazemTest
        fixture.setUpClass()
        scripts = Path(__file__).resolve().parents[1]
        usuarios = {'principal': 'SD_IVB_ORIGEM_RO', 'auxiliar': 'SD_IVB_AUX_RO'}
        esperados = {'principal': {'000001'}, 'auxiliar': {'000001', '000002'}}

        with criar_copias(fixture.modelo) as pasta:
            for lado, usuario in usuarios.items():
                with self.subTest(lado=lado):
                    arquivo = str(pasta / f'{lado}.fdb')

                    def conectar(conta):
                        return fixture.fdb.connect(dsn=arquivo, user=conta, charset='UTF8', no_db_triggers=True)

                    with closing(conectar('SYSDBA')) as con, closing(con.cursor()) as cur:
                        for empresa, codigo in ((1, '000001'), (1, '000002'), (2, '000003')):
                            cur.execute(
                                """INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT)
                                   VALUES (?, ?, 'NAO EXIBIR', 'N')""",
                                (empresa, codigo),
                            )
                        cur.execute("UPDATE EST004 SET REGIMPORT = 'S', REGDISAB = 'S' "
                                    "WHERE EMPRESA = 1 AND CODPRODUTO = '000002'")
                        cur.execute("SELECT REGIMPORT FROM EST004 WHERE EMPRESA = 1 AND CODPRODUTO = '000002'")
                        self.assertEqual(cur.fetchone()[0].strip(), 'S')
                        cur.execute('CREATE ROLE SD_TESTE_IDENT SET SYSTEM PRIVILEGES TO IGNORE_DB_TRIGGERS')
                        cur.execute(f'GRANT DEFAULT SD_TESTE_IDENT TO USER {usuario}')
                        script = scripts / f'previa_ivb_cadastros_{lado}_empresa_1.sql'
                        sql = '\n'.join(linha for linha in script.read_text(encoding='ascii').splitlines()
                                        if not linha.startswith('--'))
                        for comando in (trecho.strip() for trecho in sql.split(';')):
                            if comando and comando not in ('COMMIT', 'SET AUTODDL OFF'):
                                cur.execute(comando)
                        con.commit()

                    with closing(conectar(usuario)) as con, closing(con.cursor()) as cur:
                        for tabela, (chaves, _) in CADASTROS.items():
                            cur.execute(f'SELECT * FROM SD_IVB_CAD_E1_{tabela}')
                            self.assertEqual(tuple(c[0] for c in cur.description), chaves)
                            if tabela == 'EST004':
                                self.assertEqual({linha[0].strip() for linha in cur.fetchall()}, esperados[lado])
                        with self.assertRaisesRegex(fixture.fdb.DatabaseError, 'permission'):
                            cur.execute('SELECT CODPRODUTO FROM EST004')
                        with self.assertRaisesRegex(fixture.fdb.DatabaseError, 'permission'):
                            cur.execute("UPDATE SD_IVB_CAD_E1_EST004 SET CODPRODUTO = '000004'")

                    def transmitir(acao, dados):
                        lote = '1' * 32
                        if acao == 'manifesto':
                            return {'empresa': 1, 'lado': lado, 'lote': {'id': lote, 'tabelas': ['EST004']}}
                        self.assertEqual(dados['id'], lote)
                        self.assertTrue(dados['somente_leitura'])
                        self.assertEqual(set(dados['tabelas']['EST004']), esperados[lado])
                        return {'empresa': 1, 'lado': lado, 'id': lote, 'somente_leitura': True}

                    with patch.object(conector, 'BANCOS', {lado: ('localhost', arquivo)}):
                        resultado = conector.conferir_cadastros(lado, lambda _: conectar(usuario), transmitir)
                    self.assertEqual(resultado['chaves_enviadas'], len(esperados[lado]))

if __name__ == '__main__':
    unittest.main()
