import unittest
from unittest.mock import patch

from mapear_campos_ivb import instrucoes, ler_metodos, ligacoes


SQL = 'INSERT INTO EST005 (EMPRESA,COMPRACONTADOR,NUMDOC) VALUES (?,?,?)'
PREPARAR = ('java/sql/Connection', 'prepareStatement', '')
SETTER = ('java/sql/PreparedStatement', 'setString', '')
GETTER = ('java/sql/ResultSet', 'getString', '')
EXECUTAR = ('java/sql/PreparedStatement', 'executeUpdate', '')
CAMPOS = ['EMPRESA', 'COMPRACONTADOR', 'NUMDOC']


def bloco(variavel_compra=7):
    return list((i, op, valor) for i, (op, valor) in enumerate([
        (18, SQL), (58, 4), (25, 5), (25, 4), (185, PREPARAR), (58, 6),
        (25, 6), (4, 1), (25, 0), (180, ('ImportNota', 'EmpresaDest', '')), (185, SETTER),
        (25, 6), (5, 2), (25, variavel_compra), (185, SETTER),
        (25, 6), (6, 3), (25, 3), (18, 'NUMDOC'), (185, GETTER), (185, SETTER),
        (25, 6), (185, EXECUTAR),
    ]))


class MapearCamposIvbTest(unittest.TestCase):
    def test_reconhece_atributo_variavel_e_leitura_sem_inferir_regra(self):
        with patch('mapear_campos_ivb.ler_metodos', return_value=[('<init>()V', bloco())]):
            campos = ligacoes(b'', 'EST005', CAMPOS)
        self.assertEqual(campos['EMPRESA']['atributo'], 'EmpresaDest')
        self.assertEqual(campos['COMPRACONTADOR']['tipo'], 'variavel_local')
        self.assertEqual(campos['NUMDOC']['campo_lido'], 'NUMDOC')
        self.assertEqual(campos['NUMDOC']['evidencias_jdbc'][0]['offset'], 20)

    def test_isola_sobrecargas_ou_sinaliza_conflito(self):
        metodos = [('<init>()V', bloco()), ('<init>(I)V', bloco(9))]
        with patch('mapear_campos_ivb.ler_metodos', return_value=metodos):
            self.assertEqual(ligacoes(b'', 'EST005', CAMPOS)['COMPRACONTADOR']['tipo'], 'revisar')
            self.assertEqual(ligacoes(b'', 'EST005', CAMPOS, '<init>()V')['COMPRACONTADOR']['variavel'], 7)

    def test_interpreta_indices_jdbc_com_sipush(self):
        codigo = bytes([44, 17, 0x01, 0x02, 185, 0, 1, 3, 0, 177])
        self.assertEqual(list(instrucoes(codigo, lambda i: SETTER)), [
            (0, 25, 2), (1, 17, 258), (4, 185, SETTER), (9, 177, None),
        ])

    def test_rejeita_arquivo_que_nao_e_class(self):
        with self.assertRaisesRegex(ValueError, 'classe Java'):
            list(ler_metodos(b'VOID'))


if __name__ == '__main__':
    unittest.main()
