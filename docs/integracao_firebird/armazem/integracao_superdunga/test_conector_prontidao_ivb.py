import unittest
from unittest.mock import Mock, patch

from conector_prontidao_ivb import conferir, conectar_local


class ConectorProntidaoTest(unittest.TestCase):
    def test_ambas_as_conexoes_usam_host_local_e_porta_separados(self):
        connect = Mock()
        for lado, arquivo in (
            ('principal', r'C:\Adm_EmporioDunga\Data\ESTOQUE.FDB'),
            ('auxiliar', r'C:\Administrativo\data\ESTOQUE.FDB'),
        ):
            conectar_local(connect, lado, 'leitor', 'teste')
            connect.assert_called_with(host='localhost', port=3050, database=arquivo,
                                       user='leitor', password='teste', charset='UTF8', no_db_triggers=True)

    @patch('conector_prontidao_ivb.abrir_leitura')
    def test_reporta_identidade_e_caminho_lido_do_banco(self, abrir):
        cursor = Mock()
        cursor.fetchone.return_value = (r'C:\Banco empresa 5\Estoque.fdb',)
        abrir.return_value = (cursor, 'a' * 64)
        conectar = Mock()
        transmitir = Mock(return_value={'empresa': 5, 'lado': 'auxiliar',
                                        'somente_leitura': True, 'recebido_em_utc': '2026-12-01T00:00:00+00:00'})
        banco = r'C:\BANCO EMPRESA 5\ESTOQUE.FDB'
        self.assertTrue(conferir('auxiliar', conectar, transmitir, empresa=5, banco=banco)['somente_leitura'])
        cursor.execute.assert_called_once_with('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
        transmitir.assert_called_once_with({'identidade': 'a' * 64, 'somente_leitura': True,
                                            'caminho_banco': cursor.fetchone.return_value[0]})
        self.assertEqual(abrir.call_args.args[2], 'auxiliar')
        self.assertEqual(abrir.call_args.args[3], banco)
        transmitir.return_value['lado'] = 'principal'
        with self.assertRaisesRegex(ValueError, 'conector esperado'):
            conferir('auxiliar', conectar, transmitir, empresa=5, banco=banco)

    @patch('conector_prontidao_ivb.abrir_leitura', side_effect=ValueError('Banco incorreto'))
    def test_nao_publica_se_falha_leitura(self, abrir):
        transmitir = Mock()
        with self.assertRaisesRegex(ValueError, 'Banco incorreto'):
            conferir('principal', Mock(), transmitir)
        transmitir.assert_not_called()
