import hashlib
from decimal import Decimal
from datetime import date
from types import SimpleNamespace
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import Mock, patch

from executar_vendas_producao_ivb import (
    RelatorioVendasInterrompido, VendasAguardandoConferencia, executar_vendas_manual,
    integrar_vendas, novo_relatorio_vendas, processar_pedido_vendas,
)
from plano_cadastros_manual_ivb import assinatura
from planejar_vendas_producao_ivb import itens_previa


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

    def test_relatorio_distingue_falhas_no_auxiliar_e_no_principal(self):
        for falha_no_auxiliar in (True, False):
            with self.subTest(falha_no_auxiliar=falha_no_auxiliar):
                relatorio = novo_relatorio_vendas()
                relatorio.update(selecionadas=2, aptas=1)
                pendencias = [{'origem': 33, 'motivo': 'saldo_insuficiente'}]
                aux = Mock(side_effect=OSError('aux')) if falha_no_auxiliar else self.aux
                princ = Mock(side_effect=OSError('origem'))
                pedido = dict(id=('a' if falha_no_auxiliar else 'b') * 32, fim='2026-12-02', config={}, trocas=[])

                def executar(_):
                    try:
                        executar_vendas_manual(self.diario.with_suffix('.' + pedido['id']), pedido['id'],
                                               self.plano, aux, princ, relatorio=relatorio)
                    except OSError as erro:
                        raise RelatorioVendasInterrompido(relatorio, pendencias) from erro

                postar = Mock(side_effect=[{'pedido': pedido}, {'ok': True}])
                processar_pedido_vendas(postar, self.diario.with_suffix('.json'), executar)
                recibo = postar.call_args.args[1]['resultado']
                self.assertEqual(recibo['situacao'], 'conferencia')
                self.assertEqual(recibo['pendencias'], pendencias)
                self.assertEqual(recibo['relatorio']['selecionadas'], 2)
                self.assertEqual(recibo['relatorio']['vendas_confirmadas_auxiliar'],
                                 None if falha_no_auxiliar else [22])
                self.assertEqual(recibo['relatorio']['etapa'],
                                 'gravacao_auxiliar' if falha_no_auxiliar else 'marcacao_principal')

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

    def test_destaques_distinguem_troca_e_quantidade(self):
        entrada = {'itens': [
            {'VENDACONTA': 1, 'PRODUTO': '000001', 'QTDE': Decimal('0.5')},
            {'VENDACONTA': 2, 'PRODUTO': '000003', 'QTDE': Decimal('2.00')},
        ]}
        antes, igual = itens_previa(entrada, {1: ('000002', Decimal('1'), 'N'),
                                             2: ('000003', Decimal('2'), 'N')}, {})
        self.assertEqual(('000001', '0.5', '000002', '1', True, True),
                         tuple(antes[k] for k in ('produto', 'quantidade', 'produto_auxiliar', 'quantidade_auxiliar',
                                                  'produto_alterado', 'quantidade_alterada')))
        self.assertFalse(igual['produto_alterado'])
        self.assertFalse(igual['quantidade_alterada'])

    def test_falha_na_previa_nao_deixa_lote_em_conferencia(self):
        pedido = dict(id='a' * 32, fim='2026-12-02', config={}, trocas=[], modo='previa', selecionadas=[])
        postar = Mock(side_effect=[{'pedido': pedido}, {'ok': True}])
        processar_pedido_vendas(postar, self.diario.with_suffix('.json'), Mock(side_effect=OSError))
        resultado = postar.call_args.args[1]['resultado']
        self.assertEqual('consulta_falhou', resultado['revisar_previa'])
        self.assertEqual('concluido', resultado['situacao'])

    def test_previa_nao_grava_e_execucao_exige_mesmos_documentos_aprovados(self):
        conexoes = {}
        for lado in ('principal', 'auxiliar'):
            con = Mock()
            con.cursor.return_value.execute.return_value.fetchone.return_value = ('LEITOR', 'SD_IVB_VENDAS_RO_E1')
            conexoes[lado] = dict(leitura=Mock(return_value=con), escrita=Mock(), usuario_leitura='LEITOR',
                                  usuario_escrita='GRAVADOR', caminho=lado, identidade='banco')

        def planejar(*args, **kw):
            docs = [dict(origem=i) for i in (22, 23) if kw['selecionadas'] is None or i in kw['selecionadas']]
            if kw['detalhes'] is not None:
                kw['detalhes'].update({doc['origem']: [] for doc in docs})
            kw['relatorio']['selecionadas'] = len(docs)
            return dict(self.plano, documentos=docs, hash_documentos=assinatura(docs), pendentes=[])

        fdb = SimpleNamespace(**dict.fromkeys(('isc_tpb_version3', 'isc_tpb_read', 'isc_tpb_concurrency', 'isc_tpb_nowait'), 3))
        modulo = 'executar_vendas_producao_ivb.'
        with patch.dict('sys.modules', {'fdb': fdb}), patch(modulo + 'identidade', return_value='banco'), \
                patch(modulo + 'contratos_documentos'), patch(modulo + 'executor_documentos', side_effect=[self.princ, self.aux] * 3), \
                patch(modulo + 'planejar_vendas', side_effect=planejar):
            def rodar(**opcoes):
                return integrar_vendas(self.diario, 'a' * 32, date(2026, 11, 30), config={}, mapa={}, mapa_vendas={},
                                       conexoes=conexoes, **opcoes)
            previa = rodar()
            self.assertEqual([22, 23], [v['origem'] for v in previa['previa_vendas']])
            self.assertEqual('dados_alterados', rodar(modo='gravar', aprovadas={22: 'a' * 64})['revisar_previa'])
            self.aux.assert_not_called()
            self.princ.assert_not_called()
            hash_aprovado = previa['previa_vendas'][0]['hash']
            retorno = rodar(modo='gravar', aprovadas={22: hash_aprovado})
            self.assertEqual([22], retorno['relatorio']['vendas_confirmadas_auxiliar'])
            self.aux.assert_called_once()
            self.princ.assert_called_once()
