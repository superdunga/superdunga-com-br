import os
from decimal import Decimal
import unittest
from pathlib import Path
from zipfile import ZipFile

from mapear_vendas_ivb import mapear_vendas
from preparar_venda_ivb import preparar_venda


@unittest.skipUnless(os.getenv('IVB_TEST_JAR'), 'Informe IVB_TEST_JAR para testar o contrato original.')
class PrepararVendaIvbTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        with ZipFile(Path(os.environ['IVB_TEST_JAR'])) as jar:
            cls.mapa = mapear_vendas(jar)

    def setUp(self):
        def linha(spec, **valores):
            return {**{v['campo_lido'].upper(): None for v in spec['ligacoes'].values() if v['tipo'] == 'leitura_jdbc'}, **valores}

        self.venda = linha(self.mapa['cabecalho'], EMPRESA=1, VENDACONTADOR=123, REGIMPORT='N', FINANCGERADO='S',
                           TIPOVENDA='VE', CMCONTADOR=2, CANCELADO='N', CLIENTE=7, CHAVENFCE='1' * 44)
        self.cliente = {'EMPRESA': 1, 'CLICONTADOR': 7, 'TIPOCLIENTE': 'F', 'NOME': 'CLIENTE FICTICIO', 'CPF': '00000000000'}
        self.itens = [linha(self.mapa['itens'], EMPRESA=1, ITEMVENDACONTADOR=123, VENDACONTA=i, PRODUTO='000001', QTDE='0.25',
                            CFOPVENDA='5102', CSTITEM='000', TRIBUTACAO=2, CANCELADO=cancelado)
                      for i, cancelado in [(1, 'N'), (2, 'S')]]

    def test_cabecalho_e_itens_reproduzem_os_campos_do_original(self):
        plano = preparar_venda(self.mapa, self.venda, self.itens, 700,
                              {'000001': {'codigo': '000002', 'descricao_original_auxiliar': 'ORIGINAL FICTICIO'}}, self.cliente)
        cab = plano['cabecalho']['campos']
        a, b = [item['campos'] for item in plano['itens']]
        self.assertEqual((len(cab), len(a)), (236, 131))
        self.assertEqual((cab['NUMDOC'], cab['DOCORIGEMGERADO'], cab['NOMENFCE']), ('I123', 123, 'CLIENTE FICTICIO'))
        self.assertEqual((cab['FINANCGERADO'], cab['CHAVENFCE'], cab['CANCELADO']), ('N', None, 'N'))
        self.assertEqual((a['PRODUTO'], a['NOME_OBSPROD'], a['CFOPVENDA'], a['CSTITEM'], a['TRIBUTACAO']),
                         ('000002', 'ORIGINAL FICTICIO', '5102', '000', 2))
        self.assertEqual((a['ITEMVENDACONTADOR'], b['ITEMVENDACONTADOR'], b['PRODUTO'], b['CANCELADO']), (700, 700, '000001', 'S'))
        self.assertFalse(plano['financeiro_copiado'])
        self.assertEqual(self.mapa['chamadas_financeiras_diretas'], [])

    def test_rejeita_referencia_incompleta_e_substituicao_fora_da_venda(self):
        with self.assertRaisesRegex(ValueError, 'Cliente'):
            preparar_venda(self.mapa, self.venda, self.itens, 700, {}, {**self.cliente, 'CLICONTADOR': 8})
        with self.assertRaisesRegex(ValueError, 'sem item correspondente'):
            preparar_venda(self.mapa, self.venda, self.itens, 700, {'TERCEIRO': {'codigo': '000002'}}, self.cliente)
        with self.assertRaisesRegex(ValueError, 'descricao original'):
            preparar_venda(self.mapa, self.venda, self.itens, 700, {'000001': {'codigo': '000002'}}, self.cliente)

    def test_cliente_padrao_nao_troca_cliente_do_lote(self):
        plano = preparar_venda(self.mapa, self.venda, self.itens, 700, {}, self.cliente,
                              parametros={'ClientePadrao': '8'})
        self.assertEqual(plano['cabecalho']['campos']['CLIENTE'], 7)

    def test_ajuste_manual_preserva_valores_originais(self):
        self.itens[0].update(QTDE='0.50', VALOR='20.00', TOTPROD='9.50', VALORDESC='0.50')
        self.venda['TOTPRODVENDA'] = '9.50'
        troca = {'codigo': '000002', 'descricao_original_auxiliar': 'ORIGINAL', 'quantidades_auxiliares': {'1': '1'}}
        plano = preparar_venda(self.mapa, self.venda, self.itens, 700, {'000001': troca}, self.cliente)
        ativo, cancelado = (r['campos'] for r in plano['itens'])
        self.assertEqual((ativo['QTDE'], ativo['VALOR'], ativo['TOTPROD'], ativo['VALORDESC']),
                         (Decimal('1'), Decimal('10.00'), '9.50', '0.50'))
        self.assertEqual((self.itens[0]['QTDE'], cancelado['QTDE'], plano['cabecalho']['campos']['TOTPRODVENDA']),
                         ('0.50', '0.25', '9.50'))
        with self.assertRaisesRegex(ValueError, 'inteira positiva'):
            preparar_venda(self.mapa, self.venda, self.itens, 700,
                           {'000001': {**troca, 'quantidades_auxiliares': {'1': '0.5'}}}, self.cliente)
        self.itens[1].update(CANCELADO='N', VALOR='20.00', TOTPROD='5.00')
        with self.assertRaisesRegex(ValueError, 'cada item fracionado'):
            preparar_venda(self.mapa, self.venda, self.itens, 700, {'000001': troca}, self.cliente)
        troca['quantidades_auxiliares']['2'] = '2'
        plano = preparar_venda(self.mapa, self.venda, self.itens, 700, {'000001': troca}, self.cliente)
        campos = plano['itens'][1]['campos']
        self.assertEqual((campos['QTDE'], campos['VALOR'], campos['TOTPROD']), (2, Decimal('2.5'), '5.00'))


if __name__ == '__main__':
    unittest.main()
