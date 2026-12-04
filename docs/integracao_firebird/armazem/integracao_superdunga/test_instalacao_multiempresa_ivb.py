from contextlib import closing
from datetime import date, datetime
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import Mock, patch
from zipfile import ZipFile

from executar_vendas_producao_ivb import integrar_vendas, RelatorioVendasInterrompido
from gravar_cadastros_producao_ivb import contratos_config, executor_cadastros, identidade, role_cadastro
from gravar_documentos_producao_ivb import role_documentos
from homologar_vendas_ivb import criar_auxiliar_teste
from mapear_campos_ivb import mapear
from mapear_vendas_ivb import mapear_vendas
from planejar_vendas_producao_ivb import planejar_vendas, role_leitura_vendas
from plano_cadastros_manual_ivb import dados_para_agente, preparar as preparar_cadastros
from preparar_instalacao_ivb import comandos, preparar, usuarios
from servico_vendas_ivb import conferir_bancos
import test_carga_ivb_esquema_armazem as fixtures


@unittest.skipUnless(fixtures.DLL and fixtures.MODELO and fixtures.JAR, 'Requer Firebird de teste e JAR.')
class InstalacaoMultiempresaTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        fixtures.CargaIvbEsquemaArmazemTest.setUpClass()
        cls.fixture = fixtures.CargaIvbEsquemaArmazemTest()

    def test_perfil_e_ddl_usam_codigos_distintos(self):
        cfg = dict(IntegraAuto='N', IntegraCadastros='S', EmpOrigem='4', EmpDestino='7', ImportProduto='S')
        perfil = dict(empresa=5, computador='TESTE-IVB', fbclient=r'C:\Firebird\fbclient.dll', bancos={
            lado: dict(host=lado, caminho=r'C:\Dados\ESTOQUE.FDB', codigo_empresa=codigo, identidade=s * 64)
            for lado, codigo, s in (('principal', 4, 'a'), ('auxiliar', 7, 'b'))})
        with tempfile.TemporaryDirectory() as pasta:
            out = Path(pasta) / 'preparado'
            preparar(fixtures.JAR, perfil, cfg, out)
            p = json.loads((out / 'perfil.json').read_text(encoding='ascii'))
            self.assertEqual('SD_IVB_E5_P_VRO', p['bancos']['principal']['usuario_leitura'])
            self.assertIn('EST004', p['tabelas_cadastros'])
            for lado, codigo in (('principal', 4), ('auxiliar', 7)):
                sql = (out / f'{lado}.sql').read_text(encoding='ascii')
                self.assertIn(f'WHERE E.EMPRESA = {codigo}', sql)
                self.assertIn('SD_IVB_VR_E5_EST007', sql)
                self.assertNotIn('SD_IVB_VR_E1_', sql)
        origem, auxiliar = Mock(), Mock()
        origem.execute.return_value.fetchall.return_value = []
        escopo = dict(empresa=5, origem_firebird=4, destino=7)
        plano = planejar_vendas(origem, auxiliar, {}, {}, date(2026, 12, 1), config=cfg, **escopo)
        sql, binds = origem.execute.call_args.args
        self.assertIn('SD_IVB_VR_E5_EST007', sql)
        self.assertEqual(4, binds[0])
        self.assertEqual(5, plano['empresa'])
        with self.assertRaises(ValueError):
            planejar_vendas(origem, auxiliar, {}, {}, date(2026, 12, 1),
                            config={**cfg, 'EmpDestino': 1}, **escopo)

    def test_empresa_5_grava_so_na_copia_e_nao_repete_a_venda(self):
        fixture = self.fixture
        cfg = dict(IntegraAuto='N', IntegraCadastros='S', EmpOrigem='4', EmpDestino='7', ImportProduto='S',
                   DataInicialVendas='2026-11-30', TiposReceb='2')
        with criar_auxiliar_teste(fixture.modelo) as auxiliar:
            fixture.semear_auxiliar(auxiliar.parent, [
                *[("""INSERT INTO EST007 (EMPRESA, VENDACONTADOR, TIPOVENDA, FINANCGERADO, CMCONTADOR,
                    REGIMPORT, REGDISAB, CANCELADO, DTVENDA, MOVIMENTAESTOQUE, TOTGERAL)
                    VALUES (?, ?, 'VE', 'S', 2, 'N', 'N', 'N', ?, 'S', 10)""",
                   (emp, venda, datetime(2026, 11, 30, 12))) for emp, venda in ((1, 199), (4, 200))],
                ("""INSERT INTO EST008 (EMPRESA, ITEMVENDACONTADOR, VENDACONTA, QTDE, PRODUTO,
                    TIPOVENDA, MOVESTOQUE, CANCELADO, VALOR, TOTPROD)
                    VALUES (4, 200, 1, 1, ?, 'V', 'S', 'N', 10, 10)""", (fixtures.PRODUTO,)),
                ("""INSERT INTO CR001 (EMPRESA, CRCONTADOR, TIPODOCORIGEM, NUMDOCORIGEM, CMCONTADOR, VLRPARCELA)
                    VALUES (4, 1, 'VENDA', 200, 2, 10)""", ()),
            ], nome='principal_teste.fdb')
            fixture.semear_auxiliar(auxiliar.parent, [
                ("INSERT INTO ZCONFIG008 (EMPRESA, CONFIGCONTA, VALOR) VALUES (7, 10011, '3')", ()),
                ("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO) VALUES (7, ?, 'ESTOQUE')", (fixtures.PRODUTO,)),
                ("""INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, TIPONOTA, TIPONF, CLASSIFICACAO,
                    NUMDOC, BAIXAESTOQUE, CANCELADO, DTCOMPRA)
                    VALUES (7, 77, 'RV', 'EN', '1', 'ESTOQUE', 'S', 'N', ?)""", (datetime(2026, 11, 29),)),
                ("""INSERT INTO EST006 (EMPRESA, ITEMCOMPRACONTADOR, COMPRACONTA, PRODUTO, QTDE, MOVESTOQUE, CANCELADO)
                    VALUES (7, 1, 77, ?, 2, 'S', 'N')""", (fixtures.PRODUTO,)),
            ], nome=auxiliar.name)
            principal = auxiliar.with_name('principal_teste.fdb')
            with ZipFile(fixtures.JAR) as jar:
                mapa, vendas = mapear(jar, incluir_opcionais=True), mapear_vendas(jar)
            conexoes = {}
            for lado, caminho, codigo in (('principal', principal, 4), ('auxiliar', auxiliar, 7)):
                fdb = fixture.fdb
                u = usuarios(5, lado)
                with closing(fdb.connect(dsn=str(caminho), user='SYSDBA', charset='UTF8')) as con:
                    cur = con.cursor()
                    for sql in comandos(lado, 5, codigo, mapa, vendas, cfg):
                        cur.execute(sql)
                    con.commit()
                    banco = identidade(cur, lado, str(caminho))
                def conectar(usuario, role, *, p=caminho):
                    return fdb.connect(dsn=str(p), charset='UTF8', user=usuario, role=role)
                conexoes[lado] = dict(
                    caminho=str(caminho), identidade=banco, codigo_empresa=codigo,
                    usuario_leitura=u['vro'], usuario_escrita=u['vrw'],
                    leitura=lambda f=conectar, usr=u['vro']: f(usr, role_leitura_vendas(5)),
                    escrita=lambda f=conectar, usr=u['vrw'], l=lado: f(usr, role_documentos(l, 5)),
                )
            self.assertEqual({'principal', 'auxiliar'}, set(conferir_bancos(fixture.fdb, conexoes, 5)))
            with closing(conexoes['principal']['leitura']()) as con:
                with self.assertRaises(fdb.DatabaseError):
                    con.cursor().execute('SELECT EMPRESA FROM EST007').fetchall()
                con.rollback()
            diario = auxiliar.with_name('vendas.sqlite')
            def rodar(pedido, **opcoes):
                return integrar_vendas(diario, pedido, date(2026, 11, 30), config=cfg, mapa=mapa, mapa_vendas=vendas,
                                       conexoes=conexoes, empresa=5, origem=4, destino=7, **opcoes)
            previa = rodar('a' * 32)
            self.assertEqual(0, previa['integradas'])
            aprovadas = {v['origem']: v['hash'] for v in previa['previa_vendas'] if v['hash']}
            self.assertEqual({200}, set(aprovadas))
            with patch('gravar_documentos_producao_ivb.iniciar_reserva', side_effect=RuntimeError('begin')):
                with self.assertRaises(RelatorioVendasInterrompido):
                    rodar('a' * 32, modo='gravar', aprovadas=aprovadas)
            retorno = rodar('b' * 32, modo='gravar', aprovadas=aprovadas, reserva_de='a' * 32)
            self.assertEqual(1, retorno['integradas'])
            self.assertEqual([], rodar('b' * 32)['previa_vendas'])
            self.assertEqual([1, 1], fixture.estado(auxiliar.parent, 'auxiliar_teste',
                ['SELECT COUNT(*) FROM EST007', 'SELECT COUNT(*) FROM EST007 WHERE EMPRESA=7']))
            self.assertEqual(['N', 'S'], fixture.estado(auxiliar.parent, 'principal_teste',
                ['SELECT REGIMPORT FROM EST007 WHERE EMPRESA=1', 'SELECT REGIMPORT FROM EST007 WHERE EMPRESA=4']))
            with self.assertRaises(RelatorioVendasInterrompido):
                rodar('c' * 32, modo='gravar', aprovadas=aprovadas, reserva_de='a' * 32)

    def test_empresa_5_cadastros_gravam_e_marcam_so_a_empresa_mapeada(self):
        fixture = self.fixture
        cfg = dict(IntegraAuto='N', IntegraCadastros='S', EmpOrigem='4', EmpDestino='7', ImportProduto='S')
        with criar_auxiliar_teste(fixture.modelo) as auxiliar:
            bancos = {'principal': auxiliar.with_name('principal_teste.fdb'), 'auxiliar': auxiliar}
            fdb = fixture.fdb
            with ZipFile(fixtures.JAR) as jar:
                mapa, vendas = mapear(jar, incluir_opcionais=True), mapear_vendas(jar)
            gravar = {}
            for lado, codigo in (('principal', 4), ('auxiliar', 7)):
                caminho = bancos[lado]
                u = usuarios(5, lado)
                with closing(fdb.connect(dsn=str(caminho), user='SYSDBA', charset='UTF8')) as con:
                    cur = con.cursor()
                    if lado == 'principal':
                        for empresa, nome in ((1, 'FORA'), (4, 'ORIGEM')):
                            cur.execute("""INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT)
                                VALUES (?, '009999', ?, 'N')""", (empresa, nome))
                    else:
                        cur.execute("""INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO)
                            VALUES (1, '009999', 'OUTRA EMPRESA')""")
                    for sql in comandos(lado, 5, codigo, mapa, vendas, cfg):
                        cur.execute(sql)
                    con.commit()
                    banco = identidade(cur, lado, str(caminho))
                def conectar(usuario=u['crw'], p=caminho, role=role_cadastro(lado, 5)):
                    return fdb.connect(dsn=str(p), charset='UTF8', user=usuario, role=role)
                gravar[lado] = executor_cadastros(conectar, lado, usuario=u['crw'], caminho=str(caminho),
                                                  identidade_esperada=banco, contrato=contratos_config(mapa, cfg),
                                                  empresa=5, origem=4, destino=7)
            def coletar():
                with closing(fdb.connect(dsn=str(bancos['principal']), charset='UTF8', user=usuarios(5, 'principal')['cro'])) as con:
                    return preparar_cadastros(con, mapa, cfg, empresa=5, somente_pendentes=True, views_empresa=True)
            plano = coletar()
            self.assertEqual(1, len(plano['operacoes']))
            self.assertEqual(7, plano['operacoes'][0]['chave']['EMPRESA'])
            dados = dados_para_agente(plano, empresa=5)
            pedido = dict(empresa=5, fase='cadastros')
            prova = gravar['auxiliar'](dict(pedido, lado='auxiliar'), dados)
            self.assertEqual(prova, gravar['principal'](dict(pedido, lado='principal', prova_auxiliar=prova), dados))
            self.assertEqual([], coletar()['operacoes'])
            self.assertEqual([1, 1], fixture.estado(auxiliar.parent, 'auxiliar_teste', [
                "SELECT COUNT(*) FROM EST004 WHERE EMPRESA=7 AND DESCPRODUTO='ORIGEM'",
                "SELECT COUNT(*) FROM EST004 WHERE EMPRESA=1 AND DESCPRODUTO='OUTRA EMPRESA'"]))
            self.assertEqual(['N'], fixture.estado(auxiliar.parent, 'principal_teste', [
                "SELECT REGIMPORT FROM EST004 WHERE EMPRESA=1 AND CODPRODUTO='009999'"]))


if __name__ == '__main__':
    unittest.main()
