from datetime import date
from pathlib import Path
import unittest

from ensaiar_lote_real_ivb import ensaiar
from homologar_vendas_ivb import criar_auxiliar_teste
import test_carga_ivb_esquema_armazem as fixture


@unittest.skipUnless(fixture.DLL and fixture.MODELO and fixture.JAR,
                     'Requer Firebird de teste, modelo restaurado e JAR.')
class EnsaioLoteRealTest(unittest.TestCase):
    def test_gera_planos_da_copia_e_grava_entradas_antes_da_venda(self):
        fixture.CargaIvbEsquemaArmazemTest.setUpClass()
        teste = fixture.CargaIvbEsquemaArmazemTest()
        with criar_auxiliar_teste(teste.modelo) as auxiliar:
            teste.semear_venda_do_fluxo(auxiliar, '1' * 44)
            perfil = {'empresa': 1, 'gravacao_producao': False,
                      'parametros': {'IntegraAuto': 'N', 'VerificarEstoque': 'S'}}
            r = ensaiar(teste.fdb, auxiliar.parent, Path(fixture.JAR), perfil, date(2026, 12, 1))
            self.assertFalse(r['gravacao_producao'])
            self.assertEqual([101, 102, 30], [d['origem'] for d in r['compras_cte']['integrados']], r)
            self.assertEqual([200], [d['origem'] for d in r['vendas']['integrados']], r)
            self.assertTrue((auxiliar.parent / 'previa-detalhada-entradas.json').is_file())
            self.assertTrue((auxiliar.parent / 'previa-detalhada-vendas.json').is_file())

    def test_recusa_caminho_fora_do_espaco_de_copias(self):
        with self.assertRaises((ValueError, FileNotFoundError)):
            ensaiar(None, Path(__file__).parent, None, {}, date(2026, 12, 1))
