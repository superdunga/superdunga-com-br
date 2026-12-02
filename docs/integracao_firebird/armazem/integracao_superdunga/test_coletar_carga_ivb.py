import sys
import unittest
from types import SimpleNamespace
from unittest.mock import MagicMock, patch

from coletar_carga_ivb import coletar_carga_ivb, preparar_previa_cadastros_compras
from gerar_previa_cadastros_ivb import CADASTROS
from test_montar_carga_ivb import spec
import test_montar_carga_ivb


class ColetarCargaIvbTest(unittest.TestCase):
    def setUp(self):
        dados = test_montar_carga_ivb.MontarCargaIvbTest()
        dados.setUp()
        self.mapa, self.dados = dados.mapa, dados
        self.mapa.update(somente_leitura=True, gravacao_habilitada=False)
        self.mapa['cadastros'].extend(spec(t, list(chaves), ['EMPRESA']) for t, (chaves, _) in CADASTROS.items()
                                      if t != 'CP003')
        self.principal, self.auxiliar = MagicMock(), MagicMock()
        driver = SimpleNamespace(isc_tpb_version3=3, isc_tpb_read=8, isc_tpb_concurrency=2, isc_tpb_nowait=7)
        modulos = patch.dict(sys.modules, {'fdb.ibase': driver})
        modulos.start()
        self.addCleanup(modulos.stop)

    def carregar(self, chave_repetida=False):
        if chave_repetida:
            self.dados.nota['CHAVENFE'] = '1' * 44
        def origem(tabela, sql, args):
            if tabela == 'CP003':
                return [{**self.dados.pendente, 'FCONTADOR': 2, 'CGC': '123'}] if 'FCONTADOR = ?' not in sql else [{'CGC': '123'}]
            if tabela == 'EST005':
                return [self.dados.nota] if args == (1, 'RV') else []
            if tabela == 'EST006':
                return self.dados.itens
            if tabela == 'EST043':
                return [self.dados.fretes]
            if tabela in ('CP001', 'BNC001'):
                return self.dados.financeiro(args[1], args[2])[tabela]
            return []

        def auxiliar(tabela, sql, args):
            if tabela == 'EST005' and chave_repetida and 'CHAVENFE = ?' in sql:
                return [{'COMPRACONTADOR': 80}]
            return []

        for banco, ler in ((self.principal, origem), (self.auxiliar, auxiliar)):
            cursor = banco.cursor.return_value

            def execute(sql, args, c=cursor, f=ler):
                campos, depois = sql.removeprefix('SELECT ').split(' FROM ', 1)
                resposta = f(depois.split()[0], sql, args)
                c.__iter__.return_value = [tuple(linha[campo] for campo in campos.split(', ')) for linha in resposta]

            cursor.execute.side_effect = execute

    def test_coleta_e_monta_compras_e_frete_sem_data_ou_escrita(self):
        self.carregar()
        plano = preparar_previa_cadastros_compras(self.principal, self.auxiliar, self.mapa)
        compra = plano['etapas'][1]['registros'][0]
        self.assertEqual([linha['tabela'] for linha in compra['destino']], ['EST005', 'EST006', 'CP001', 'BNC001'])
        self.assertEqual(compra['destino'][0]['campos']['FORNECEDOR'], 2)
        self.assertEqual(plano['etapas'][2]['registros'][0]['origem'], 30)
        for banco in (self.principal, self.auxiliar):
            banco.begin.assert_called_once_with(tpb=bytes((3, 8, 2, 7)))
            banco.rollback.assert_called_once()
            banco.commit.assert_not_called()
            for sql, args in [c.args for c in banco.cursor.return_value.execute.call_args_list]:
                self.assertTrue(sql.startswith('SELECT '))
                self.assertEqual(args[0], 1)
                self.assertNotIn('DTCOMPRA >=', sql)

    def test_nao_monta_nota_com_chave_nfe_identica_no_auxiliar(self):
        self.carregar(chave_repetida=True)
        plano = preparar_previa_cadastros_compras(self.principal, self.auxiliar, self.mapa)
        compra = plano['etapas'][1]['registros'][0]
        self.assertEqual(compra['situacao'], 'revisar')
        self.assertEqual(compra['motivo'], 'chave_nfe_ja_presente_no_auxiliar')
        self.assertEqual(compra['ocorrencias'], [80])
        self.assertNotIn('marcar_origem_apos_conferencia', compra)
        self.assertNotIn('destino', compra)

    def test_consultas_de_compras_usam_o_codigo_do_banco_correto(self):
        self.carregar()
        preparar_previa_cadastros_compras(self.principal, self.auxiliar, self.mapa, empresa_destino=4)
        for banco, codigo in ((self.principal, 1), (self.auxiliar, 4)):
            chamadas = banco.cursor.return_value.execute.call_args_list
            self.assertTrue(chamadas)
            self.assertTrue(all(chamada.args[1][0] == codigo for chamada in chamadas))

    def test_falha_de_leitura_fecha_as_duas_transacoes(self):
        self.principal.cursor.return_value.execute.side_effect = RuntimeError('origem indisponivel')
        with self.assertRaisesRegex(RuntimeError, 'origem indisponivel'):
            coletar_carga_ivb(self.principal, self.auxiliar, self.mapa)
        self.principal.rollback.assert_called_once()
        self.auxiliar.rollback.assert_called_once()
        self.principal.commit.assert_not_called()
        self.auxiliar.commit.assert_not_called()


if __name__ == '__main__':
    unittest.main()
