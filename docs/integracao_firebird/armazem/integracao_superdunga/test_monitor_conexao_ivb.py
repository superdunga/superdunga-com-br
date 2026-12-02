import unittest
from unittest.mock import Mock, patch

from monitor_conexao_ivb import consultar, notificar, testar


class MonitorTest(unittest.TestCase):
    @patch('monitor_conexao_ivb.abrir_leitura')
    def test_caminho_vem_de_consulta_somente_leitura(self, abrir):
        c = Mock()
        abrir.return_value = (c, 'identidade')
        c.fetchone.return_value = ('C:/Dados/ESTOQUE.FDB',)
        for lado in ('principal', 'auxiliar'):
            enviar = Mock()
            self.assertEqual(testar(lambda: consultar(lado, 'arquivo', Mock()), enviar, (ValueError,)), 'ok')
            c.execute.assert_called_with('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
            enviar.assert_called_once_with({'estado': 'ok', 'caminho': c.fetchone.return_value[0]})

    def test_falha_banco_difere_de_falha_https(self):
        envio = Mock()
        self.assertEqual(testar(Mock(side_effect=ValueError), envio, (ValueError,)), 'falha')
        envio.assert_called_once_with({'estado': 'falha'})
        envio = Mock(side_effect=OSError)
        with self.assertRaises(OSError):
            testar(lambda: 'C:/Dados/banco', envio, (ValueError,))
        self.assertEqual(envio.call_count, 1)

    @patch('monitor_conexao_ivb.build_opener')
    def test_login_ou_resposta_inesperada_nao_confirma(self, construir):
        from unittest.mock import MagicMock
        resposta = MagicMock()
        construir.return_value.open.return_value = resposta
        inner = resposta.__enter__.return_value
        for status in (200, 302):
            inner.status = status
            with self.assertRaises(ValueError):
                notificar(1, 'auxiliar', 'teste', {'estado': 'falha'})
        inner.status = 204
        notificar(1, 'auxiliar', 'teste', {'estado': 'falha'})
        req = construir.return_value.open.call_args.args[0]
        self.assertTrue(req.full_url.startswith('https://www.superdunga.com.br/'))
        self.assertTrue(req.full_url.endswith('empresa=1&lado=auxiliar'))
