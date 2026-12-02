import unittest

import test_montar_carga_ivb
from compilar_carga_ivb import compilar
from montar_carga_ivb import montar_compra
from planejar_reservas_ivb import LIMITE_INTEGER, descrever_consultas, numerar_para_teste


class CompilarCargaIvbTest(unittest.TestCase):
    def setUp(self):
        casos = test_montar_carga_ivb.MontarCargaIvbTest()
        casos.setUp()
        self.casos = casos
        self.reservas = {('EST005', 'COMPRACONTADOR', 50): 100,
                         ('CP001', 'CPCONTADOR', 17): 900, ('BNC001', 'MOVCONTADOR', 18): 800}

    def plano(self, conflitos=None):
        c = self.casos
        compra = montar_compra(c.mapa, c.nota, c.itens, c.fornecedores, '123', conflitos or [], c.financeiro('COMPR', 50))
        return {'gravacao_habilitada': False, 'etapas': [
            {'etapa': 'cadastros', 'registros': []}, {'etapa': 'compras', 'registros': [compra]},
            {'etapa': 'conhecimentos_transporte', 'registros': []},
        ]}

    def test_cabecalho_itens_financeiro_e_marcacao_em_ordem(self):
        plano = compilar(self.casos.mapa, self.plano(), self.reservas)
        compra = plano['etapas'][1]['registros'][0]
        self.assertTrue(compra['auxiliar'][0]['sql'].startswith('INSERT INTO EST005'))
        self.assertEqual(compra['auxiliar'][0]['parametros'][-2], 100)
        self.assertEqual(compra['auxiliar'][1]['parametros'][-1], 100)
        self.assertEqual(compra['auxiliar'][2]['parametros'][-1], 100)
        self.assertEqual(compra['auxiliar'][3]['parametros'][1], 50)
        self.assertEqual(compra['origem_apos_commit_auxiliar']['parametros'], ('S', 'S', 1, 50, 'N'))
        self.assertFalse(plano['gravacao_habilitada'])

    def test_numero_nao_reservado_bloqueia_compilacao(self):
        with self.assertRaisesRegex(ValueError, 'ainda nao reservado'):
            compilar(self.casos.mapa, self.plano(), {})

    def test_chave_nfe_existente_nao_propoe_gravar_nem_marcar(self):
        plano = compilar(self.casos.mapa, self.plano([99]), {})
        compra = plano['etapas'][1]['registros'][0]
        self.assertNotIn('auxiliar', compra)
        self.assertNotIn('origem_apos_revalidar_vinculo', compra)
        self.assertEqual(compra['ocorrencias'], [99])

    def test_numero_duplicado_no_mesmo_destino_bloqueia_compilacao(self):
        reservas = self.reservas | {('EST005', 'COMPRACONTADOR', 51): 100}
        with self.assertRaisesRegex(ValueError, 'Numeracao duplicada'):
            compilar(self.casos.mapa, self.plano(), reservas)

    def test_numera_com_maximo_por_tabela_e_reaproveita_o_id_do_cabecalho(self):
        plano = self.plano()
        preparacao = descrever_consultas(plano)
        self.assertEqual(preparacao['tabelas_a_reservar'], ('BNC001', 'CP001', 'EST005'))
        self.assertEqual(preparacao['consultas']['EST005']['parametros'], (1,))
        ids = numerar_para_teste(plano, {'EST005': 99, 'CP001': 899, 'BNC001': 799})
        self.assertEqual(ids, self.reservas)
        self.assertFalse(compilar(self.casos.mapa, plano, ids)['gravacao_habilitada'])

    def test_nao_emite_id_fora_do_intervalo_do_firebird(self):
        with self.assertRaisesRegex(ValueError, 'limite da coluna INTEGER'):
            numerar_para_teste(self.plano(), {'EST005': LIMITE_INTEGER, 'CP001': 0, 'BNC001': 0})


if __name__ == '__main__':
    unittest.main()
