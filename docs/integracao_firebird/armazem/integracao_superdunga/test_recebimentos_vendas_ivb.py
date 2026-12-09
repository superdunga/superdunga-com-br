import sqlite3
import unittest
from decimal import Decimal

from parametros_vendas_ivb import consulta_recebimentos_vendas, grupos_recebimentos_vendas, parametros_vendas


class PreviaRecebimentosEmpresa1(unittest.TestCase):
    def setUp(self):
        self.banco = sqlite3.connect(':memory:')
        self.addCleanup(self.banco.close)
        self.banco.executescript("""
            CREATE TABLE EST007 (EMPRESA, VENDACONTADOR, CMCONTADOR, TOTGERAL, DTVENDA, DTLANC, REGIMPORT,
                                 CANCELADO, DTCANCELADO, TIPOVENDA, FINANCGERADO);
            CREATE TABLE CR001 (EMPRESA, CRCONTADOR, TIPODOCORIGEM, NUMDOCORIGEM, CMCONTADOR, VLRPARCELA);
            INSERT INTO EST007 VALUES
                (1, 10, 9, 150, '2026-12-01', '2026-12-01 13:15:59', 'N', 'N', NULL, 'VE', 'S'),
                (1, 11, 1,  20, '2026-12-01', '2026-12-01 13:15:00', 'N', 'N', NULL, 'VE', 'S'),
                (1, 12, 3,  40, '2026-12-01', '2026-12-01 13:15:00', 'N', 'N', NULL, 'VE', 'S'),
                (1, 13, 3,  40, '2026-12-01', '2026-12-01 13:15:00', 'S', 'N', NULL, 'VE', 'S'),
                (1, 14, 3,  40, '2026-12-01', '2026-12-01 13:15:00', 'N', 'N', NULL, 'VE', 'S'),
                (1, 15, 3,  40, '2026-12-01', '2026-12-01 13:16:00', 'N', 'N', NULL, 'VE', 'S'),
                (1, 16, 9,  40, '2026-12-01', '2026-12-01 13:15:00', 'N', 'N', NULL, 'VE', 'S'),
                (1, 17, 9,  40, '2026-12-01', '2026-12-01 13:15:00', 'N', 'N', NULL, 'VE', 'S'),
                (1, 126233, 12, 20.90, '2026-12-01', '2026-12-01 13:15:00', 'N', 'N', NULL, 'VE', 'S');
            INSERT INTO CR001 VALUES
                (1, 1, 'VENDA', 10, 15, 20), (1, 2, 'VENDA', 10, 15, 30), (1, 3, 'VENDA', 10, 2, 100),
                (1, 4, 'CRAP', 11, 15, 100), (4, 1, 'VENDA', 11, 15, 100),
                (1, 5, 'VENDA', 12, 3, 40), (1, 6, 'VENDA', 13, 3, 40),
                (1, 7, 'VENDA', 15, 3, 40), (1, 8, 'VENDA', 16, 15, 40), (1, 9, 'VENDA', 17, 15, 30),
                (1, 10, 'VENDA', 126233, 2, 12), (1, 11, 'VENDA', 126233, 7, 8.90);
            PRAGMA query_only = ON;
        """)

    def previa(self, tipos, **opcoes):
        config = parametros_vendas({'TiposReceb': tipos, **opcoes})
        sql, params = consulta_recebimentos_vendas((1, '2026-12-01 13:15', '2026-12-01 13:16'), config,
                                                   por_minuto=True)
        return grupos_recebimentos_vendas(self.banco.execute(sql, params).fetchall(), config)

    def test_por_numero_preserva_cm_e_marcacao(self):
        self.assertEqual(self.previa('2,3', VendaPrincipal=126233),
                         {'126233:2': self.previa('2,3')['126233:2']})
        for numero in (11, 13, 999999):
            self.assertEqual(self.previa('2,3', VendaPrincipal=numero), {})
        with self.assertRaises(ValueError):
            self.previa('2,3', VendaPrincipal=0)

    def test_recebimentos_distintos_filtrados_pelo_cm_do_cr(self):
        grupos = self.previa('2,3,15')
        self.assertEqual(set(grupos), {'10:2', '10:15', '12:3', '16:15', '17:15', '126233:2'})
        self.assertEqual(grupos['10:15']['valor'], '50')
        self.assertEqual(grupos['10:15']['parcelas'], 2)
        self.assertEqual(grupos['10:2']['valor'], '100')
        self.assertEqual(grupos['10:15']['motivo'], 'multiplos_cms')
        self.assertIsNone(grupos['12:3']['motivo'])
        self.assertIsNone(grupos['16:15']['motivo'])
        self.assertEqual(grupos['17:15']['motivo'], 'recebimento_diferente_da_venda')

    def test_cm1_sem_cr_respeita_config_e_nao_usa_crap_ou_outra_empresa(self):
        grupos = self.previa('1,15')
        self.assertEqual(set(grupos), {'10:15', '11:1', '16:15', '17:15'})
        self.assertEqual(grupos['11:1']['valor'], '20')
        self.assertEqual(grupos['11:1']['parcelas'], 0)
        self.assertIsNone(grupos['11:1']['motivo'])
        self.assertEqual(grupos['10:15']['valor'], '150')
        self.assertEqual(grupos['10:15']['cms_somados'], [2])
        self.assertIsNone(grupos['10:15']['motivo'])

    def test_venda_126233_consolida_no_unico_cm_filtrado(self):
        grupos = self.previa('2,3,12,15')
        grupo = grupos['126233:2']
        self.assertNotIn('126233:7', grupos)
        self.assertEqual(Decimal(grupo['valor']), Decimal('20.90'))
        self.assertEqual(grupo['cms_somados'], [7])
        self.assertEqual(grupo['parcelas'], 2)
        self.assertIsNone(grupo['motivo'])
        self.assertFalse(any(g['origem'] == 126233 for g in self.previa('12').values()))

    def test_venda_126233_com_ambos_cms_no_filtro_conserva_valores_separados(self):
        grupos = self.previa('2,7')
        for cm, valor in ((2, '12.00'), (7, '8.90')):
            grupo = grupos[f'126233:{cm}']
            self.assertEqual(Decimal(grupo['valor']), Decimal(valor))
            self.assertEqual(grupo['motivo'], 'multiplos_cms')

    def test_nao_libera_consolidacao_se_outro_cm_nao_tem_valor(self):
        linhas = [(10, 2, 20, 2, 20, 1, 1), (10, 2, 20, 7, None, 1, 0)]
        grupo = grupos_recebimentos_vendas(linhas, parametros_vendas())['10:2']
        self.assertIsNone(grupo['valor'])
        self.assertEqual(grupo['motivo'], 'valor_invalido')

    def test_parcela_sem_valor_nao_libera_soma_incompleta(self):
        grupo = grupos_recebimentos_vendas([(10, 2, 20, 2, 20, 2, 1)], parametros_vendas())['10:2']
        self.assertEqual(grupo['motivo'], 'valor_invalido')


if __name__ == '__main__':
    unittest.main()
