import hashlib
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import Mock

from executar_vendas_producao_ivb import VendasAguardandoConferencia, executar_vendas_manual, processar_pedido_vendas
from plano_cadastros_manual_ivb import assinatura


class ExecucaoManualVendasTest(unittest.TestCase):
    def setUp(self):
        pasta = TemporaryDirectory()
        self.addCleanup(pasta.cleanup)
        self.diario = Path(pasta.name) / 'vendas.sqlite'
        docs = [{'origem': 22}]
        self.plano = {'empresa': 1, 'fase': 'vendas_aptas', 'automatico': False,
                      'documentos': docs, 'hash_documentos': assinatura(docs)}
        self.aux = Mock(side_effect=lambda _, dados: hashlib.sha256(dados).hexdigest())
        self.princ = Mock(side_effect=lambda p, _: p['prova_auxiliar'])

    def rodar(self, id_lote='a'):
        return executar_vendas_manual(self.diario, id_lote * 32, self.plano, self.aux, self.princ)

    def test_reenvio_de_pedido_nao_grava_ou_marca_novamente(self):
        self.assertEqual(self.rodar(), {'integradas': 1, 'repetido': False})
        self.assertEqual(self.rodar(), {'integradas': 1, 'repetido': True})
        self.aux.assert_called_once()
        self.princ.assert_called_once()

    def test_commit_auxiliar_sem_marcacao_bloqueia_novo_pedido(self):
        self.princ.side_effect = RuntimeError('Conexao caiu')
        with self.assertRaisesRegex(RuntimeError, 'Conexao caiu'):
            self.rodar()
        for id_lote in ('a', 'b'):
            with self.assertRaises(VendasAguardandoConferencia):
                self.rodar(id_lote)
        self.aux.assert_called_once()
        self.princ.assert_called_once()

    def test_auxiliar_sem_comprovante_nao_marca_principal(self):
        self.aux.side_effect = None
        self.aux.return_value = 'prova incorreta'
        with self.assertRaises(VendasAguardandoConferencia):
            self.rodar()
        self.princ.assert_not_called()

    def test_recibo_web_reenviado_sem_reexecutar(self):
        outbox = self.diario.with_suffix('.json')
        pedido = {'id': 'a' * 32, 'fim': '2026-12-02', 'config': {}, 'trocas': []}
        executar = Mock(return_value={'integradas': 1, 'pendencias': []})
        postar = Mock(side_effect=[{'pedido': pedido}, OSError('resposta perdida'), {'ok': True}])
        with self.assertRaises(OSError):
            processar_pedido_vendas(postar, outbox, executar)
        self.assertTrue(processar_pedido_vendas(postar, outbox, executar))
        self.assertEqual(postar.call_args_list[1], postar.call_args_list[2])
        executar.assert_called_once_with(pedido)
