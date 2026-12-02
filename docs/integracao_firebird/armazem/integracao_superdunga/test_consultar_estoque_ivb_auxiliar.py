import sys
import unittest
from decimal import Decimal
from types import SimpleNamespace
from unittest.mock import Mock, patch

from consultar_estoque_ivb_auxiliar import consultar_estoque


class ConsultaEstoqueIVBTest(unittest.TestCase):
    def setUp(self):
        self.con = Mock()
        self.cursor = self.con.cursor.return_value
        driver = patch.dict(sys.modules, {'fdb': SimpleNamespace(ISOLATION_LEVEL_READ_COMMITED_RO=b'ro')})
        driver.start()
        self.addCleanup(driver.stop)

    def test_consulta_preserva_zeros_e_fracoes_e_distingue_ausencia(self):
        self.cursor.fetchone.side_effect = [
            ('GELATINA  ', Decimal('0E-8')),
            ('ACUCAR', Decimal('0.125')),
            None,
            ('SEM SALDO', None),
        ]
        resultado = consultar_estoque(self.con, ['000001', '000002', '000003', '000004', '000001'])
        self.assertEqual(resultado['origem'], 'auxiliar_armazem')
        self.assertEqual([p['estoque_ivb'] for p in resultado['produtos']], ['0.00000000', '0.125', None, None])
        self.assertEqual([p['situacao'] for p in resultado['produtos']],
                         ['consultado', 'consultado', 'produto_nao_encontrado', 'saldo_indisponivel'])
        self.assertEqual(resultado['produtos'][0]['descricao'], 'GELATINA')
        self.con.begin.assert_called_once_with(tpb=b'ro')
        self.assertEqual(self.cursor.execute.call_count, 4)
        sql, parametros = self.cursor.execute.call_args_list[0].args
        self.assertEqual(parametros, (1, '000001'))
        self.assertTrue(sql.lstrip().startswith('SELECT'))
        self.assertIn("SP_CALCESTOQUE_LOJA(E.EMPRESA, '01.01.3000', '01.01.1000', E.CODPRODUTO)", sql)
        self.assertNotIn('RESERVA', sql)
        self.con.rollback.assert_called_once()
        self.con.commit.assert_not_called()

    def test_falha_de_consulta_nao_vira_estoque_zero(self):
        self.cursor.execute.side_effect = RuntimeError('Firebird indisponivel')
        with self.assertRaisesRegex(RuntimeError, 'Firebird indisponivel'):
            consultar_estoque(self.con, ['000001'])
        self.cursor.close.assert_called_once()
        self.con.rollback.assert_called_once()


if __name__ == '__main__':
    unittest.main()
