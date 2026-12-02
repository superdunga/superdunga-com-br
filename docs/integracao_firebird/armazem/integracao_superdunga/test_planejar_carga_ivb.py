import unittest

from planejar_carga_ivb import CADASTROS, IMPORTADORES, contrato, planejar


class ClassesIvb(dict):
    def read(self, nome):
        return self[nome]


class PlanoCargaIvbTest(unittest.TestCase):
    def setUp(self):
        self.jar = ClassesIvb()
        for tabela, importador in IMPORTADORES:
            chave = ', '.join(('EMPRESA', *CADASTROS[tabela][0]))
            valores = ', '.join('?' for _ in chave.split(','))
            self.jar[f'Imports/Import{importador}.class'] = (
                f'UPDATE OR INSERT INTO {tabela} ({chave}) VALUES ({valores}) MATCHING ({chave})'.encode()
            )
        for importador, tabela in (
                ('NotaEntradaRevendaCabecalho', 'EST005'), ('NotaConsumoCabecalho', 'EST005'),
                ('NotaEntradaRevendaItens', 'EST006'), ('NotaConsumoItens', 'EST022')):
            self.jar[f'Imports/Import{importador}.class'] = f'INSERT INTO {tabela} (EMPRESA) VALUES (?)'.encode()
        self.previa = {'formato': 'superdunga-ivb-cadastros-v1', 'empresa': 1,
                       'tabelas': {tabela: [] for tabela in CADASTROS}}
        self.lote = {'empresa': 1, 'somente_leitura': True, 'notas': []}

    def test_ordena_cadastros_e_compras_e_nao_habilita_gravacao(self):
        self.previa['tabelas']['EST004'] = [{'chave': {'CODPRODUTO': '000042'}, 'acao': 'incluir'}]
        self.lote['notas'] = [
            {'compra': 5, 'tipo': 'CS', 'tabela_itens': 'EST022', 'situacao': 'revisar'},
            {'compra': 7, 'tipo': 'RV', 'tabela_itens': 'EST006', 'situacao': 'candidata'},
        ]
        plano = planejar(self.jar, self.previa, self.lote)
        self.assertEqual(plano['ordem'], ['cadastros', 'compras'])
        self.assertEqual([e['tabela'] for e in plano['cadastros']], [t for t, _ in IMPORTADORES])
        self.assertEqual(plano['cadastros'][2]['incluir'], [{'CODPRODUTO': '000042'}])
        self.assertEqual([e['notas'][0]['compra_origem'] for e in plano['compras']], [7, 5])
        self.assertEqual(plano['compras'][1]['notas'][0]['situacao_previa'], 'revisar')
        self.assertFalse(plano['gravacao_habilitada'])

    def test_rejeita_nota_na_tabela_de_itens_errada(self):
        self.lote['notas'] = [{'compra': 5, 'tipo': 'CS', 'tabela_itens': 'EST006', 'situacao': 'candidata'}]
        with self.assertRaisesRegex(ValueError, 'tabela de itens'):
            planejar(self.jar, self.previa, self.lote)

    def test_rejeita_chave_de_cadastro_repetida(self):
        self.previa['tabelas']['EST004'] = [{'chave': {'CODPRODUTO': '000042'}, 'acao': 'atualizar'}] * 2
        with self.assertRaisesRegex(ValueError, 'duplicada'):
            planejar(self.jar, self.previa, self.lote)

    def test_rejeita_chave_do_importador_diferente(self):
        with self.assertRaisesRegex(ValueError, 'contrato esperado'):
            contrato(self.jar, 'Produtos', 'EST004', ('CODPRODUTO',))


if __name__ == '__main__':
    unittest.main()
