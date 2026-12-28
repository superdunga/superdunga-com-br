from contextlib import closing
import hashlib
import unittest
from unittest.mock import MagicMock, patch

from controle_producao_ivb import serializar
from gravar_cadastros_producao_ivb import contratos, contratos_config, executor_cadastros, identidade, permissoes, role_cadastro, view
from homologar_cadastros_ivb import criar_copias
from plano_cadastros_manual_ivb import dados_para_agente, preparar
import test_carga_ivb_esquema_armazem as fixture


class GravacaoRestritaTest(unittest.TestCase):
    def test_ncm_exige_valor_na_view_antes_e_depois_do_commit(self):
        chaves = ('EMPRESA', 'CODPRODUTO')
        contrato = {'EST004': (chaves, (*chaves, 'REGSTAMP','NCM','REGDISAB','REGIMPORT'))}
        plano = [dict(tabela='EST004', chave=dict(EMPRESA=1, CODPRODUTO='004434'),
                      campos={'NCM': '02071423', 'REGSTAMP':{'datetime':'2026-12-28 14:00:00'},
                              'REGDISAB':'S','REGIMPORT':'N'}, acao='upsert', regstamp_origem='2026-12-28 14:00:00')]
        ok, antigo = [(1,'004434','02071423 ')], [(1,'004434','02071400')]
        for antes, depois, erro in [(antigo, ok, 'antes'), (ok, antigo, 'apos'), (ok, ok, None)]:
            con = MagicMock()
            cur = con.cursor.return_value
            cur.execute.return_value.fetchone.return_value = ('SD_TESTE', role_cadastro('auxiliar', 1))
            cur.fetchall.side_effect = [[(1,'02071400',1)], [(1,)], antes, depois, [('02071423',2)]]
            agente = executor_cadastros(lambda: con, 'auxiliar', usuario='SD_TESTE', caminho='copia',
                                        identidade_esperada='id', contrato=contrato)
            with patch('gravar_cadastros_producao_ivb.identidade', return_value='id'):
                pedido = dict(empresa=1, lado='auxiliar', fase='cadastros', conferencia={})
                if erro:
                    with self.assertRaisesRegex(RuntimeError, 'NCM divergente ' + erro):
                        agente(pedido, serializar(plano))
                    self.assertEqual(pedido['conferencia'], {})
                else:
                    self.assertEqual(agente(pedido, serializar(plano)), hashlib.sha256(serializar(plano).encode()).hexdigest())
                    self.assertEqual(pedido['conferencia'], dict(registros=1, campos=3, controles=3))
                    for chamada in cur.execute.call_args_list[-3:-1]:
                        self.assertIn('SELECT EMPRESA, CODPRODUTO, NCM FROM', chamada.args[0])
                    self.assertIn('SELECT NCM, REGSTAMP',cur.execute.call_args_list[-1].args[0])
            self.assertEqual(con.commit.call_count, int(erro != 'antes'))

    def test_releitura_ncm_multiempresa(self):
        chaves = ('EMPRESA', 'CODPRODUTO')
        contrato = {'EST004': (chaves, (*chaves, 'REGSTAMP', 'NCM'))}
        plano = [dict(tabela='EST004', chave=dict(EMPRESA=7, CODPRODUTO='004434'),
                      campos={'NCM':'02071423', 'REGSTAMP':{'datetime':'2026-12-28 14:00:00'}},
                      acao='upsert', regstamp_origem='2026-12-28 14:00:00')]
        con = MagicMock()
        cur = con.cursor.return_value
        cur.execute.return_value.fetchone.return_value = ('SD_TESTE', role_cadastro('auxiliar', 5))
        ok = [(7, '004434', '02071423')]
        cur.fetchall.side_effect = [[(7,'02071400',1)], [(7,)], ok, ok, [('02071423',2)]]
        agente = executor_cadastros(lambda: con, 'auxiliar', usuario='SD_TESTE', caminho='copia',
                                    identidade_esperada='id', contrato=contrato, empresa=5, origem=6, destino=7)
        with patch('gravar_cadastros_producao_ivb.identidade', return_value='id'):
            agente(dict(empresa=5, lado='auxiliar', fase='cadastros'), serializar(plano))
        sql, params = cur.execute.call_args.args
        self.assertIn('SELECT NCM, REGSTAMP FROM SD_IVB_G_E5_EST004', sql)
        self.assertEqual(params, (7, '004434'))

    def test_versao_auxiliar_ncm(self):
        from gravar_cadastros_producao_ivb import _verificar_ncm, DivergenciaCadastro
        cur = MagicMock()
        mudancas = [(dict(EMPRESA=1,CODPRODUTO='004434'),'02071400',1,'02071423')]
        for rows, campo in [([], 'NCM'), ([('02071400',2)], 'NCM'), ([('02071423',1)], 'REGSTAMP')]:
            cur.fetchall.return_value = rows
            with self.assertRaisesRegex(DivergenciaCadastro, campo):
                _verificar_ncm(cur, mudancas, None)

    def test_campos_de_outros_cadastros(self):
        from gravar_cadastros_producao_ivb import _conferir, DivergenciaCadastro
        from agente_cadastros_periodico import diagnostico_cadastro
        op = dict(tabela='CR002', chave={'EMPRESA':1,'CLCONTADOR':42},
                  campos={'OBS':{'base64':'YWJj'},'VALOR':{'decimal':'1.20'},'NOME':None})
        cur = MagicMock()
        def conferir():
            _conferir(cur,'V','EMPRESA=? AND CLCONTADOR=?',(1,42),
                      (*op['chave'],*op['campos']),op,'apos commit')
        cur.fetchall.return_value = [(1,42,b'abc',1.2,None)]
        conferir()
        for i,valor in enumerate([2,43,b'xyz',1.21,'']):
            row = [1,42,b'abc',1.2,None]
            row[i] = valor
            cur.fetchall.return_value = [row]
            try:
                conferir()
            except DivergenciaCadastro as exc:
                msg = diagnostico_cadastro('aplicar',exc)
                self.assertIn('CR002 ' + list({**op['chave'],**op['campos']})[i], msg)
                self.assertNotIn('xyz',msg)
            else:
                self.fail('Divergencia ignorada')

    def test_marcacao_preserva_versao_nova_sem_abandonar_proximo_item(self):
        from datetime import datetime
        from gravar_cadastros_producao_ivb import aplicar
        cur = MagicMock()
        chaves = ('EMPRESA', 'CODPRODUTO')
        plano = [dict(tabela='EST004', chave=dict(EMPRESA=1, CODPRODUTO=c), acao='upsert',
                      campos={}, regstamp_origem='2026-12-09 18:00:00') for c in ('000124','000287','000396')]
        prova = hashlib.sha256(serializar(plano).encode()).hexdigest()
        for estado in ([('N',datetime(2026,12,9,18,1))], [], [('N',datetime(2026,12,9,18))]):
            resumo = dict(pendentes=0, ja_marcados=0)
            cur.fetchall.side_effect = [[(None,None)], estado, [], [('S',None)], [('S','N')]]
            def rodar():
                return aplicar(cur,'principal',{'EST004':(chaves,chaves)},plano,prova_auxiliar=prova,resumo=resumo)
            if estado and estado[0][1].minute == 1:
                self.assertEqual(rodar(),prova)
                self.assertEqual(resumo,dict(pendentes=1, ja_marcados=1))
            else:
                with self.assertRaises(RuntimeError):
                    rodar()

    def test_marcacao_individual_plano_inteiro(self):
        from gravar_cadastros_producao_ivb import aplicar
        chaves = ('EMPRESA', 'CODPRODUTO')
        plano = [dict(tabela='EST004', chave=dict(EMPRESA=1, CODPRODUTO=c), acao='upsert',
                      campos={}, regstamp_origem='2026-12-09 18:00:00') for c in ('000105','005035','004434')]
        prova = hashlib.sha256(serializar(plano).encode()).hexdigest()
        cur = MagicMock()
        cur.fetchall.side_effect = [[('S','N')], [('N',)], [('S','N')]]
        resumo = dict(pendentes=0, ja_marcados=0)
        self.assertEqual(aplicar(cur,'principal',{'EST004':(chaves,chaves)},plano,
            prova_auxiliar=prova,resumo=resumo,bloqueadas={('EST004',serializar(plano[1]['chave']))}), prova)
        self.assertEqual(resumo['pendentes'], 1)
        self.assertEqual([args[1][1] for args, _ in cur.execute.call_args_list
                          if args[0].startswith('UPDATE')], ['000105','004434'])

    def test_nao_confirma_chave_ausente_apos_commit(self):
        con = MagicMock()
        cur = con.cursor.return_value
        cur.execute.return_value.fetchone.return_value = ('SD_TESTE', role_cadastro('auxiliar', 1))
        cur.fetchall.return_value = []
        agente = executor_cadastros(lambda: con, 'auxiliar', usuario='SD_TESTE', caminho='copia',
                                    identidade_esperada='id', contrato={'EST004': (('EMPRESA', 'CODPRODUTO'), ())})
        with patch('gravar_cadastros_producao_ivb.identidade', return_value='id'), \
             patch('gravar_cadastros_producao_ivb.aplicar', return_value='prova'):
            with self.assertRaisesRegex(RuntimeError, 'apos commit'):
                agente({'lado': 'auxiliar', 'fase': 'cadastros'},
                       b'[{"tabela":"EST004","chave":{"EMPRESA":1,"CODPRODUTO":"005003"}}]')
        con.commit.assert_called_once()
        self.assertEqual(cur.execute.call_args.args[1], (1, '005003'))

    @unittest.skipUnless(fixture.DLL and fixture.MODELO and fixture.JAR,
                         'Requer Firebird local e modelo temporario de homologacao.')
    def test_contas_restritas_gravam_so_empresa_1_e_principal_so_marca(self):
        self.conferir_escopo(1, 1, 1)

    @unittest.skipUnless(fixture.DLL and fixture.MODELO and fixture.JAR,
                         'Requer Firebird local e modelo temporario de homologacao.')
    def test_empresa_5_mapeia_codigos_firebird_distintos(self):
        self.conferir_escopo(5, 3, 4)

    def conferir_escopo(self, empresa, codigo_origem, codigo_destino):
        fixture.CargaIvbEsquemaArmazemTest.setUpClass()
        teste = fixture.CargaIvbEsquemaArmazemTest()
        escopo = contratos(teste.mapa, ('EST004',))
        usuarios = {'principal': 'SD_TESTE_MARCA', 'auxiliar': 'SD_TESTE_GRAVA'}
        codigos = {'principal': codigo_origem, 'auxiliar': codigo_destino}
        config = {'ImportProduto': 'S', 'EmpOrigem': codigo_origem, 'EmpDestino': codigo_destino}
        codigo = '000003'
        with criar_copias(teste.modelo) as pasta:
            def conexao(lado, restrita=False):
                return teste.fdb.connect(dsn=str(pasta / f'{lado}.fdb'), charset='UTF8',
                                         user=usuarios[lado] if restrita else 'SYSDBA',
                                         role=role_cadastro(lado, empresa) if restrita else None)

            ids = {}
            stamp = None
            for lado in usuarios:
                fb = codigos[lado]
                with closing(conexao(lado)) as con, closing(con.cursor()) as cur:
                    for id_banco, descricao in ((fb, 'PRINCIPAL' if lado == 'principal' else 'ANTIGO'), (2, 'INTOCADO')):
                        cur.execute("""INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT)
                                    VALUES (?, ?, ?, 'N')""", (id_banco, codigo, descricao))
                    cur.execute("""UPDATE EST004 SET PVENDA1=9, PVENDA3=?, PRECOCUSTO=?
                                WHERE EMPRESA=? AND CODPRODUTO=?""",
                                (8 if lado == 'principal' else 5, 4 if lado == 'principal' else 2, fb, codigo))
                    for comando in permissoes(lado, escopo, empresa=empresa, codigo_firebird=fb):
                        cur.execute(comando)
                    cur.execute(f'GRANT {role_cadastro(lado, empresa)} TO USER {usuarios[lado]}')
                    con.commit()
                    ids[lado] = identidade(cur, lado, str(pasta / f'{lado}.fdb'))
                    if lado == 'principal':
                        stamp = cur.execute('SELECT REGSTAMP FROM EST004 WHERE EMPRESA = ?', (fb,)).fetchone()[0]
                acesso = view(lado, 'EST004', empresa)
                proibidos = ['SELECT * FROM EST004', f'DELETE FROM {acesso} WHERE EMPRESA = 1',
                             f"UPDATE {acesso} SET CODPRODUTO = '000882'"]
                proibidos += ([f"UPDATE {acesso} SET EMPRESA = 2",
                               f"INSERT INTO {acesso} (EMPRESA, CODPRODUTO) VALUES (2, '000882')"]
                              if lado == 'auxiliar' else [f"UPDATE {acesso} SET DESCPRODUTO = 'PROIBIDO'",
                                                         f'INSERT INTO {acesso} (EMPRESA) VALUES (1)'])
                for sql in proibidos:
                    with closing(conexao(lado, True)) as con, closing(con.cursor()) as cur:
                        with self.assertRaises(teste.fdb.DatabaseError, msg=sql):
                            cur.execute(sql)
                        con.rollback()
                with closing(conexao(lado, True)) as con, closing(con.cursor()) as cur:
                    cur.execute(f'SELECT COUNT(*) FROM {acesso} WHERE EMPRESA = 2')
                    self.assertEqual((0,), cur.fetchone())

            def gravar(lado, plano, **pedido):
                agente = executor_cadastros(lambda: conexao(lado, True), lado, usuario=usuarios[lado],
                                            caminho=str(pasta / f'{lado}.fdb'), identidade_esperada=ids[lado],
                                            contrato=escopo, empresa=empresa, origem=codigo_origem, destino=codigo_destino)
                return agente({'lado': lado, 'fase': 'cadastros', 'empresa': empresa, **pedido}, serializar([plano]).encode())

            with closing(conexao('principal')) as con:
                pacote = preparar(con, teste.mapa, config, empresa=empresa)
                plano, = pacote['operacoes']
                self.assertEqual(serializar([plano]).encode(), dados_para_agente(pacote, empresa=empresa))
                self.assertEqual([], preparar(con, teste.mapa, {**config, 'ImportProduto': 'N'}, empresa=empresa)['operacoes'])
            self.assertEqual({}, contratos_config(teste.mapa, {'ImportProduto': 'N'}))
            self.assertIn('EST004', contratos_config(teste.mapa, {'ImportProduto': 'S'}))
            self.assertIn('PVENDA1', plano['campos'])
            self.assertEqual(stamp.isoformat(sep=' '), plano['regstamp_origem'])
            parcial = {**plano, 'campos': {'DESCPRODUTO': 'PRINCIPAL'}}
            with self.assertRaises(ValueError):
                gravar('auxiliar', parcial)
            with self.assertRaises(ValueError):
                gravar('principal', plano, prova_auxiliar='0' * 64)
            desatualizado = {**plano, 'regstamp_origem': '2000-01-01 00:00:00'}
            hash_antigo = hashlib.sha256(serializar([desatualizado]).encode()).hexdigest()
            with self.assertRaises(RuntimeError):
                gravar('principal', desatualizado, prova_auxiliar=hash_antigo)
            prova = gravar('auxiliar', plano)
            novo = {**plano, 'chave': {**plano['chave'], 'CODPRODUTO': '005003'}}
            gravar('auxiliar', novo)
            gravar('auxiliar', novo)
            self.assertEqual([1], teste.estado(pasta, 'auxiliar', [
                f"SELECT COUNT(*) FROM EST004 WHERE EMPRESA={codigo_destino} AND CODPRODUTO='005003'"]))
            self.assertEqual(prova, gravar('principal', plano, prova_auxiliar=prova))
            self.assertEqual(prova, gravar('auxiliar', plano))
            self.assertEqual(['PRINCIPAL', 'INTOCADO'], teste.estado(pasta, 'auxiliar', [
                f"SELECT DESCPRODUTO FROM EST004 WHERE EMPRESA = {e} AND CODPRODUTO = '{codigo}'" for e in (codigo_destino, 2)]))
            self.assertEqual([8, 4], teste.estado(pasta, 'auxiliar', [
                f"SELECT {campo} FROM EST004 WHERE EMPRESA={codigo_destino} AND CODPRODUTO='{codigo}'"
                for campo in ('PVENDA3', 'PRECOCUSTO')]))
            self.assertEqual(['S', 'N'], teste.estado(pasta, 'principal', [
                f"SELECT REGIMPORT FROM EST004 WHERE EMPRESA = {e} AND CODPRODUTO = '{codigo}'" for e in (codigo_origem, 2)]))


if __name__ == '__main__':
    unittest.main()
