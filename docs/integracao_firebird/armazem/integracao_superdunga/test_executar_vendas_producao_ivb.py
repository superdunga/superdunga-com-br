import hashlib
from decimal import Decimal
from datetime import date, datetime
from types import SimpleNamespace
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
import sqlite3
from unittest.mock import Mock, patch

from executar_vendas_producao_ivb import (
    RelatorioVendasInterrompido, VendasAguardandoConferencia, conferir_reserva_local, executar_vendas_manual,
    executor_da_fila_vendas, integrar_vendas, novo_relatorio_vendas, processar_pedido_vendas,
)
from plano_cadastros_manual_ivb import assinatura
from planejar_vendas_producao_ivb import itens_previa
from homologar_vendas_ivb import VendaParaRevisar, preparar_no_auxiliar
from consultar_substitutos_ivb import sugerir
from parametros_vendas_ivb import consulta_vendas, janela_vendas_producao, parametros_vendas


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

    def test_retomada_da_reserva_exige_prova_local_e_usa_diario_uma_vez(self):
        a, b = 'a' * 32, 'b' * 32
        self.aux.side_effect = RuntimeError('begin')
        with self.assertRaises(RuntimeError):
            self.rodar()
        self.assertIsNone(conferir_reserva_local(self.diario))
        log = self.diario.with_name('vendas-diagnostico.log')
        linhas = ['etapa=inicio', 'etapa=gravacao_auxiliar aptas=1',
                  'etapa=gravacao_auxiliar venda=- erro=DatabaseError motivo=SQLCODE: -901; '
                  'lock conflict on no wait transaction codigos=[-901, 335544345] '
                  'local=gravar_documentos_producao_ivb.py:224:iniciar_reserva',
                  'etapa=recibo_local situacao=conferencia integradas=0', 'etapa=recibo_confirmado']
        conteudo = ''.join(f'INFO pedido={a} {e}\n' for e in linhas)
        log.write_text(conteudo.replace('iniciar_reserva', 'inserir_documento'), encoding='utf-8')
        self.assertIsNone(conferir_reserva_local(self.diario))
        log.write_text(conteudo, encoding='utf-8')
        self.assertEqual(a, conferir_reserva_local(self.diario))
        self.aux.side_effect = lambda _, dados: hashlib.sha256(dados).hexdigest()
        self.assertEqual(1, executar_vendas_manual(self.diario, b, self.plano, self.aux, self.princ, reserva_de=a)['integradas'])
        with self.assertRaises(VendasAguardandoConferencia):
            self.rodar('b')
        self.assertIsNone(conferir_reserva_local(self.diario))
        self.princ.assert_called_once()

    def test_auxiliar_sem_comprovante_nao_marca_principal(self):
        self.aux.side_effect = None
        self.aux.return_value = 'prova incorreta'
        with self.assertRaises(VendasAguardandoConferencia):
            self.rodar()
        self.princ.assert_not_called()

    def test_mesmo_pedido_role_antes_do_insert(self):
        pedido = 'a' * 32
        self.aux.side_effect = ValueError('Conta ou role fora do escopo.')
        with self.assertRaises(ValueError):
            self.rodar()
        linhas = ['etapa=inicio', 'etapa=gravacao_auxiliar aptas=1',
                  'etapa=gravacao_auxiliar venda=- erro=ValueError motivo=Conta ou role fora do escopo. '
                  'codigos=[] local=gravar_documentos_producao_ivb.py:353:executar',
                  'etapa=recibo_local situacao=conferencia integradas=0', 'etapa=recibo_confirmado']
        self.diario.with_name('vendas-diagnostico.log').write_text(
            ''.join(f'INFO pedido={pedido} {e}\n' for e in linhas), encoding='utf-8')
        self.assertEqual((pedido, 'role'), conferir_reserva_local(self.diario))
        self.aux.side_effect = lambda _, dados: hashlib.sha256(dados).hexdigest()
        def repetir():
            return executar_vendas_manual(self.diario, pedido, self.plano, self.aux, self.princ, reserva_de=pedido)
        self.assertEqual(1, repetir()['integradas'])
        with self.assertRaises(VendasAguardandoConferencia):
            repetir()
        self.princ.assert_called_once()

    def test_cancelamento_por_painel_com_diario_antigo(self):
        from executar_vendas_producao_ivb import arquivar_cancelamento
        a, b = 'a' * 32, 'b' * 32
        self.aux.side_effect = ValueError('Conta ou role fora do escopo.')
        with self.assertRaises(ValueError):
            self.rodar()
        cmd = dict(id=b, vendas=[42], permitidos=[b, a])
        banco = Mock(return_value=None)
        with self.assertRaises(ValueError):
            arquivar_cancelamento(self.diario, cmd, banco)
        banco.assert_not_called()
        linhas = ['etapa=inicio', 'etapa=gravacao_auxiliar aptas=1',
                  'etapa=gravacao_auxiliar venda=- erro=ValueError motivo=Conta ou role fora do escopo. '
                  'codigos=[] local=gravar_documentos_producao_ivb.py:353:executar',
                  'etapa=recibo_local situacao=conferencia integradas=0', 'etapa=recibo_confirmado']
        self.diario.with_name('vendas-diagnostico.log').write_text(
            ''.join(f'INFO pedido={a} {e}\n' for e in linhas), encoding='utf-8')
        with self.assertRaises(ValueError):
            arquivar_cancelamento(self.diario, cmd, Mock(side_effect=ValueError('venda presente')))
        self.assertEqual((a, 'role'), conferir_reserva_local(self.diario))
        for _ in range(2):
            arquivar_cancelamento(self.diario, cmd, banco)
        for id_antigo in ('a', 'b'):
            with self.assertRaises(VendasAguardandoConferencia):
                self.rodar(id_antigo)
        self.assertIsNone(conferir_reserva_local(self.diario))
        self.aux.assert_called_once()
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

    def test_falha_do_planejamento_registra_venda_e_codigos_somente_no_log_local(self):
        pedido = dict(id='a' * 32, fim='2026-12-01', config={}, trocas=[],
                      modo='gravar', selecionadas=[dict(origem=22, hash='b' * 64)])
        erro_fb = type('DatabaseError', (Exception,), {'__module__': 'fdb.fbcore'})
        rel = novo_relatorio_vendas()
        rel.update(etapa='planejamento', selecionadas=1)
        def executar(_):
            try:
                raise erro_fb('SQLCODE: -551\n- no permission for SELECT access to TABLE EST007\n'
                              '- SQL com dado_privado', -551, 335544352)
            except erro_fb as causa:
                falha = RelatorioVendasInterrompido(rel, [])
                falha.venda = 22
                raise falha from causa

        postar = Mock(side_effect=[{'pedido': pedido}, {'ok': True}])
        with self.assertLogs('ivb.vendas.manual', 'INFO') as log:
            processar_pedido_vendas(postar, self.diario.with_suffix('.json'), executar)
        texto = '\n'.join(log.output)
        for detalhe in (pedido['id'], 'etapa=planejamento venda=22', 'DatabaseError', 'TABLE EST007',
                        '-551', '335544352', 'etapa=recibo_confirmado'):
            self.assertIn(detalhe, texto)
        self.assertNotIn('dado_privado', texto)
        self.assertEqual(postar.call_args.args[1]['resultado'],
                         dict(situacao='conferencia', integradas=0, pendencias=[], relatorio=rel))

    def test_recibo_web_inclui_os_recebimentos_da_previa(self):
        pedido = {'id': 'a' * 32, 'fim': '2026-12-02', 'config': {}, 'trocas': [],
                  'modo': 'previa', 'selecionadas': []}
        grupos = [{'origem': 126233, 'cm': 2, 'valor': '20.90'}]
        executar = Mock(return_value={'integradas': 0, 'pendencias': [], 'previa_recebimentos': grupos})
        postar = Mock(side_effect=[{'pedido': pedido}, {'ok': True}])
        self.assertTrue(processar_pedido_vendas(postar, self.diario.with_suffix('.json'), executar))
        self.assertEqual(grupos, postar.call_args.args[1]['resultado']['previa_recebimentos'])

    def test_progresso_e_exclusivo_da_previa_e_falha_de_transporte_nao_a_interrompe(self):
        postar = Mock(side_effect=OSError('sem resposta'))
        executar = executor_da_fila_vendas(self.diario, mapa={}, mapa_vendas={}, conexoes={},
                                          empresa=1, postar_progresso=postar)
        pedido = {'id': 'a' * 32, 'fim': '2026-12-02', 'config': {}, 'trocas': [],
                  'modo': 'previa', 'selecionadas': []}
        with patch('executar_vendas_producao_ivb.integrar_vendas') as integrar:
            executar(pedido)
            integrar.call_args.kwargs['progresso']('estoque')
            postar.assert_called_once_with('etapa_previa_vendas', {'id': pedido['id'], 'etapa': 'estoque'})
            executar(dict(pedido, modo='gravar', selecionadas=[{'origem': 22, 'hash': 'b' * 64}]))
            self.assertIsNone(integrar.call_args.kwargs['progresso'])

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

    def test_previa_avalia_todos_os_codigos_sem_mudar_regra_de_gravacao(self):
        entrada = {'venda': {'VENDACONTADOR': 22}, 'itens': [
            {'VENDACONTA': i, 'PRODUTO': codigo, 'QTDE': 2}
            for i, codigo in enumerate(('000001', '000002', '000003'), 1)
        ]}
        plano = {'itens': [{'campos': item} for item in entrada['itens']]}
        cursor = Mock()
        cursor.execute.return_value.fetchall.return_value = []
        cursor.execute.return_value.fetchone.side_effect = [('SEM SALDO', 0), None, ('COM ESTOQUE', 9)]
        diagnostico = {}
        with patch('homologar_vendas_ivb.preparar_venda', return_value=plano):
            with self.assertRaises(VendaParaRevisar) as erro:
                preparar_no_auxiliar(cursor, {}, entrada, False, numero_provisorio=1, diagnostico=diagnostico)
            self.assertEqual('000001', erro.exception.detalhes['produto'])
            self.assertEqual(['000002'], [e.detalhes['produto'] for e in erro.exception.detalhes['outros_problemas']])
            itens = itens_previa(entrada, erro.exception.detalhes['itens_planejados'], {}, diagnostico)
            self.assertEqual('COM ESTOQUE', itens[2]['descricao_auxiliar'])
            self.assertEqual('9', itens[2]['saldo'])
            cursor.reset_mock()
            cursor.execute.return_value.fetchone.side_effect = [('SEM SALDO', 0)]
            with self.assertRaisesRegex(VendaParaRevisar, 'Estoque insuficiente'):
                preparar_no_auxiliar(cursor, {}, entrada, False, numero_provisorio=1)
            self.assertEqual(1, cursor.execute.return_value.fetchone.call_count)

    def test_alternativas_mantem_a_primeira_sugestao_e_nao_repetem_codigo(self):
        cursor = Mock()
        cursor.fetchone.return_value = (2, Decimal('10'), 'UN', '02071422')
        principal = ('000002', 'Mais proximo', Decimal('10'))
        cursor.fetchall.side_effect = [
            [principal],
            [principal, ('000003', 'Mesmo preco', Decimal('8'))],
            [principal, ('000005', 'Mesmo NCM', Decimal('7'))],
            [principal, ('000003', 'Mesmo preco', Decimal('8')), ('000004', 'Outro grupo', Decimal('6'))],
        ]
        resultado = sugerir(cursor, '000001', Decimal('2'), listar_alternativas=True)
        self.assertEqual('000002', resultado['codigo'])
        self.assertEqual('mesmo_grupo_ncm_faixa_preco', resultado['criterio'])
        self.assertEqual('mesmo_ncm_faixa_preco', resultado['alternativas'][0]['criterio'])
        self.assertEqual('mesmo_ncm_com_saldo', resultado['alternativas'][1]['criterio'])
        self.assertEqual('qualquer_grupo_com_saldo', resultado['alternativas'][2]['criterio'])
        for chamada in cursor.execute.call_args_list[1:4]:
            self.assertIn('TRIM(E.NCM) = ?', chamada.args[0])
            self.assertIn('02071422', chamada.args[1])
        self.assertNotIn('E.NCM', cursor.execute.call_args.args[0])
        self.assertEqual(['000003', '000005', '000004'], [a['codigo'] for a in resultado['alternativas']])

    def test_previa_128798_mesmo_ncm_sem_grupo_ou_preco(self):
        cursor = Mock()
        cursor.fetchone.side_effect = [(1, 3, 'UN', '19019020'), None, None,
                                        ('004009', 'SACHE D. DE LEITE FLAMBOYANT', Decimal('455.26'))]
        resultado = sugerir(cursor, '002605', Decimal('1'), leitura_producao=True)
        self.assertEqual('004009', resultado['codigo'])
        self.assertEqual('mesmo_ncm_com_saldo', resultado['criterio'])
        sql, args = cursor.execute.call_args.args
        self.assertNotIn('E.GRUPO', sql)
        self.assertNotIn('PVENDA1', sql)
        self.assertIn('E.SALDO >= ?', sql)
        self.assertEqual(('19019020', Decimal('1')), args[-2:])

    def test_sem_ncm_so_quarta_prioridade(self):
        for ncm in (None, '   '):
            cursor = Mock()
            cursor.fetchone.side_effect = [(2, 10, 'UN', ncm), ('000002', 'Alternativa', 9)]
            resultado = sugerir(cursor, '000001', Decimal('2'))
            self.assertEqual('qualquer_grupo_com_saldo', resultado['criterio'])
            self.assertEqual(2, cursor.execute.call_count)

    def test_falha_na_previa_nao_deixa_lote_em_conferencia(self):
        pedido = dict(id='a' * 32, fim='2026-12-02', config={}, trocas=[], modo='previa', selecionadas=[])
        postar = Mock(side_effect=[{'pedido': pedido}, {'ok': True}])
        processar_pedido_vendas(postar, self.diario.with_suffix('.json'), Mock(side_effect=OSError))
        resultado = postar.call_args.args[1]['resultado']
        self.assertEqual('consulta_falhou', resultado['revisar_previa'])
        self.assertEqual('concluido', resultado['situacao'])

    def test_intervalo_filtra_por_minuto_sem_perder_segundos_no_final(self):
        dia = date(2026, 12, 2)
        config = parametros_vendas({'DataInicialVendas': dia.isoformat()})
        self.assertEqual((datetime(2026, 12, 2), datetime(2026, 12, 3)), janela_vendas_producao(dia, config))
        config['HoraInicialVendas'] = '10:30'
        with self.assertRaises(ValueError):
            janela_vendas_producao(datetime(2026, 12, 2, 10, 29), config)
        janela = janela_vendas_producao(datetime(2026, 12, 2, 10, 30), config)
        sql, params = consulta_vendas((1, *janela), config, por_minuto=True)
        con = sqlite3.connect(':memory:')
        self.addCleanup(con.close)
        con.execute('CREATE TABLE EST007 (VENDACONTADOR, DTVENDA TEXT, DTLANC TEXT, CMCONTADOR, EMPRESA, REGIMPORT, CANCELADO, DTCANCELADO, TIPOVENDA, FINANCGERADO)')
        for numero, hora in enumerate(('10:29:59', '10:30:00', '10:30:59.9999', '10:31:00'), 1):
            con.execute("INSERT INTO EST007 VALUES (?, ?, ?, 2, 1, 'N', 'N', NULL, 'VE', 'S')", (numero, f'{dia} 00:00:00', f'{dia} {hora}'))
        params = tuple(valor.isoformat(sep=' ') if isinstance(valor, datetime) else valor for valor in params)
        self.assertEqual([2, 3], [v[0] for v in con.execute(sql, params)])

    def test_previa_nao_grava_e_execucao_exige_mesmos_documentos_aprovados(self):
        conexoes = {}
        for lado in ('principal', 'auxiliar'):
            con = Mock()
            con.cursor.return_value.execute.return_value.fetchone.return_value = ('LEITOR', 'SD_IVB_VENDAS_RO_E1')
            conexoes[lado] = dict(leitura=Mock(return_value=con), escrita=Mock(), usuario_leitura='LEITOR',
                                  usuario_escrita='GRAVADOR', caminho=lado, identidade='banco')

        cms = {22: 2, 23: 3}

        def planejar(*args, **kw):
            if kw['progresso']:
                kw['progresso']('coleta')
                kw['progresso']('estoque')
            docs = [dict(origem=i) for i in (22, 23) if kw['selecionadas'] is None or i in kw['selecionadas']]
            kw['recebimentos'].update({f'{i}:{cm}': dict(origem=i, cm=cm, motivo=None, valor='10.00')
                                       for i, cm in cms.items()})
            if kw['detalhes'] is not None:
                kw['detalhes'].update({doc['origem']: {'itens': [], 'data_venda': '2026-11-30T10:30'} for doc in docs})
            kw['relatorio']['selecionadas'] = len(docs)
            return dict(self.plano, documentos=docs, hash_documentos=assinatura(docs), pendentes=[])

        fdb = SimpleNamespace(**dict.fromkeys(('isc_tpb_version3', 'isc_tpb_read', 'isc_tpb_concurrency', 'isc_tpb_nowait'), 3))
        modulo = 'executar_vendas_producao_ivb.'
        with patch.dict('sys.modules', {'fdb': fdb}), patch(modulo + 'identidade', return_value='banco'), \
                patch(modulo + 'contratos_documentos'), patch(modulo + 'executor_documentos', side_effect=[self.princ, self.aux] * 4), \
                patch(modulo + 'planejar_vendas', side_effect=planejar):
            def rodar(**opcoes):
                return integrar_vendas(self.diario, 'a' * 32, date(2026, 11, 30), config={}, mapa={}, mapa_vendas={},
                                       conexoes=conexoes, **opcoes)
            etapas = []
            previa = rodar(progresso=etapas.append)
            self.assertEqual(etapas, ['conexao_principal', 'conexao_auxiliar', 'coleta', 'estoque', 'relatorio'])
            self.assertEqual([22, 23], [v['origem'] for v in previa['previa_vendas']])
            self.assertEqual([(22, 2), (23, 3)], [(r['origem'], r['cm']) for r in previa['previa_recebimentos']])
            self.assertEqual('2026-11-30T10:30', previa['previa_vendas'][0]['data_venda'])
            self.assertEqual('dados_alterados', rodar(modo='gravar', aprovadas={22: 'a' * 64})['revisar_previa'])
            self.aux.assert_not_called()
            self.princ.assert_not_called()
            hash_aprovado = previa['previa_vendas'][0]['hash']
            cms[22] = 15
            self.assertEqual('dados_alterados', rodar(modo='gravar', aprovadas={22: hash_aprovado})['revisar_previa'])
            self.aux.assert_not_called()
            self.princ.assert_not_called()
            cms[22] = 2
            retorno = rodar(modo='gravar', aprovadas={22: hash_aprovado})
            self.assertEqual([22], retorno['relatorio']['vendas_confirmadas_auxiliar'])
            self.aux.assert_called_once()
            self.princ.assert_called_once()
