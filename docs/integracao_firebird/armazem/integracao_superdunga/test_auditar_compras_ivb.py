import sys
import unittest
from types import SimpleNamespace
from unittest.mock import MagicMock, patch

from auditar_compras_ivb import ATRIBUTOS, TABELAS, coletar_metadados, comparar


class AuditarComprasIvbTest(unittest.TestCase):
    def setUp(self):
        def contrato(tabela):
            return {'tabela': tabela, 'colunas_destino': ['CAMPO'],
                    'ligacoes': {'CAMPO': {'tipo': 'leitura_jdbc', 'campo_lido': 'CAMPO_ORIGEM'}}}

        self.mapa = {'compras': [{'cabecalho': contrato('EST005'), 'itens': contrato(t)} for t in ('EST006', 'EST022')],
                     'financeiro_compra': {t: contrato(t) for t in ('CP001', 'BNC001')},
                     'conhecimento_transporte': contrato('EST043')}

    def test_distingue_metadado_nao_coletado_de_coluna_ausente(self):
        principal = {'BNC001': {'colunas': [{'nome': 'CAMPO_ORIGEM', 'tipo': 14}]}}
        relatorio = comparar(self.mapa, principal, {})
        bnc = relatorio['tabelas']['BNC001']
        self.assertEqual(bnc['situacao'], 'nao_verificado')
        self.assertIn('MOVCONTADOR', bnc['ausentes_no_principal'])
        self.assertIsNone(bnc['ausentes_no_auxiliar'])
        self.assertFalse(relatorio['gravacao_habilitada'])

    def test_compara_coluna_fonte_com_destino_e_aponta_obrigatoria_extra(self):
        principal = {'EST043': {'colunas': {'CAMPO_ORIGEM': {'tipo': 14, 'escala': 0}}}}
        auxiliar = {'EST043': {'colunas': {'CAMPO': {'tipo': 14, 'escala': -2},
                                          'NOVO': {'not_null_coluna': 1, 'tem_default': 0, 'calculado': 0}},
                               'gatilhos_ativos': [['BI_EST043', 1, 0]], 'chaves': []}}
        frete = comparar(self.mapa, principal, auxiliar)['tabelas']['EST043']
        self.assertEqual(frete['metadados_diferentes'], {'CAMPO': ['escala']})
        self.assertEqual(frete['campos_obrigatorios_fora_do_ivb'], ['NOVO'])
        self.assertEqual(frete['gatilhos_ativos_auxiliar'], [['BI_EST043', 1, 0]])

    def test_coleta_somente_definicoes_em_transacao_somente_leitura(self):
        conexao = MagicMock()
        cursor = conexao.cursor.return_value
        linhas = [list(('EMPRESA', *([None] * len(ATRIBUTOS))))]
        cursor.__iter__.side_effect = iter([iter(seq) for _ in TABELAS for seq in (linhas, [], [])])
        driver = SimpleNamespace(isc_tpb_version3=3, isc_tpb_read=8, isc_tpb_concurrency=2, isc_tpb_nowait=7)
        with patch.dict(sys.modules, {'fdb.ibase': driver}):
            dump = coletar_metadados(conexao)
        self.assertEqual(tuple(dump['tabelas']), TABELAS)
        self.assertTrue(all('RDB$' in c.args[0] and c.args[0].lstrip().startswith('SELECT ')
                            for c in cursor.execute.call_args_list))
        conexao.begin.assert_called_once_with(tpb=bytes((3, 8, 2, 7)))
        conexao.commit.assert_not_called()
        conexao.rollback.assert_called_once()
        cursor.close.assert_called_once()


if __name__ == '__main__':
    unittest.main()
