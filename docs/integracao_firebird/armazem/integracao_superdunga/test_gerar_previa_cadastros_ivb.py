import sys
import unittest
from types import SimpleNamespace
from unittest.mock import MagicMock, patch

from gerar_previa_cadastros_ivb import CADASTROS, gerar_previa
from agente_previa_ivb import executar_um_pedido


class PreviaCadastrosTest(unittest.TestCase):
    def setUp(self):
        self.principal, self.auxiliar = MagicMock(), MagicMock()
        driver = SimpleNamespace(isc_tpb_version3=3, isc_tpb_read=8, isc_tpb_concurrency=2, isc_tpb_nowait=7)
        modules = patch.dict(sys.modules, {'fdb.ibase': driver})
        modules.start()
        self.addCleanup(modules.stop)

    def test_classifica_pela_chave_do_ivb_sem_gravar(self):
        origem = self.principal.cursor.return_value
        destino = self.auxiliar.cursor.return_value
        stamp = '2026-12-02 09:00:00'
        linhas = {'EST003': [(10, 4, 'BEBIDAS', stamp)], 'EST004': [('000001', 'GELATINA  ', stamp)]}
        origem.execute.side_effect = lambda sql, _: setattr(
            origem.__iter__, 'return_value', linhas.get(sql.split(' FROM ')[1].split()[0], [])
        )
        destino.fetchone.side_effect = [None, ('GELATINA',)]

        previa = gerar_previa(self.principal, self.auxiliar)
        self.assertEqual(list(previa['tabelas']), list(CADASTROS))
        subgrupo = previa['tabelas']['EST003'][0]
        self.assertEqual(subgrupo['chave'], {'GRUPOCONTA': '10', 'SUBGCONTADOR': '4'})
        self.assertEqual(subgrupo['acao'], 'incluir')
        produto = previa['tabelas']['EST004'][0]
        self.assertEqual(produto['chave'], {'CODPRODUTO': '000001'})
        self.assertEqual(produto['acao'], 'atualizar')
        self.assertEqual(produto['regstamp_origem'], stamp)
        self.assertEqual(produto['descricao_principal'], produto['descricao_auxiliar'])
        self.assertTrue(all("REGIMPORT = 'N'" in c.args[0] and c.args[1] == (1,)
                            for c in origem.execute.call_args_list))
        self.assertIn('GRUPOCONTA = ? AND SUBGCONTADOR = ?', destino.execute.call_args_list[0].args[0])
        self.assertEqual(destino.execute.call_args_list[0].args[1], (1, 10, 4))
        self.assertTrue(all(c.args[0].startswith('SELECT') for c in destino.execute.call_args_list))
        for banco in (self.principal, self.auxiliar):
            banco.begin.assert_called_once_with(tpb=bytes((3, 8, 2, 7)))
            banco.rollback.assert_called_once()
            banco.commit.assert_not_called()

    def test_falha_no_auxiliar_cancela_a_previa(self):
        self.principal.cursor.return_value.__iter__.return_value = [(1, 'GRUPO')]
        self.auxiliar.cursor.return_value.execute.side_effect = RuntimeError('Falha no auxiliar')
        with self.assertRaisesRegex(RuntimeError, 'Falha no auxiliar'):
            gerar_previa(self.principal, self.auxiliar)
        self.principal.rollback.assert_called_once()
        self.auxiliar.rollback.assert_called_once()

    def test_tabelas_desativadas_nao_sao_consultadas(self):
        previa = gerar_previa(self.principal, self.auxiliar, ['EST004', 'CR002'])
        origem = self.principal.cursor.return_value
        consultas = {c.args[0].split(' FROM ')[1].split()[0] for c in origem.execute.call_args_list}
        self.assertEqual(consultas, set(CADASTROS) - {'EST004', 'CR002'})
        self.assertEqual(previa['tabelas']['EST004'], [])
        self.assertEqual(previa['tabelas_ignoradas'], ['EST004', 'CR002'])

    @patch('agente_previa_ivb.publicar_resultado')
    @patch('agente_previa_ivb.postar')
    def test_agente_aplica_apenas_filtros_conhecidos(self, postar, publicar):
        consulta = MagicMock(return_value={})
        postar.return_value = {'pedido': 'a' * 32, 'ignorar': ['EST004']}
        executar_um_pedido(None, 'https://teste', consulta)
        consulta.assert_called_once_with(['EST004'])
        consulta.reset_mock()
        postar.return_value['ignorar'] = ['EST000']
        with self.assertLogs(level='ERROR'):
            executar_um_pedido(None, 'https://teste', consulta)
        consulta.assert_not_called()
        self.assertIn(b'"previa": null', publicar.call_args.args[-1])


if __name__ == '__main__':
    unittest.main()
