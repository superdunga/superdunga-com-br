import unittest
from agente_cadastros_periodico import conferir_previa


class PreviaExecutavel(unittest.TestCase):
    def test_compara_codigo_interno_e_versao(self):
        ops = [dict(tabela='EST004', chave=dict(EMPRESA=1,CODPRODUTO='000003'), regstamp_origem='v1')]
        conferir_previa(ops,[['EST004',dict(CODPRODUTO='000003'),'v1']])
        for esperados in ([], [['EST004',dict(CODPRODUTO='3'),'v1']], [['EST004',dict(CODPRODUTO='000003'),'v2']]):
            with self.assertRaisesRegex(ValueError,'desatualizada'):
                conferir_previa(ops,esperados)
