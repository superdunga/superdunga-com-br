from contextlib import closing
from copy import deepcopy
from datetime import datetime
import hashlib
import json
from pathlib import Path
import secrets
import subprocess
import tempfile
import time
from zipfile import ZipFile
import unittest
from unittest.mock import patch

from controle_producao_ivb import serializar
from agente_producao_ivb import AgenteProducao, transporte
import gravar_cadastros_producao_ivb as cadastros
import gravar_documentos_producao_ivb as documentos
from gravar_cadastros_producao_ivb import identidade
from gravar_documentos_producao_ivb import (
    ROLES, acesso, contratos_documentos, executor_documentos, permissoes_documentos, validar_documento,
)
from homologar_cadastros_ivb import criar_copias
from mapear_vendas_ivb import mapear_vendas
from plano_cadastros_manual_ivb import preparar
from plano_documentos_manual_ivb import dados_para_agente, preparar_entradas, preparar_vendas_aptas
import test_carga_ivb_esquema_armazem as fixture
from test_agente_producao_ivb import ENDPOINT, PHP, OPENSSL, canal


def disparar(privado, aprovacao):
    sql = '''require $argv[1];
    $_SERVER['DOCUMENT_ROOT'] = $argv[2];
    putenv('IVB_PRODUCAO_CANAL_DIR=' . $argv[3]);
    $a = json_decode(stream_get_contents(STDIN), true);
    $resposta = ivbProducaoCanalTransacao(static function (&$estado) use ($a) {
        return ivbProducaoCanalDisparar($estado, $a, 7, time());
    });
    echo $resposta[0];'''
    return subprocess.run([PHP, '-r', sql, str(ENDPOINT.with_name('ivb_producao_canal.php')),
                           str(privado.parent / 'web'), str(privado)], input=json.dumps(aprovacao),
                          text=True, capture_output=True, check=True).stdout


def registro(tabela, **campos):
    return {'tabela': tabela, 'campos': {'EMPRESA': 1, **campos}}


def documento(origem, *registros):
    return {'origem': origem, 'regstamp_origem': '2026-12-01 09:00:00', 'registros': list(registros)}


class DocumentosProducaoTest(unittest.TestCase):
    @unittest.skipUnless(fixture.DLL and fixture.MODELO and fixture.JAR, 'Requer modelo isolado do Firebird.')
    def test_vendas_exclusivas_sem_reserva_do_caixa(self):
        fixture.CargaIvbEsquemaArmazemTest.setUpClass()
        base = fixture.CargaIvbEsquemaArmazemTest()
        import fdb
        with criar_copias(base.modelo) as pasta:
            def conectar(lado):
                return fdb.connect(dsn=str(pasta / f'{lado}.fdb'), charset='UTF8', user='SYSDBA')

            def abrir(con, lado):
                documentos.iniciar_reserva(con, lado, 'vendas_aptas', auxiliar_exclusivo_ivb=True)
                return con.cursor()

            sql = 'INSERT INTO EST007 (EMPRESA, VENDACONTADOR) VALUES (1, ?)'
            numero = 'SELECT COALESCE(MAX(VENDACONTADOR), 0)+1 FROM EST007 WHERE EMPRESA=1'
            with closing(conectar('auxiliar')) as a, closing(conectar('auxiliar')) as b:
                b.cursor().execute('SELECT VENDACONTADOR FROM EST007').fetchall()
                c = abrir(a, 'auxiliar')
                n = c.execute(numero).fetchone()[0]
                c.execute(sql, (n,))
                b.rollback()
                outro = abrir(b, 'auxiliar')
                self.assertEqual(n, outro.execute(numero).fetchone()[0])
                with self.assertRaises(fdb.DatabaseError) as ex:
                    outro.execute(sql, (n,))
                self.assertTrue(set(ex.exception.args[1:]) & {335544665, 335544345, 335544336})
                b.rollback()
                a.commit()
                self.assertEqual(n + 1, b.cursor().execute(numero).fetchone()[0])
                self.assertEqual(1, b.cursor().execute('SELECT COUNT(*) FROM EST007').fetchone()[0])

            with closing(conectar('principal')) as ivb, closing(conectar('principal')) as caixa:
                caixa.cursor().execute(sql, (50,))
                caixa.commit()
                # Simulate the PDV with a sale in progress both before and after IVB begins.
                direto = abrir(caixa, 'principal')
                direto.execute(sql, (51,))
                c = abrir(ivb, 'principal')
                c.execute("UPDATE EST007 SET REGIMPORT='S', REGDISAB='S' WHERE EMPRESA=1 AND VENDACONTADOR=50")
                direto.execute(sql, (52,))
                caixa.commit()
                ivb.commit()
                self.assertEqual([(50,'S'), (51,'N'), (52,'N')], caixa.cursor().execute(
                    'SELECT VENDACONTADOR, REGIMPORT FROM EST007 WHERE EMPRESA=1 ORDER BY 1').fetchall())

    def test_rejeita_financeiro_que_nao_pertence_ao_documento(self):
        escopo = {'EST043': ('EMPRESA', 'FRETECONTADOR', 'CLASSIFICACAO', 'NUMDOC', 'TRANSPORTADORA'),
                  'CP001': ('EMPRESA', 'CPCONTADOR', 'TIPODOCORIGEM', 'NUMDOCORIGEM')}
        cab = registro('EST043', FRETECONTADOR=701, CLASSIFICACAO='1', NUMDOC='77', TRANSPORTADORA=3)
        cp = registro('CP001', CPCONTADOR=10, TIPODOCORIGEM='FRETE', NUMDOCORIGEM='701')
        certo = documento(55, cab, cp)
        self.assertEqual(('EST043', 701), validar_documento('compras_cte', escopo, certo))
        errado = deepcopy(certo)
        errado['registros'][1]['campos']['NUMDOCORIGEM'] = '702'
        with self.assertRaisesRegex(ValueError, 'Financeiro'):
            validar_documento('compras_cte', escopo, errado)

    @unittest.skipUnless(fixture.JAR, 'Requer o JAR revisado.')
    def test_materializa_a_previa_sem_fixar_numeros_no_auxiliar(self):
        with ZipFile(fixture.JAR) as jar:
            mapa = fixture.mapear(jar)
            contratos = contratos_documentos(mapa, mapear_vendas(jar))
        plano = fixture.preparar(mapa)
        hora = datetime(2026, 12, 1, 15)
        congelado = preparar_entradas(plano, contratos,
            {('EST005', 101): hora, ('EST005', 102): hora, ('EST043', 30): hora})
        envelopes = json.loads(dados_para_agente(congelado))
        self.assertEqual([101, 102, 30], [d['origem'] for d in envelopes], congelado['pendentes'])
        self.assertEqual(['EST005', 'EST005', 'EST043'], [d['registros'][0]['tabela'] for d in envelopes])
        self.assertEqual(['EST006', 'EST022'], [d['registros'][1]['tabela'] for d in envelopes[:2]])
        for d in envelopes:
            registros = {r['tabela']: r['campos'] for r in d['registros']}
            cab, n = validar_documento('compras_cte', contratos, d)
            self.assertEqual(n, registros['CP001']['NUMDOCORIGEM'])
            self.assertEqual(d['origem'], registros['BNC001']['NUMDOCORIGEM'])
            self.assertIn(cab, registros)

    @unittest.skipUnless(fixture.DLL and fixture.MODELO and fixture.JAR and PHP and OPENSSL,
                         'Requer Firebird isolado, JAR, PHP e OpenSSL.')
    def test_compra_cte_e_venda_em_copias_com_roles_restritas(self):
        fixture.CargaIvbEsquemaArmazemTest.setUpClass()
        base = fixture.CargaIvbEsquemaArmazemTest()
        with ZipFile(fixture.JAR) as jar:
            contratos = contratos_documentos(base.mapa, mapear_vendas(jar))
        usuarios = {'principal': 'SD_TESTE_DOC_MARCA', 'auxiliar': 'SD_TESTE_DOC_GRAVA'}
        produto = '000654'
        with criar_copias(base.modelo) as pasta:
            def conectar(lado, restrito=False):
                return base.fdb.connect(dsn=str(pasta / f'{lado}.fdb'), charset='UTF8',
                                        user=usuarios[lado] if restrito else 'SYSDBA',
                                        role=ROLES[lado] if restrito else None)

            executores = {}
            importar_cadastros = {}
            contrato_cadastro = cadastros.contratos(base.mapa, ('EST004',))
            for lado in usuarios:
                caminho = str(pasta / f'{lado}.fdb')
                with closing(conectar(lado)) as con, closing(con.cursor()) as cur:
                    for sql in permissoes_documentos(lado, contratos):
                        cur.execute(sql)
                    cur.execute(f'GRANT {ROLES[lado]} TO USER {usuarios[lado]}')
                    for sql in cadastros.permissoes(lado, contrato_cadastro):
                        cur.execute(sql)
                    cur.execute(f'GRANT {cadastros.ROLES[lado]} TO USER {usuarios[lado]}')
                    if lado == 'principal':
                        cur.execute("INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, REGIMPORT) VALUES (1, 101, 'N')")
                        cur.execute("INSERT INTO EST043 (EMPRESA, FRETECONTADOR, REGIMPORT) VALUES (1, 102, 'N')")
                        cur.execute("INSERT INTO EST007 (EMPRESA, VENDACONTADOR, REGIMPORT) VALUES (1, 103, 'N')")
                        cur.execute("INSERT INTO EST004 (EMPRESA, CODPRODUTO, DESCPRODUTO, REGIMPORT) VALUES (1, ?, ?, 'N')",
                                    (produto, 'PRODUTO DE TESTE'))
                    else:
                        cur.execute("INSERT INTO ZCONFIG008 (EMPRESA, CONFIGCONTA, VALOR) VALUES (1, 10011, '3')")
                        cur.execute("INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, NUMDOC) VALUES (1, 500, 'ENTRADA DIRETA')")
                    con.commit()
                    id_banco = identidade(cur, lado, caminho)
                executores[lado] = executor_documentos(lambda l=lado: conectar(l, True), lado,
                    usuario=usuarios[lado], caminho=caminho, identidade_esperada=id_banco, contratos=contratos,
                    auxiliar_exclusivo_ivb=True)
                importar_cadastros[lado] = cadastros.executor_cadastros(
                    lambda l=lado, dsn=caminho: base.fdb.connect(dsn=dsn, charset='UTF8',
                        user=usuarios[l], role=cadastros.ROLES[l]), lado, usuario=usuarios[lado],
                    caminho=caminho, identidade_esperada=id_banco, contrato=contrato_cadastro)

            compras = [
                documento(101, registro('EST005', COMPRACONTADOR=701, TIPONOTA='RV', CLASSIFICACAO='1',
                                        FORNECEDOR=3, NUMDOC='COMPRA-701', TIPONF='EN', BAIXAESTOQUE='S', CANCELADO='N'),
                          registro('EST006', ITEMCOMPRACONTADOR=701, COMPRACONTA=1, PRODUTO=produto,
                                   QTDE=3, MOVESTOQUE='S', CANCELADO='N', TIPONF='EN'),
                          registro('BNC001', MOVCONTADOR=991, TIPODOCORIGEM='COMPR', NUMDOCORIGEM='101')),
                documento(102, registro('EST043', FRETECONTADOR=702, CLASSIFICACAO='1',
                                        TRANSPORTADORA=3, NUMDOC='CTE-702'),
                          registro('CP001', CPCONTADOR=990, TIPODOCORIGEM='FRETE', NUMDOCORIGEM='702')),
            ]
            vendas = [documento(103, registro('EST007', VENDACONTADOR=703, DOCORIGEMGERADO=103,
                       CLASSIFICACAO='I', TIPOGERADO='IMP', FINANCGERADO='N', TIPOVENDA='VE',
                       CANCELADO='N', MOVIMENTAESTOQUE='S'),
                       registro('EST008', ITEMVENDACONTADOR=703, VENDACONTA=1, PRODUTO=produto,
                                QTDE=2, MOVESTOQUE='S', CANCELADO='N', TIPOVENDA='V'))]
            with closing(conectar('principal')) as con, closing(con.cursor()) as cur:
                for doc, (tab, chave) in zip(compras + vendas,
                        [('EST005', 'COMPRACONTADOR'), ('EST043', 'FRETECONTADOR'), ('EST007', 'VENDACONTADOR')]):
                    stamp = cur.execute(f'SELECT REGSTAMP FROM {tab} WHERE EMPRESA=1 AND {chave}=?',
                                        (doc['origem'],)).fetchone()[0]
                    doc['regstamp_origem'] = stamp.isoformat(sep=' ')

            with closing(conectar('principal')) as con:
                cadastro = preparar(con, base.mapa, {'ImportProduto': 'S'})['operacoes']
            self.assertEqual([produto], [op['chave']['CODPRODUTO'].strip() for op in cadastro])
            venda = vendas[0]
            plano_vendas = preparar_vendas_aptas([
                {'venda_origem': 103, 'situacao': 'apta', 'cabecalho': venda['registros'][0],
                 'itens': venda['registros'][1:]},
                {'venda_origem': 104, 'situacao': 'pendente_revisao', 'motivo': 'saldo_insuficiente'},
            ], contratos, {103: datetime.fromisoformat(venda['regstamp_origem'])})
            self.assertEqual([{'origem': 104, 'motivo': 'saldo_insuficiente'}], plano_vendas['pendentes'])
            self.assertEqual(vendas, json.loads(dados_para_agente(plano_vendas)))
            fases = {'cadastros': serializar(cadastro).encode(), 'compras_cte': serializar(compras).encode(),
                     'vendas_aptas': dados_para_agente(plano_vendas)}
            aprovacao = {'operador': 7, 'expira_em': int(time.time()) + 120, 'etapas': {
                fase: {'empresa': 1, 'automatico': False, 'lote': '7' * 32, 'fase': fase,
                       'tentativa': secrets.token_hex(16), 'plano': hashlib.sha256(plano).hexdigest()}
                for fase, plano in fases.items()}}
            with closing(conectar('auxiliar')) as con, closing(con.cursor()) as cur:
                cur.execute("INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, NUMDOC) VALUES (1, 725, 'DIRETA SIMULTANEA')")
                with self.assertRaisesRegex(base.fdb.DatabaseError, 'lock conflict'):
                    executores['auxiliar']({'lado': 'auxiliar', 'fase': 'compras_cte'}, fases['compras_cte'])
                con.commit()
            bloqueios = []
            numerar = documentos.numerar_documentos

            def numerar_com_concorrencia(cur, fase, contrato, docs, **escopo):
                if fase == 'compras_cte':
                    with closing(conectar('auxiliar')) as outra:
                        from fdb import TPB, isc_tpb_nowait
                        tpb = TPB()
                        tpb.lock_resolution = isc_tpb_nowait
                        outra.begin(tpb=tpb)
                        with closing(outra.cursor()) as c:
                            with self.assertRaisesRegex(base.fdb.DatabaseError, 'lock conflict'):
                                c.execute("INSERT INTO EST005 (EMPRESA, COMPRACONTADOR, NUMDOC) "
                                          "VALUES (1, 900, 'NAO DEVE GRAVAR')")
                        outra.rollback()
                    bloqueios.append(fase)
                return numerar(cur, fase, contrato, docs, **escopo)
            tokens = {l: secrets.token_hex(32) for l in usuarios}
            with tempfile.TemporaryDirectory(prefix='sd-ivb-documentos-https-') as tmp:
                raiz = Path(tmp)
                with canal(raiz, tokens) as (url, cert, privado), patch.object(
                        documentos, 'numerar_documentos', side_effect=numerar_com_concorrencia):
                    for fase, plano in fases.items():
                        self.assertEqual('201', disparar(privado, aprovacao))
                        adaptadores = importar_cadastros if fase == 'cadastros' else executores
                        for lado in ('auxiliar', 'principal'):
                            cliente = transporte(url, tokens[lado], str(cert))
                            agente = AgenteProducao(lado, raiz / f'{lado}.sqlite', cliente,
                                                    lambda _: plano, adaptadores[lado])
                            self.assertTrue(agente.processar_uma())
                            self.assertFalse(agente.processar_uma())
                        self.assertEqual('concluido', json.loads((privado / 'producao.json').read_text())['passo'])
                        if fase == 'cadastros':
                            with self.assertRaisesRegex(ValueError, 'Saldo insuficiente'):
                                executores['auxiliar']({'lado': 'auxiliar', 'fase': 'vendas_aptas'}, fases['vendas_aptas'])
                        else:
                            with self.assertRaisesRegex(ValueError, 'ja existe'):
                                executores['auxiliar']({'lado': 'auxiliar', 'fase': fase}, plano)
                    self.assertEqual('409', disparar(privado, aprovacao))
            with closing(conectar('auxiliar', True)) as con, closing(con.cursor()) as cur:
                self.assertEqual(1, cur.execute('SELECT SD_IVB_SALDO_E1(?) FROM RDB$DATABASE', (produto,)).fetchone()[0])
                for sql in (f"UPDATE {acesso('auxiliar', 'EST005')} SET NUMDOC = 'alterada'",
                            f"DELETE FROM {acesso('auxiliar', 'EST043')}",
                            f"INSERT INTO {acesso('auxiliar', 'EST005')} (EMPRESA, COMPRACONTADOR) VALUES (2, 800)"):
                    with self.assertRaises(base.fdb.DatabaseError, msg=sql):
                        cur.execute(sql)
                    con.rollback()
            self.assertGreaterEqual(bloqueios.count('compras_cte'), 1)
            self.assertEqual(['ENTRADA DIRETA', 1, 1, 1, 726, 726, 1, 101, 1], base.estado(pasta, 'auxiliar', [
                'SELECT NUMDOC FROM EST005 WHERE COMPRACONTADOR = 500', 'SELECT COUNT(*) FROM EST006',
                'SELECT COUNT(*) FROM EST043', 'SELECT COUNT(*) FROM CP001',
                "SELECT COMPRACONTADOR FROM EST005 WHERE NUMDOC = 'COMPRA-701'",
                'SELECT ITEMCOMPRACONTADOR FROM EST006', 'SELECT NUMDOCORIGEM FROM CP001',
                'SELECT NUMDOCORIGEM FROM BNC001', 'SELECT ITEMVENDACONTADOR FROM EST008']))


if __name__ == '__main__':
    unittest.main()
