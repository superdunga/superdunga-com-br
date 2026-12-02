from datetime import datetime
from decimal import Decimal
import unittest
from unittest.mock import patch

from gerar_previa_cadastros_ivb import CADASTROS
from plano_cadastros_manual_ivb import montar, selecionar
from planejar_carga_ivb import CADASTROS_OPCIONAIS


class PlanoCadastrosTest(unittest.TestCase):
    def setUp(self):
        self.mapa = {'cadastros': [{'tabela': t} for t in CADASTROS],
                     'cadastros_opcionais': [{'tabela': tabela, 'parametro': parametro,
                                              'chave': ['EMPRESA', chave]}
                                             for parametro, _, tabela, chave in CADASTROS_OPCIONAIS]}
        self.produto = next(s for s in self.mapa['cadastros'] if s['tabela'] == 'EST004')
        colunas = ('CODPRODUTO', 'DESCPRODUTO', 'PRECOCUSTO', 'REGSTAMP')
        self.produto.update(chave=['EMPRESA', 'CODPRODUTO'], colunas_destino=['EMPRESA', *colunas],
                            ligacoes={'EMPRESA': {'tipo': 'atributo_ivb'},
                                      **{c: {'tipo': 'leitura_jdbc', 'campo_lido': c} for c in colunas}})

    def test_parametros_e_ordem_do_jar(self):
        def ativos(**config):
            return [(s['tabela'], marca) for s, _, marca in selecionar(self.mapa, config)]
        self.assertEqual([], ativos(ImportProduto='N', ImportTPPagamento='S'))
        self.assertEqual([(t, True) for t in ('EST002', 'EST003', 'EST004', 'EST017', 'EST021', 'CP002')],
                         ativos(ImportProduto='S', ImportConhTransporte='S'))
        self.assertEqual([('REP001', True), ('BNC003', True), ('BNC004', True), ('BNC002', True),
                          ('BNC005', True), ('BNC008', True), ('BNC014', False)],
                         ativos(ImportFuncionarios='S', ImportCaixaBanco='S', ImportTipoMovimetacao='S'))
        with self.assertRaises(ValueError):
            ativos(ImportProduto='talvez')

    def test_plano_integral_nao_depende_de_auxiliar_nem_aprovacao(self):
        stamp = datetime(2026, 12, 1, 12)
        linha = {'CODPRODUTO': '000003', 'DESCPRODUTO': 'ACUCAR',
                 'PRECOCUSTO': Decimal('4.50'), 'REGSTAMP': stamp}
        with patch('plano_cadastros_manual_ivb.selecionar',
                   return_value=[(self.produto, ('EMPRESA', 'CODPRODUTO'), True)]), \
                patch('plano_cadastros_manual_ivb.linhas', return_value=[linha]) as ler:
            op, = montar(object(), self.mapa, {'ImportProduto': 'S'})['operacoes']
        self.assertEqual(("EMPRESA = ? AND REGIMPORT = 'N'", (1,)), ler.call_args.args[3:5])
        self.assertEqual('upsert', op['acao'])
        self.assertEqual({'EMPRESA': 1, 'CODPRODUTO': '000003'}, op['chave'])
        self.assertEqual({'DESCPRODUTO': 'ACUCAR', 'PRECOCUSTO': {'decimal': '4.50'},
                          'REGSTAMP': {'datetime': stamp.isoformat()}}, op['campos'])


if __name__ == '__main__':
    unittest.main()
