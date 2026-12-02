import unittest

from gerar_previa_cadastros_ivb import CADASTROS
from montar_carga_ivb import montar_botao_cadastros, montar_compra, montar_frete


def spec(tabela, diretos, calculados):
    return {'tabela': tabela, 'chave': [], 'colunas_destino': [*diretos, *calculados],
            'ligacoes': {**{c: {'tipo': 'leitura_jdbc', 'campo_lido': c} for c in diretos},
                         **{c: {'tipo': 'variavel_local'} for c in calculados}}}


class MontarCargaIvbTest(unittest.TestCase):
    def setUp(self):
        cabecalho = spec('EST005', ['TIPONOTA', 'NUMDOC'], ['EMPRESA', 'COMPRACONTADOR', 'FORNECEDOR'])
        self.mapa = {
            'cadastros': [spec('CP003', ['FCONTADOR', 'CGC'], ['EMPRESA'])],
            'compras': [{'tipos': familia, 'cabecalho': cabecalho,
                         'itens': spec(tabela, ['PRODUTO', 'QTDE', 'COMPRACONTA'], ['EMPRESA', 'ITEMCOMPRACONTADOR'])}
                        for familia, tabela in [('RV', 'EST006'), ('SV/CS', 'EST022')]],
            'financeiro_compra': {
                'CP001': spec('CP001', ['TIPODOCORIGEM'], ['EMPRESA', 'CPCONTADOR', 'NUMDOCORIGEM']),
                'BNC001': spec('BNC001', ['TIPODOCORIGEM', 'NUMDOCORIGEM'], ['EMPRESA', 'MOVCONTADOR']),
            },
            'conhecimento_transporte': spec('EST043', ['NUMDOC', 'TRANSPORTADORA'], ['EMPRESA', 'FRETECONTADOR']),
        }
        self.pendente = {'EMPRESA': 1, 'CLASSIFICACAO': '1', 'REGIMPORT': 'N'}
        self.nota = {**self.pendente, 'TIPONOTA': 'RV', 'COMPRACONTADOR': 50, 'NUMDOC': '0001', 'FORNECEDOR': 2,
                     'CHAVENFE': None}
        self.itens = [{'EMPRESA': 1, 'ITEMCOMPRACONTADOR': 50, 'COMPRACONTA': 1, 'PRODUTO': '000001', 'QTDE': '0.25'}]
        self.fornecedores = [{'EMPRESA': 1, 'FCONTADOR': 7, 'CGC': '123'}]
        self.fretes = {**self.pendente, 'FRETECONTADOR': 30, 'NUMDOC': '0002', 'TRANSPORTADORA': 3}

    @staticmethod
    def financeiro(tipo, origem):
        base = {'EMPRESA': 1, 'TIPODOCORIGEM': tipo, 'NUMDOCORIGEM': origem}
        return {'CP001': [{**base, 'CPCONTADOR': 17}], 'BNC001': [{**base, 'MOVCONTADOR': 18}]}

    def test_compra_vincula_itens_e_cp_ao_auxiliar_e_preserva_bnc_original(self):
        plano = montar_compra(self.mapa, self.nota, self.itens, self.fornecedores, '123', [], self.financeiro('COMPR', 50))
        cab, item, cp, bnc = [x['campos'] for x in plano['destino']]
        self.assertEqual(cab['FORNECEDOR'], 7)
        self.assertEqual(item['QTDE'], '0.25')
        self.assertEqual(item['ITEMCOMPRACONTADOR'], cab['COMPRACONTADOR'])
        self.assertEqual(cp['NUMDOCORIGEM'], cab['COMPRACONTADOR'])
        self.assertEqual(bnc['NUMDOCORIGEM'], 50)
        self.assertTrue(plano['alertas'])
        self.assertEqual(plano['marcar_origem_apos_destino']['chave']['COMPRACONTADOR'], 50)

    def test_comando_usa_fornecedor_da_carga_ordena_compras_e_inclui_cte(self):
        cadastros = {t: [] for t in CADASTROS}
        cadastros['CP003'] = [{**self.pendente, 'FCONTADOR': 2, 'CGC': '123'}]
        entrada = {'itens': self.itens, 'cgc_origem': '123', 'conflitos_chave_auxiliar': []}
        plano = montar_botao_cadastros(self.mapa, {
            'cadastros': cadastros, 'fornecedores_auxiliar': [], 'compras': [
                {**entrada, 'nota': {**self.nota, 'TIPONOTA': 'CS', 'COMPRACONTADOR': 51},
                 'itens': [{**self.itens[0], 'ITEMCOMPRACONTADOR': 51}], 'financeiro': self.financeiro('COMCS', 51)},
                {**entrada, 'nota': self.nota, 'financeiro': self.financeiro('COMPR', 50)},
            ], 'fretes': [{'frete': self.fretes, 'duplicatas_auxiliar': [], 'financeiro': self.financeiro('FRETE', 30)}],
        })
        self.assertFalse(plano['gravacao_habilitada'])
        self.assertEqual([x['etapa'] for x in plano['etapas']], ['cadastros', 'compras', 'conhecimentos_transporte'])
        _, compras, fretes = [x['registros'] for x in plano['etapas']]
        self.assertEqual([x['destino'][1]['tabela'] for x in compras], ['EST006', 'EST022'])
        self.assertEqual(compras[0]['destino'][0]['campos']['FORNECEDOR'], 2)
        self.assertEqual([x['tabela'] for x in fretes[0]['destino']], ['EST043', 'CP001', 'BNC001'])

    def test_bloqueia_duplicatas_e_fornecedor_ambiguo(self):
        args = (self.mapa, self.nota, self.itens)
        duplicata = montar_compra(*args, self.fornecedores, '123', [80], {})
        self.assertEqual(duplicata['motivo'], 'chave_nfe_ja_presente_no_auxiliar')
        self.assertNotIn('marcar_origem_apos_conferencia', duplicata)
        ambiguo = montar_compra(*args, self.fornecedores * 2, '123', [], {})
        self.assertEqual(ambiguo['motivo'], 'fornecedor_ambiguo')

    def test_recusa_snapshot_financeiro_ausente_ou_de_outro_documento(self):
        with self.assertRaisesRegex(ValueError, 'Snapshot financeiro incompleto'):
            montar_frete(self.mapa, self.fretes, [], {})
        with self.assertRaisesRegex(ValueError, 'fora da compra ou frete'):
            montar_frete(self.mapa, self.fretes, [], self.financeiro('COMPR', 30))


if __name__ == '__main__':
    unittest.main()
