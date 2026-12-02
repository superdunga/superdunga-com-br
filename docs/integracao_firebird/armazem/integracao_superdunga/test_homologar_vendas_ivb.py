import os
import unittest
from contextlib import closing
from datetime import datetime
from decimal import Decimal
from pathlib import Path
from zipfile import ZipFile

from controle_lote_vendas_ivb import confirmar_lote_teste, consultar_lote_teste, registrar_previa_teste
from homologar_vendas_ivb import (MarcacaoVendaPendente, confirmar_previa_teste, criar_auxiliar_teste, executar_aptas_teste,
                                 executar_e_marcar_teste, executar_lote_teste, estoque, prever_aptas_teste)
from mapear_vendas_ivb import mapear_vendas


DLL = os.getenv('IVB_FIREBIRD_TEST_DLL')
MODELO = os.getenv('IVB_FIREBIRD_MODELO_METADADOS')
JAR = os.getenv('IVB_TEST_JAR')


def linha(spec, **valores):
    return {**{v['campo_lido'].upper(): None for v in spec['ligacoes'].values() if v['tipo'] == 'leitura_jdbc'}, **valores}


@unittest.skipUnless(DLL and MODELO and JAR, 'Requer Firebird local, modelo de metadados e JAR original.')
class HomologarVendasIvbTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        import fdb

        cls.fdb = fdb
        fdb.load_api(str(Path(DLL).resolve(strict=True)))
        with ZipFile(JAR) as jar:
            cls.mapa = mapear_vendas(jar)

    def setUp(self):
        copia = criar_auxiliar_teste(MODELO)
        self.arquivo = copia.__enter__()
        self.addCleanup(copia.__exit__, None, None, None)
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute('SELECT COUNT(*) FROM EST007').fetchone(), (0,))
            cur.execute("INSERT INTO ZCONFIG008 (EMPRESA, CONFIGCONTA, VALOR) VALUES (1, 10011, '3')")
            for codigo in ('000987', '000988', '000989'):
                cur.execute('INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO) VALUES (1, ?, ?)',
                            (codigo, f'PRODUTO TESTE {codigo}'))
            cur.execute("""INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, TIPONOTA, TIPONF, CLASSIFICACAO,
                NUMDOC, BAIXAESTOQUE, CANCELADO, DTCOMPRA) VALUES (1, 1, 'RV', 'EN', '1', 'TESTE-ENTRADA', 'S', 'N', ?)""",
                        (datetime(2026, 11, 30, 8),))
            for seq, codigo, qtde in ((1, '000987', Decimal('10')), (2, '000989', Decimal('3'))):
                cur.execute("""INSERT INTO EST006 (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA, PRODUTO,
                    QTDE, MOVESTOQUE, CANCELADO) VALUES (1, 1, ?, ?, ?, 'S', 'N')""", (seq, codigo, qtde))
            # A native sale may already use the same numeric counter as the source.
            cur.execute("INSERT INTO EST007 (EMPRESA, VENDACONTADOR, NUMDOC, TIPOVENDA) VALUES (1, 123, 'DIRETA', 'VE')")
            con.commit()

    def conectar(self):
        return self.fdb.connect(dsn=str(self.arquivo), user='SYSDBA', charset='UTF8', no_db_triggers=True)

    def venda(self, origem, itens, substituicoes=None):
        data = datetime(2026, 11, 30, 12)
        return {'venda': linha(self.mapa['cabecalho'], EMPRESA=1, VENDACONTADOR=origem, REGIMPORT='N',
                              FINANCGERADO='S', TIPOVENDA='VE', CMCONTADOR=2, CANCELADO='N', DTVENDA=data,
                              MOVIMENTAESTOQUE='S'),
                'itens': [linha(self.mapa['itens'], EMPRESA=1, ITEMVENDACONTADOR=origem, VENDACONTA=seq,
                                PRODUTO=codigo, QTDE=Decimal(qtde), CANCELADO=cancelado, MOVESTOQUE='S',
                                CFOPVENDA='5102', CSTITEM='000', TRIBUTACAO=2, TIPOVENDA='V')
                          for seq, (codigo, qtde, cancelado) in enumerate(itens, 1)],
                'substituicoes': substituicoes or {}}

    def estado(self):
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            con.begin(tpb=self.fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            return {
                'estoques': tuple(estoque(cur, codigo) for codigo in ('000987', '000988', '000989')),
                'vendas': cur.execute("SELECT COUNT(*) FROM EST007 WHERE EMPRESA = 1 AND TIPOGERADO = 'IMP'").fetchone()[0],
                'itens': cur.execute('SELECT COUNT(*) FROM EST008').fetchone()[0],
                'financeiro': tuple(cur.execute(f'SELECT COUNT(*) FROM {t}').fetchone()[0] for t in ('CR001', 'BNC001')),
            }

    def executar(self, lote):
        return executar_lote_teste(self.fdb, self.arquivo, self.mapa, lote)

    def test_baixa_fracionados_substitui_e_nao_duplica_lote(self):
        lote = [self.venda(123, [('000987', '1.25', 'N'), ('000987', '4', 'S')]),
                self.venda(124, [('000988', '0.75', 'N')], {
                    '000988': {'codigo': '000989', 'descricao_original_auxiliar': 'PRODUTO TESTE 000988'}})]
        self.assertEqual(self.estado(), {'estoques': (Decimal('10'), Decimal('0'), Decimal('3')),
                                        'vendas': 0, 'itens': 0, 'financeiro': (0, 0)})
        self.assertEqual(self.executar(lote), [('integrada', 124), ('integrada', 125)])
        depois = self.estado()
        self.assertEqual(depois, {'estoques': (Decimal('8.75'), Decimal('0'), Decimal('2.25')),
                                  'vendas': 2, 'itens': 3, 'financeiro': (0, 0)})
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            con.begin(tpb=self.fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            self.assertEqual(cur.execute('SELECT TRIM(NUMDOC) FROM EST007 WHERE VENDACONTADOR = 123').fetchone(), ('DIRETA',))
            self.assertEqual(cur.execute("""SELECT TRIM(NUMDOC), DOCORIGEMGERADO, TRIM(FINANCGERADO) FROM EST007
                WHERE EMPRESA = 1 AND TIPOGERADO = 'IMP' ORDER BY VENDACONTADOR""").fetchall(),
                [('I123', 123, 'N'), ('I124', 124, 'N')])
            self.assertEqual(cur.execute("""SELECT TRIM(PRODUTO), TRIM(NOME_OBSPROD), TRIM(CFOPVENDA), TRIM(CSTITEM)
                FROM EST008 WHERE ITEMVENDACONTADOR = 125""").fetchone(), ('000989', 'PRODUTO TESTE 000988', '5102', '000'))
        self.assertEqual(self.executar(lote), [('ja_integrada', 124), ('ja_integrada', 125)])
        self.assertEqual(self.estado(), depois)

    def test_nfce_le_cliente_na_origem_sem_reusar_dados_da_venda_anterior(self):
        for numero in (250, 251, 252):
            self.semear_principal(numero, '1')
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            cur.execute("""INSERT INTO CR002 (EMPRESA, CLICONTADOR, NOME, TIPOCLIENTE, CPF)
                            VALUES (1, 7, 'PESSOA FICTICIA', 'F', '00000000001')""")
            cur.execute("""INSERT INTO CR002 (EMPRESA, CLICONTADOR, NOME, TIPOCLIENTE, CGC)
                            VALUES (1, 8, 'EMPRESA FICTICIA', 'J', '00000000000001')""")
            cur.executemany('UPDATE EST007 SET CLIENTE = ? WHERE EMPRESA = 1 AND VENDACONTADOR = ?',
                            [(7, 250), (8, 251), (9, 252)])
            con.commit()
        selecao = [{'venda_origem': i} for i in (250, 251, 252)]
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao)
        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'])
        self.assertEqual(relatorio['totais']['integradas'], 3)
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute("""SELECT CLIENTE, TRIM(NOMENFCE), TRIM(DOCNFCE)
                FROM EST007 WHERE EMPRESA = 1 AND TIPOGERADO = 'IMP' ORDER BY DOCORIGEMGERADO""").fetchall(),
                [(7, 'PESSOA FICTICIA', '00000000001'), (8, 'EMPRESA FICTICIA', '00000000000001'), (9, None, None)])

    def test_nfce_e_nome_original_podem_ficar_desligados_no_lote(self):
        self.semear_principal(253, '1', produto='000988')
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            cur.execute("""INSERT INTO CR002 (EMPRESA, CLICONTADOR, NOME, TIPOCLIENTE, CPF)
                            VALUES (1, 7, 'PESSOA FICTICIA', 'F', '00000000001')""")
            cur.execute('UPDATE EST007 SET CLIENTE = 7 WHERE EMPRESA = 1 AND VENDACONTADOR = 253')
            con.commit()
        selecao = [{'venda_origem': 253, 'substituicao_aprovada': True,
                    'substituicoes': {'000988': {'codigo': '000989', 'descricao_original_auxiliar': 'IGNORADA'}}}]
        config = {'DadosClienteNFCE': 'N', 'ManterNome': 'N'}
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao, parametros=config)
        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'], parametros=config)
        self.assertEqual(relatorio['totais']['integradas'], 1)
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute("""SELECT V.CLIENTE, V.NOMENFCE, V.DOCNFCE, TRIM(I.PRODUTO),
                       TRIM(I.USAR_OBSPROD), TRIM(COALESCE(I.NOME_OBSPROD, ''))
                FROM EST007 V JOIN EST008 I ON I.EMPRESA = V.EMPRESA AND I.ITEMVENDACONTADOR = V.VENDACONTADOR
                WHERE V.EMPRESA = 1 AND V.DOCORIGEMGERADO = 253""").fetchone(), (7, None, None, '000989', 'N', ''))

    def test_estoque_desligado_preserva_produto_mesmo_sem_saldo(self):
        self.semear_principal(254, '1.25', produto='000988')
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            cur.execute('UPDATE EST008 SET TRIBUTACAO = 2 WHERE EMPRESA = 1 AND ITEMVENDACONTADOR = 254')
            con.commit()
        selecao = [{'venda_origem': 254}]
        previa_com_estoque = prever_aptas_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual(previa_com_estoque[0]['motivo'], 'saldo_insuficiente')
        config = {'VerificarEstoque': 'N', 'SimplesNacional': 'S'}
        troca = [{'venda_origem': 254, 'substituicao_aprovada': True,
                  'substituicoes': {'000988': {'codigo': '000989'}}}]
        self.assertEqual(prever_aptas_teste(self.fdb, self.arquivo, self.mapa, troca,
                                          parametros=config)[0]['motivo'], 'substituicao_desativada')
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao, parametros=config)
        self.assertEqual(previa['vendas'][0]['estoque_previsto'], [])
        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'], parametros=config)
        self.assertEqual(relatorio['totais']['integradas'], 1)
        self.assertEqual(self.estado()['estoques'][1], Decimal('-1.25'))
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute('SELECT TRIM(PRODUTO), TRIM(CFOPVENDA), TRIM(CSTITEM) FROM EST008').fetchone(),
                             ('000988', '5102', '000'))

    def test_simples_nacional_rele_tributacao_do_substituto_na_confirmacao(self):
        self.semear_principal(255, '1', produto='000988')
        self.semear_principal(256, '1')
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            cur.execute('UPDATE EST008 SET TRIBUTACAO = 2 WHERE EMPRESA = 1 AND ITEMVENDACONTADOR = 256')
            con.commit()

        def definir_fiscal(cfop):
            with closing(self.conectar()) as con, closing(con.cursor()) as cur:
                cur.execute("""UPDATE EST004 SET CFOPDENTRO = ?, CSOSNCF = '102', TRIBUTACAO = 7
                               WHERE EMPRESA = 1 AND CODPRODUTO = '000989'""", (cfop,))
                con.commit()

        definir_fiscal('5405')
        config = {'SimplesNacional': 'S'}
        selecao = [{'venda_origem': 255, 'substituicao_aprovada': True,
                    'substituicoes': {'000988': {'codigo': '000989'}}}, {'venda_origem': 256}]
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao, parametros=config)
        definir_fiscal('5101')
        rel = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'], parametros=config)
        self.assertEqual(rel['vendas'][0]['motivo'], 'venda_alterada_apos_previa')
        self.assertEqual(rel['vendas'][1]['situacao'], 'integrada')
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao[:1], parametros=config)
        rel = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'], parametros=config)
        self.assertEqual(rel['totais']['integradas'], 1)
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute("""SELECT V.DOCORIGEMGERADO, TRIM(I.PRODUTO), TRIM(I.CFOPVENDA),
                       TRIM(I.CSTITEM), I.TRIBUTACAO
                FROM EST007 V JOIN EST008 I ON I.EMPRESA = V.EMPRESA AND I.ITEMVENDACONTADOR = V.VENDACONTADOR
                WHERE V.EMPRESA = 1 AND V.TIPOGERADO = 'IMP' ORDER BY V.DOCORIGEMGERADO""").fetchall(),
                             [(255, '000989', '5101', '102', 7), (256, '000987', '5102', '000', 2)])

    def test_rejeita_divergencia_no_reenvio_e_reverte_lote_sem_estoque(self):
        antes = self.estado()
        lote = [self.venda(233, [('000987', '2', 'N')]), self.venda(234, [('000987', '9', 'N')])]
        with self.assertRaisesRegex(ValueError, 'Estoque insuficiente'):
            self.executar(lote)
        self.assertEqual(self.estado(), antes)
        self.executar(lote[:1])
        depois = self.estado()
        with self.assertRaisesRegex(ValueError, 'itens diferentes'):
            self.executar([self.venda(233, [('000987', '3', 'N')])])
        self.assertEqual(self.estado(), depois)

    def test_bloqueia_referencia_inconsistente_de_venda_marcada_como_importada(self):
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            cur.execute("""UPDATE EST007 SET NUMDOC = 'I123', TIPOGERADO = 'IMP', CLASSIFICACAO = 'I', DOCORIGEMGERADO = 567
                WHERE EMPRESA = 1 AND VENDACONTADOR = 123""")
            con.commit()
        antes = self.estado()
        with self.assertRaisesRegex(ValueError, 'ambigua'):
            self.executar([self.venda(123, [('000987', '1', 'N')])])
        self.assertEqual(self.estado(), antes)

    def test_recusa_gravacao_direta_no_modelo(self):
        with self.assertRaisesRegex(ValueError, 'copia temporaria'):
            executar_lote_teste(self.fdb, MODELO, self.mapa, [])

    def conectar_principal(self):
        return self.fdb.connect(dsn=str(self.arquivo.with_name('principal_teste.fdb')),
                                user='SYSDBA', charset='UTF8', no_db_triggers=True)

    def semear_principal(self, numero, quantidade, flag='N', produto='000987', total=None, chave=None):
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            cur.execute("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, DTVENDA, TIPOVENDA, CMCONTADOR,
                FINANCGERADO, REGIMPORT, REGDISAB, CANCELADO, MOVIMENTAESTOQUE, TOTGERAL, CHAVENFCE)
                VALUES (1, ?, ?, 'VE', 2, 'S', ?, ?, 'N', 'S', ?, ?)""",
                        (numero, datetime(2026, 11, 30, 12), flag, flag, total, chave))
            cur.execute("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, PRODUTO, QTDE,
                TIPOVENDA, CANCELADO, MOVESTOQUE, CFOPVENDA, CSTITEM)
                VALUES (1, ?, 1, ?, ?, 'V', 'N', 'S', '5102', '000')""", (numero, produto, Decimal(quantidade)))
            con.commit()

    def flags_origem(self):
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            con.begin(tpb=self.fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
            return cur.execute('SELECT VENDACONTADOR, TRIM(REGIMPORT), TRIM(REGDISAB) FROM EST007 ORDER BY VENDACONTADOR').fetchall()

    def duas_copias(self, *numeros):
        return executar_e_marcar_teste(self.fdb, self.arquivo, self.mapa,
                                      [{'venda_origem': numero} for numero in numeros])

    def test_recupera_falha_na_marcacao_sem_repetir_a_baixa(self):
        self.semear_principal(233, '1.25')
        self.semear_principal(234, '2')
        with closing(self.conectar_principal()) as con:
            con.execute_immediate("CREATE EXCEPTION IVB_TESTE_VENDA 'Falha ficticia na marcacao'")
            con.commit()
            con.execute_immediate("""CREATE TRIGGER IVB_FALHA_VENDA FOR EST007 ACTIVE BEFORE UPDATE AS
                BEGIN IF (NEW.VENDACONTADOR = 234 AND NEW.REGIMPORT = 'S') THEN EXCEPTION IVB_TESTE_VENDA; END""")
            con.commit()

        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, [{'venda_origem': n} for n in (233, 234)])
        lote_id = previa['lote_id']
        with self.assertRaisesRegex(MarcacaoVendaPendente, 'Auxiliar confirmado'):
            confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, lote_id)
        self.assertEqual(consultar_lote_teste(self.arquivo, lote_id)['situacao'], 'marcacao_origem_pendente')
        self.assertEqual(self.flags_origem(), [(233, 'N', 'N'), (234, 'N', 'N')])
        depois = self.estado()
        self.assertEqual((depois['vendas'], depois['itens'], depois['estoques'][0]), (2, 2, Decimal('6.75')))

        with closing(self.conectar_principal()) as con:
            con.execute_immediate('DROP TRIGGER IVB_FALHA_VENDA')
            con.commit()
        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, lote_id)
        self.assertEqual([(r['situacao'], r['marcada_agora']) for r in relatorio['vendas']], [('ja_integrada', True)] * 2)
        self.assertEqual(relatorio['totais'], {'integradas': 0, 'ja_integradas': 2, 'pendentes': 0, 'marcadas_na_origem': 2})
        self.assertEqual(consultar_lote_teste(self.arquivo, lote_id), relatorio)
        self.assertEqual(self.flags_origem(), [(233, 'S', 'N'), (234, 'S', 'N')])
        self.assertEqual(self.estado(), depois)
        completas = self.duas_copias(233, 234)
        self.assertEqual([(r['situacao'], r['marcada_agora']) for r in completas], [('ja_integrada', False)] * 2)
        self.assertEqual(self.estado(), depois)

    def test_falha_antes_de_confirmar_auxiliar_nao_marca_origem(self):
        self.semear_principal(233, '2')
        self.semear_principal(234, '9')
        antes = self.estado()
        with self.assertRaisesRegex(ValueError, 'Estoque insuficiente'):
            self.duas_copias(233, 234)
        self.assertEqual(self.flags_origem(), [(233, 'N', 'N'), (234, 'N', 'N')])
        self.assertEqual(self.estado(), antes)

    def test_venda_marcada_sem_correspondencia_nao_e_criada(self):
        self.semear_principal(233, '1', flag='S')
        antes = self.estado()
        with self.assertRaisesRegex(ValueError, 'ausente no auxiliar'):
            self.duas_copias(233)
        self.assertEqual(self.estado(), antes)

    def test_lote_misto_integra_aptas_e_nao_reserva_saldo_para_pendentes(self):
        for numero, quantidade, produto in (
            (233, '6', '000987'), (234, '5', '000987'), (235, '1', '000999'),
            (236, '1', '000988'), (237, '0.75', '000988'), (238, '2', '000987'),
        ):
            self.semear_principal(numero, quantidade, produto=produto)
        troca = {'000988': {'codigo': '000989', 'descricao_original_auxiliar': 'PRODUTO TESTE 000988'}}
        selecao = [{'venda_origem': numero} for numero in range(233, 239)]
        selecao[3]['substituicoes'] = troca
        selecao[4].update(substituicoes=troca, substituicao_aprovada=True)

        resultado = executar_aptas_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual([r['situacao'] for r in resultado], [
            'integrada', 'pendente_revisao', 'pendente_revisao', 'pendente_revisao', 'integrada', 'integrada',
        ])
        self.assertEqual([r['motivo'] for r in resultado if r['situacao'] == 'pendente_revisao'],
                         ['saldo_insuficiente', 'produto_ausente', 'substituicao_nao_aprovada'])
        self.assertEqual((Decimal(resultado[1]['saldo']), Decimal(resultado[1]['quantidade'])),
                         (Decimal('4'), Decimal('5')))
        flags = [(233, 'S', 'N'), (234, 'N', 'N'), (235, 'N', 'N'), (236, 'N', 'N'), (237, 'S', 'N'), (238, 'S', 'N')]
        self.assertEqual(self.flags_origem(), flags)
        depois = self.estado()
        self.assertEqual(depois, {'estoques': (Decimal('2'), Decimal('0'), Decimal('2.25')),
                                  'vendas': 3, 'itens': 3, 'financeiro': (0, 0)})
        repetido = executar_aptas_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual([r['situacao'] for r in repetido], [
            'ja_integrada', 'pendente_revisao', 'pendente_revisao', 'pendente_revisao', 'ja_integrada', 'ja_integrada',
        ])
        self.assertFalse(any(r['marcada_agora'] for r in repetido))
        self.assertEqual(self.flags_origem(), flags)
        self.assertEqual(self.estado(), depois)

    def test_falha_tecnica_no_lote_misto_reverte_ate_as_aptas(self):
        self.semear_principal(233, '2')
        self.semear_principal(234, '1')
        with closing(self.conectar()) as con:
            con.execute_immediate("CREATE EXCEPTION IVB_TESTE_FALHA_SQL 'Falha ficticia no auxiliar'")
            con.commit()
            con.execute_immediate("""CREATE TRIGGER IVB_FALHA_LOTE FOR EST007 ACTIVE BEFORE INSERT AS
                BEGIN IF (NEW.DOCORIGEMGERADO = 234) THEN EXCEPTION IVB_TESTE_FALHA_SQL; END""")
            con.commit()
        antes = self.estado()
        with self.assertRaisesRegex(self.fdb.DatabaseError, 'Falha ficticia no auxiliar'):
            executar_aptas_teste(self.fdb, self.arquivo, self.mapa, [{'venda_origem': n} for n in (233, 234)])
        self.assertEqual(self.estado(), antes)
        self.assertEqual(self.flags_origem(), [(233, 'N', 'N'), (234, 'N', 'N')])

    def cenario_substituto_saldo_compartilhado(self, baixar_apos_previa=False):
        for numero in (233, 234):
            self.semear_principal(numero, '2', produto='000988')
        troca = {'000988': {'codigo': '000989'}}
        selecao = [{'venda_origem': n, 'substituicoes': troca, 'substituicao_aprovada': True}
                   for n in (233, 234)]
        antes = self.estado()
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual([v['situacao'] for v in previa['vendas']], ['apta', 'pendente_revisao'])
        self.assertEqual((previa['vendas'][1]['motivo'], Decimal(previa['vendas'][1]['saldo'])),
                         ('saldo_insuficiente', Decimal('1')))
        self.assertEqual(self.estado(), antes)
        if baixar_apos_previa:
            self.executar([self.venda(900, [('000989', '2', 'N')])])
        estado_antes_confirmar = self.estado()
        resultado = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'])
        depois = self.estado()
        self.assertEqual(depois['estoques'][1:], (Decimal('0'), Decimal('1')))
        self.assertEqual(confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id']), resultado)
        self.assertEqual(self.estado(), depois)
        return resultado, estado_antes_confirmar, depois

    def test_duas_vendas_disputam_saldo_do_mesmo_substituto(self):
        resultado, antes, depois = self.cenario_substituto_saldo_compartilhado()
        self.assertEqual(resultado['totais'], {'integradas': 1, 'ja_integradas': 0,
                                               'pendentes': 1, 'marcadas_na_origem': 1})
        self.assertEqual([v['situacao'] for v in resultado['vendas']], ['integrada', 'pendente_revisao'])
        self.assertEqual(resultado['vendas'][1]['motivo'], 'saldo_insuficiente')
        self.assertEqual(self.flags_origem(), [(233, 'S', 'N'), (234, 'N', 'N')])
        self.assertEqual(depois['vendas'] - antes['vendas'], 1)

    def test_saldo_do_substituto_baixa_entre_previa_e_confirmacao(self):
        resultado, antes, depois = self.cenario_substituto_saldo_compartilhado(baixar_apos_previa=True)
        self.assertEqual(resultado['totais'], {'integradas': 0, 'ja_integradas': 0,
                                               'pendentes': 2, 'marcadas_na_origem': 0})
        primeira = resultado['vendas'][0]
        self.assertEqual((primeira['situacao_na_previa'], primeira['situacao'], primeira['motivo'],
                          primeira['produto'], Decimal(primeira['saldo']), Decimal(primeira['quantidade'])),
                         ('apta', 'pendente_revisao', 'saldo_insuficiente', '000989', Decimal('1'), Decimal('2')))
        self.assertEqual(self.flags_origem(), [(233, 'N', 'N'), (234, 'N', 'N')])
        self.assertEqual(depois, antes)

    def test_previa_nao_grava_e_execucao_revalida_mudanca_no_estoque(self):
        self.semear_principal(233, '6')
        self.semear_principal(234, '5')
        self.semear_principal(235, '0.75', produto='000988')
        troca = {'000988': {'codigo': '000989', 'descricao_original_auxiliar': 'PRODUTO TESTE 000988'}}
        selecao = [{'venda_origem': n} for n in (233, 234)] + [
            {'venda_origem': 235, 'substituicoes': troca, 'substituicao_aprovada': True},
        ]
        antes = self.estado()
        previa = prever_aptas_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual([r['situacao'] for r in previa], ['apta', 'pendente_revisao', 'apta'])
        self.assertEqual(Decimal(previa[1]['saldo']), Decimal('4'))
        self.assertEqual(previa[2]['estoque_previsto'][0]['produto'], '000989')
        self.assertEqual(Decimal(previa[2]['estoque_previsto'][0]['depois']), Decimal('2.25'))
        self.assertEqual(self.estado(), antes)
        self.assertEqual(self.flags_origem(), [(n, 'N', 'N') for n in (233, 234, 235)])

        # Simulate an independent stock movement after the preview and before confirmation.
        self.executar([self.venda(900, [('000987', '5', 'N')])])
        novo = confirmar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao, previa)
        self.assertEqual([(r['venda_origem'], r['situacao']) for r in novo],
                         [(233, 'pendente_revisao'), (235, 'integrada')])
        self.assertEqual((novo[0]['motivo'], Decimal(novo[0]['saldo'])), ('saldo_insuficiente', Decimal('5')))
        self.assertEqual(self.estado()['estoques'], (Decimal('5'), Decimal('0'), Decimal('2.25')))
        self.assertEqual(self.flags_origem(), [(233, 'N', 'N'), (234, 'N', 'N'), (235, 'S', 'N')])

    def test_confirmacao_ignora_pendente_e_exige_nova_previa_para_venda_ou_troca_alterada(self):
        self.semear_principal(233, '6')
        self.semear_principal(234, '5')
        self.semear_principal(235, '0.75', produto='000988')
        self.semear_principal(236, '2')
        troca = {'000988': {'codigo': '000989', 'descricao_original_auxiliar': 'PRODUTO TESTE 000988'}}
        selecao = [{'venda_origem': 233}, {'venda_origem': 234},
                   {'venda_origem': 235, 'substituicoes': troca, 'substituicao_aprovada': True},
                   {'venda_origem': 236}]
        previa = prever_aptas_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual([r['situacao'] for r in previa], ['apta', 'pendente_revisao', 'apta', 'apta'])
        with closing(self.conectar_principal()) as con, closing(con.cursor()) as cur:
            cur.execute('UPDATE EST008 SET QTDE = 3 WHERE EMPRESA = 1 AND ITEMVENDACONTADOR = 233')
            con.commit()
        selecao[2]['substituicoes'] = {
            '000988': {'codigo': '000987', 'descricao_original_auxiliar': 'PRODUTO TESTE 000988'}}
        resultado = confirmar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao[::-1], previa)
        self.assertEqual([(r['venda_origem'], r['situacao'], r.get('motivo')) for r in resultado], [
            (233, 'pendente_revisao', 'venda_alterada_apos_previa'),
            (235, 'pendente_revisao', 'venda_alterada_apos_previa'),
            (236, 'integrada', None),
        ])
        self.assertEqual(self.flags_origem(), [(233, 'N', 'N'), (234, 'N', 'N'), (235, 'N', 'N'), (236, 'S', 'N')])
        depois = self.estado()
        self.assertEqual((depois['vendas'], depois['estoques'][0]), (1, Decimal('8')))
        repetido = confirmar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao, previa)
        self.assertEqual(repetido[-1]['situacao'], 'ja_integrada')
        self.assertFalse(repetido[-1]['marcada_agora'])
        self.assertEqual(self.estado(), depois)

    def test_previa_de_venda_ja_integrada_nao_preve_segunda_baixa(self):
        self.semear_principal(233, '7')
        self.semear_principal(234, '2')
        self.duas_copias(233)
        antes = self.estado()
        previa = prever_aptas_teste(self.fdb, self.arquivo, self.mapa, [{'venda_origem': n} for n in (233, 234)])
        self.assertEqual([r['situacao'] for r in previa], ['ja_integrada', 'apta'])
        self.assertNotIn('estoque_previsto', previa[0])
        self.assertEqual(Decimal(previa[1]['estoque_previsto'][0]['antes']), Decimal('3'))
        self.assertEqual(self.estado(), antes)

    def test_lote_registra_as_escolhas_e_reapresenta_o_mesmo_relatorio(self):
        self.semear_principal(235, '0.75', produto='000988')
        self.semear_principal(236, '1', produto='000999')
        selecao = [
            {'venda_origem': 235, 'substituicao_aprovada': True,
             'substituicoes': {'000988': {'codigo': '000989', 'descricao_original_auxiliar': 'PRODUTO TESTE 000988'}}},
            {'venda_origem': 236},
        ]
        antes = self.estado()
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao)
        lote_id = previa['lote_id']
        self.assertEqual(consultar_lote_teste(self.arquivo, lote_id)['situacao'], 'aguardando_confirmacao')
        self.assertEqual(self.estado(), antes)
        selecao[0]['substituicoes']['000988']['codigo'] = '000987'
        previa['vendas'][0]['situacao'] = 'pendente_revisao'
        trava = self.arquivo.parent / f'lote-{lote_id}' / 'confirmando.lock'
        with trava.open('x'):
            pass
        try:
            with self.assertRaisesRegex(RuntimeError, 'em andamento'):
                confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, lote_id)
            self.assertEqual(self.estado(), antes)
        finally:
            trava.unlink()

        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, lote_id)
        self.assertEqual(relatorio['totais'], {'integradas': 1, 'ja_integradas': 0, 'pendentes': 1, 'marcadas_na_origem': 1})
        self.assertEqual(relatorio['vendas'][1]['motivo'], 'produto_ausente')
        self.assertEqual(self.flags_origem(), [(235, 'S', 'N'), (236, 'N', 'N')])
        depois = self.estado()
        self.assertEqual(depois['estoques'], (Decimal('10'), Decimal('0'), Decimal('2.25')))
        self.assertEqual(consultar_lote_teste(self.arquivo, lote_id), relatorio)
        self.assertEqual(confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, lote_id), relatorio)
        self.assertEqual(self.estado(), depois)

    def semear_direta(self, codigo, data, total, quantidades=(), chave=None):
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            cur.execute("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, NUMDOC, TIPOVENDA, DTVENDA, TOTGERAL,
                CHAVENFCE, CANCELADO, MOVIMENTAESTOQUE) VALUES (1, ?, ?, 'VE', ?, ?, ?, 'N', 'S')""",
                        (codigo, f'DIRETA{codigo}', data, total, chave))
            for seq, quantidade in enumerate(quantidades, 1):
                cur.execute("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, PRODUTO, QTDE,
                    TIPOVENDA, CANCELADO, MOVESTOQUE) VALUES (1, ?, ?, '000987', ?, 'V', 'N', 'S')""",
                            (codigo, seq, Decimal(quantidade)))
            con.commit()

    def test_venda_direta_com_mesmo_numdoc_e_chave_nao_bloqueia_nem_e_alterada(self):
        chave = '1' * 44
        self.semear_principal(233, '1', total=Decimal('8.40'), chave=chave)
        self.semear_direta(300, datetime(2026, 11, 29, 12), Decimal('3'), chave=chave)
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            cur.execute("UPDATE EST007 SET NUMDOC = 'I233' WHERE EMPRESA = 1 AND VENDACONTADOR = 300")
            con.commit()
        selecao = [{'venda_origem': 233}]
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual(previa['vendas'][0]['situacao'], 'apta')
        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'])
        self.assertEqual((relatorio['vendas'][0]['situacao'], relatorio['vendas'][0]['venda_auxiliar']), ('integrada', 301))
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute("""SELECT VENDACONTADOR, TRIM(CHAVENFCE), TRIM(TIPOGERADO), DOCORIGEMGERADO
                FROM EST007 WHERE EMPRESA = 1 AND NUMDOC = 'I233' ORDER BY VENDACONTADOR""").fetchall(),
                [(300, chave, None, None), (301, None, 'IMP', 233)])
        self.assertEqual(self.flags_origem(), [(233, 'S', 'N')])
        depois = self.estado()
        self.assertEqual(self.duas_copias(233)[0]['situacao'], 'ja_integrada')
        self.assertEqual(self.estado(), depois)

    def test_confirmacao_nao_bloqueia_semelhanca_com_venda_direta_posterior(self):
        total = Decimal('8.40')
        self.semear_principal(233, '1', total=total)
        self.semear_principal(234, '2', total=total)
        selecao = [{'venda_origem': n} for n in (233, 234)]
        previa = registrar_previa_teste(self.fdb, self.arquivo, self.mapa, selecao)
        self.assertEqual([v['situacao'] for v in previa['vendas']], ['apta', 'apta'])
        self.semear_direta(300, datetime(2026, 11, 30, 16), total, ('0.50', '0.50'))
        relatorio = confirmar_lote_teste(self.fdb, self.arquivo, self.mapa, previa['lote_id'])
        self.assertEqual([v['situacao'] for v in relatorio['vendas']], ['integrada', 'integrada'])
        self.assertEqual(self.flags_origem(), [(233, 'S', 'N'), (234, 'S', 'N')])
        with closing(self.conectar()) as con, closing(con.cursor()) as cur:
            self.assertEqual(cur.execute("""SELECT COUNT(*) FROM EST008 WHERE EMPRESA = 1
                AND ITEMVENDACONTADOR = 300 AND QTDE = 0.50""").fetchone(), (2,))
        self.assertEqual(self.estado()['estoques'][0], Decimal('6'))


if __name__ == '__main__':
    unittest.main()
