"""Verify the production preparation contract without production credentials or endpoints."""

import unittest
from contextlib import closing
from datetime import date
from pathlib import Path

import test_carga_ivb_esquema_armazem as modelo
from executor_ivb_armazem import FORMATO, executar, ler_identidade
from homologar_vendas_ivb import criar_auxiliar_teste
from parametros_entradas_ivb import PARAMETROS_ENTRADAS
from parametros_vendas_ivb import PADRAO_VENDAS


def perfil():
    parametros = {k: v for k, v in PADRAO_VENDAS.items() if k != 'ImportarVBStatusCancelado'}
    parametros.update(dict.fromkeys(PARAMETROS_ENTRADAS, 'S'))
    parametros.update(ImportCaixaBanco='N', ImportFuncionarios='N', ImportTipoMovimetacao='N',
                      IntegraAuto='N', TempoVerifica='30', DataInicialVendas='2026-11-30')
    return {'formato': FORMATO, 'empresa': 1, 'gravacao_producao': False, 'parametros': parametros}


class ExecutorIvbArmazemTest(unittest.TestCase):
    def test_perfil_ou_acao_fora_do_escopo_falham_antes_de_conectar(self):
        def conectar(_):
            self.fail('Tentou conectar apesar do bloqueio.')

        arquivos = {'principal': 'a', 'auxiliar': 'b'}
        for alteracao in ({'empresa': 4}, {'empresa': True}, {'gravacao_producao': True},
                          {'dsn': 'nao-permitido'}, {'identidades': {'principal': 'a' * 64, 'auxiliar': 'a' * 64}}):
            with self.subTest(alteracao=alteracao), self.assertRaises(ValueError):
                executar(conectar, arquivos, {**perfil(), **alteracao}, 'identificar', None)
        auto = perfil()
        auto['parametros']['IntegraAuto'] = 'S'
        with self.assertRaisesRegex(ValueError, 'IntegraAuto=N'):
            executar(conectar, arquivos, auto, 'identificar', None)
        with self.assertRaisesRegex(ValueError, 'somente leitura'):
            executar(conectar, arquivos, perfil(), 'confirmar', None)
        with self.assertRaisesRegex(ValueError, 'identidades'):
            executar(conectar, arquivos, perfil(), 'conferir', date(2026, 11, 30), hoje=date(2026, 12, 1))

    @unittest.skipUnless(modelo.DLL and modelo.MODELO and modelo.JAR, 'Requer Firebird de teste e JAR.')
    def test_conferencia_somente_leitura_com_par_e_fila_realistas(self):
        classe = modelo.CargaIvbEsquemaArmazemTest
        classe.setUpClass()
        fixture = classe()
        with criar_auxiliar_teste(fixture.modelo) as auxiliar:
            fixture.semear_venda_do_fluxo(auxiliar, '1' * 44)
            arquivos = {'principal': str(auxiliar.with_name('principal_teste.fdb')), 'auxiliar': str(auxiliar)}

            def abrir(lado, usuario, *, suprimir_gatilhos=True):
                return fixture.fdb.connect(dsn=arquivos[lado], user=usuario, charset='UTF8',
                                           no_db_triggers=suprimir_gatilhos)

            scripts = Path(__file__).resolve().parents[1]

            def aplicar_script(cur, nome):
                linhas = (l.removeprefix('-- ') if l.startswith('-- GRANT SELECT') else l
                          for l in (scripts / nome).read_text(encoding='ascii').splitlines())
                sql = '\n'.join(l for l in linhas if not l.startswith('--'))
                for comando in sql.split(';'):
                    if comando.strip() and comando.strip() != 'COMMIT':
                        cur.execute(comando)

            with closing(abrir('principal', 'SYSDBA')) as con, closing(con.cursor()) as cur:
                cur.execute("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, TIPOVENDA, FINANCGERADO, CMCONTADOR,
                    REGIMPORT, CANCELADO, DTVENDA, MOVIMENTAESTOQUE)
                    VALUES (2, 201, 'VE', 'S', 2, 'N', 'N', TIMESTAMP '2026-11-30 12:00:00', 'S')""")
                aplicar_script(cur, 'prontidao_ivb_views_empresa_1.sql')
                con.commit()

            with closing(abrir('auxiliar', 'SYSDBA')) as con, closing(con.cursor()) as cur:
                aplicar_script(cur, 'prontidao_ivb_auxiliar_empresa_1.sql')
                con.commit()

            def conectar(lado):
                usuario = 'SD_IVB_ORIGEM_RO' if lado == 'principal' else 'SD_IVB_AUX_RO'
                return abrir(lado, usuario)

            with closing(conectar('principal')) as con, closing(con.cursor()) as cur:
                self.assertEqual(cur.execute('SELECT EMPRESA FROM SD_IVB_E1_EST007').fetchall(), [(1,)])
                with self.assertRaisesRegex(fixture.fdb.DatabaseError, 'permission'):
                    cur.execute('SELECT COUNT(*) FROM EST007')
                with self.assertRaisesRegex(fixture.fdb.DatabaseError, 'permission'):
                    cur.execute("UPDATE SD_IVB_E1_EST007 SET REGIMPORT = 'S'")
            with closing(conectar('auxiliar')) as con, closing(con.cursor()) as cur:
                with self.assertRaisesRegex(fixture.fdb.DatabaseError, 'permission'):
                    cur.execute('SELECT COUNT(*) FROM EST007')

            cfg = perfil()
            cfg['parametros'].update(ImportCaixaBanco='S', ImportFuncionarios='S', ImportTipoMovimetacao='S')
            ident = executar(conectar, arquivos, cfg, 'identificar', None)
            self.assertNotEqual(ident['identidades']['principal'], ident['identidades']['auxiliar'])
            cfg['identidades'] = ident['identidades']
            args = (conectar, arquivos, cfg, 'conferir', date(2026, 11, 30))
            relatorio = executar(*args, jar=modelo.JAR, hoje=date(2026, 12, 1))
            self.assertTrue(relatorio['somente_leitura'])
            self.assertFalse(relatorio['gravacao_producao'])
            contagem = relatorio['candidatos_na_origem']
            self.assertEqual(contagem['compras_e_cte'], {'RV': 1, 'SV/CS': 1, 'CT-e': 1})
            self.assertEqual(contagem['cadastros']['EST004'], 1)
            self.assertEqual(contagem['vendas_candidatas'], 1)
            self.assertEqual(relatorio['identidades'], ident['identidades'])
            self.assertEqual(fixture.estado(auxiliar.parent, 'principal_teste', [
                'SELECT REGIMPORT FROM EST007 WHERE EMPRESA = 1']), ['N'])
            self.assertEqual(fixture.estado(auxiliar.parent, 'auxiliar_teste', [
                'SELECT COUNT(*) FROM EST005', 'SELECT COUNT(*) FROM EST007']), [0, 0])
            cfg['identidades'] = {**cfg['identidades'], 'auxiliar': 'b' * 64}
            with self.assertRaisesRegex(ValueError, 'previamente aprovada'):
                executar(*args, jar=modelo.JAR, hoje=date(2026, 12, 1))
            with closing(conectar('principal')) as con, closing(con.cursor()) as cur:
                con.begin()
                with self.assertRaisesRegex(ValueError, 'nao esta em somente leitura'):
                    ler_identidade(cur, 'principal', arquivos['principal'])

            cfg['identidades'] = ident['identidades']
            with closing(abrir('principal', 'SYSDBA')) as con, closing(con.cursor()) as cur:
                cur.execute('REVOKE SELECT ON SD_IVB_E1_EST007 FROM ROLE SD_IVB_PRINCIPAL_RO')
                con.commit()
            with self.assertRaisesRegex(fixture.fdb.DatabaseError, 'SD_IVB_E1_EST007'):
                executar(*args, jar=modelo.JAR, hoje=date(2026, 12, 1))


if __name__ == '__main__':
    unittest.main()
