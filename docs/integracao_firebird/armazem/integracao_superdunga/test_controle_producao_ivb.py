from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest

from controle_producao_ivb import ControleProducao, FASES, FASES_COM_GRAVACAO, LoteBloqueado
from coordenar_conectores_ivb import executar_fase


class TesteControleProducao(unittest.TestCase):
    def setUp(self):
        tmp = TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.arquivo = Path(tmp.name) / 'diario.sqlite'
        self.controle = ControleProducao(self.arquivo)
        self.identidades = {'principal': 'a' * 64, 'auxiliar': 'b' * 64}

    def aprovar(self, **opcoes):
        return self.controle.aprovar(**({
            'empresa': 1, 'automatico': False, 'previa': 'f' * 64,
            'identidades': self.identidades, 'aprovado_por': 'master',
        } | opcoes))

    def iniciar(self, lote, fase):
        return self.controle.iniciar(lote, fase, identidades=self.identidades)

    def resultado(self, situacao='confirmado'):
        return {'situacao': situacao, 'integrados': [{'codigo': '000001'}],
                'pendentes': [{'codigo': '000002', 'motivo': 'revisao'}]}

    def test_escopo_estrito(self):
        for extra in ({'empresa': 4}, {'automatico': True}, {'previa': ''},
                      {'identidades': {'principal': 'a' * 64, 'auxiliar': 'a' * 64}}):
            with self.subTest(extra=extra), self.assertRaises(ValueError):
                self.aprovar(**extra)

    def test_ordem_e_relatorio(self):
        lote = self.aprovar()
        with self.assertRaises(LoteBloqueado):
            self.iniciar(lote, 'vendas_aptas')
        with self.assertRaises(LoteBloqueado):
            self.controle.iniciar(lote, 'cadastros', identidades={})
        for fase in FASES:
            tentativa = self.iniciar(lote, fase)
            with self.assertRaises(LoteBloqueado):
                self.controle.concluir(lote, 'tentativa_diferente', resultado=self.resultado())
            if fase in FASES_COM_GRAVACAO:
                with self.assertRaises(LoteBloqueado):
                    self.controle.concluir(lote, tentativa, resultado=self.resultado())
                self.controle.registrar_auxiliar(lote, tentativa, operacoes=self.resultado()['integrados'])
            self.controle.concluir(lote, tentativa, resultado=self.resultado())
        relatorio = self.controle.relatorio(lote)
        self.assertEqual('concluido', relatorio['situacao'])
        self.assertEqual(list(FASES), [r['fase'] for r in relatorio['fases']])
        self.assertEqual('000002', relatorio['fases'][-1]['pendentes'][0]['codigo'])
        with self.assertRaises(LoteBloqueado):
            self.aprovar()
        self.aprovar(previa='e' * 64)

    def test_interrupcao_bloqueia_outro_processo(self):
        lote = self.aprovar()
        self.iniciar(lote, 'cadastros')
        outro = ControleProducao(self.arquivo)
        self.assertEqual('em_execucao', outro.relatorio(lote)['situacao'])
        with self.assertRaises(LoteBloqueado):
            outro.iniciar(lote, 'cadastros', identidades=self.identidades)
        with self.assertRaises(LoteBloqueado):
            self.aprovar(previa='e' * 64)

    def test_confirmacao_inconclusiva_nao_avanca(self):
        lote = self.aprovar()
        tentativa = self.iniciar(lote, 'cadastros')
        self.controle.concluir(lote, tentativa, resultado=self.resultado('inconclusivo'))
        with self.assertRaises(LoteBloqueado):
            self.iniciar(lote, 'compras_cte')
        relatorio = ControleProducao(self.arquivo).relatorio(lote)
        self.assertEqual('conferencia_manual', relatorio['situacao'])
        self.assertEqual('cadastros', relatorio['fase_atual'])

    def test_duas_requisicoes_concorrentes_nao_reservam_a_mesma_fase(self):
        lote = self.aprovar()

        def concorrer(_):
            try:
                self.iniciar(lote, 'cadastros')
            except LoteBloqueado:
                return False
            return True

        with ThreadPoolExecutor(max_workers=2) as pool:
            self.assertEqual([False, True], sorted(pool.map(concorrer, range(2))))

    def test_recibo_de_outro_lote_nao_chega_ao_principal(self):
        lote = self.aprovar()

        def auxiliar(pedido):
            return {**pedido, **self.resultado(), 'lado': 'auxiliar', 'lote': 'outro'}

        def principal(*args):
            self.fail('Uma entrega invalida nao autoriza a marcacao da origem.')

        r = executar_fase(self.controle, lote, 'cadastros', identidades=self.identidades,
                          auxiliar=auxiliar, principal=principal)
        self.assertEqual('conferencia_manual', r['situacao'])
        self.assertEqual('retorno_auxiliar', r['fases'][0]['etapa'])
        self.assertEqual([], r['confirmacoes_auxiliar'])

    def test_interrupcao_apos_recibo_permanece_bloqueada_apos_reiniciar(self):
        lote = self.aprovar()

        def auxiliar(pedido):
            return {**pedido, **self.resultado(), 'lado': 'auxiliar'}

        def principal(*args):
            raise SystemExit(1)

        with self.assertRaises(SystemExit):
            executar_fase(self.controle, lote, 'cadastros', identidades=self.identidades,
                          auxiliar=auxiliar, principal=principal)
        novo = ControleProducao(self.arquivo)
        self.assertEqual('em_execucao', novo.relatorio(lote)['situacao'])
        self.assertEqual(self.resultado()['integrados'],
                         novo.relatorio(lote)['confirmacoes_auxiliar'][0]['operacoes'])
        with self.assertRaises(LoteBloqueado):
            executar_fase(novo, lote, 'cadastros', identidades=self.identidades,
                          auxiliar=auxiliar, principal=principal)


if __name__ == '__main__':
    unittest.main()
