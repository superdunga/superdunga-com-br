import sqlite3
import unittest
from datetime import datetime

from agente_cadastros_periodico import conferir_bancos, DivergenciaCadastro, _revalidar_auxiliar


class ConferenciaTest(unittest.TestCase):
    def test_quinze_produtos(self):
        codigos = {
            '02071422': '900001 900002 900003 900004 900005 900006 900007 900008 900009',
            '02071413': '900010 900011 900012 900013',
            '02071433': '900014',
            '02071423': '900015',
        }
        sqlite3.register_converter('STAMP_IVB', lambda b: datetime.fromisoformat(b.decode()))
        def banco():
            con = sqlite3.connect(':memory:', detect_types=sqlite3.PARSE_DECLTYPES)
            self.addCleanup(con.close)
            con.execute('CREATE TABLE EST004 (EMPRESA INT, CODPRODUTO TEXT, NCM TEXT, '
                        'DESCPRODUTO TEXT, REGIMPORT TEXT, REGSTAMP STAMP_IVB)')
            return con
        a, b = banco(), banco()
        chaves = ('EMPRESA', 'CODPRODUTO')
        cols = (*chaves, 'NCM', 'DESCPRODUTO', 'REGIMPORT', 'REGSTAMP')
        contrato = {'EST004': (chaves, cols)}
        links = {c: dict(tipo='leitura_jdbc', campo_lido=c) for c in cols}
        links['EMPRESA'] = dict(tipo='calculado')
        specs = {'EST004': dict(tabela='EST004', chave=chaves, colunas_destino=cols, ligacoes=links)}
        plano, log = [], []
        stamp = '2026-12-28 15:10:00'
        for ncm, lista in codigos.items():
            for codigo in lista.split():
                for con, valor in ((a, ncm), (b, '02071400')):
                    con.execute('INSERT INTO EST004 VALUES (1,?,?,?,?,?)',
                                (codigo, valor, 'Teste', 'N' if con is a else 'S', stamp))
                plano.append(dict(tabela='EST004', acao='upsert', regstamp_origem=stamp,
                                  chave=dict(EMPRESA=1, CODPRODUTO=codigo),
                                  campos=dict(NCM=ncm, DESCPRODUTO='Teste', REGIMPORT='N',
                                              REGSTAMP={'datetime': stamp})))
        motivos = []
        def validar():
            log.clear()
            motivos.clear()
            def registrar(t, k, c, m):
                log.append((k['CODPRODUTO'], c))
                motivos.append(m)
            conferir_bancos(a.cursor(), b.cursor(), plano, specs, contrato, 1, 1,
                            registrar)
        with self.assertRaises(DivergenciaCadastro):
            validar()
        self.assertEqual(log, [(c, 'NCM') for l in codigos.values() for c in l.split()])
        self.assertEqual(len(log), 15)
        self.assertEqual(motivos, ['auxiliar diferente do plano'] * 15)
        tentativas, eventos = [], []
        def ler(log):
            tentativas.append(True)
            conferir_bancos(a.cursor(), b.cursor(), plano, specs, contrato, 1, 1, log)
        def salvar(*evento):
            eventos.append(evento)
        with self.assertRaises(DivergenciaCadastro):
            _revalidar_auxiliar(ler, lambda: None, salvar)
        self.assertEqual((len(tentativas), len(eventos)), (2, 15))
        eventos.clear()
        tentativas.clear()
        plano[0]['campos']['NCM'] = '02071400'
        with self.assertRaises(DivergenciaCadastro):
            validar()
        self.assertEqual(motivos[0], 'principal diferente do plano')
        plano[0]['campos']['NCM'] = '02071422'
        def renovar():
            b.executemany('UPDATE EST004 SET NCM=? WHERE CODPRODUTO=?',
                          [(op['campos']['NCM'], op['chave']['CODPRODUTO']) for op in plano])
        _revalidar_auxiliar(ler, renovar, salvar)
        self.assertEqual((len(tentativas), eventos), (2, []))
        with self.assertRaises(DivergenciaCadastro):
            a.execute("UPDATE EST004 SET DESCPRODUTO='Outro' WHERE CODPRODUTO='900015'")
            _revalidar_auxiliar(ler, self.fail, salvar)
        a.execute("UPDATE EST004 SET DESCPRODUTO='Teste' WHERE CODPRODUTO='900015'")
        validar()
        self.assertEqual(log, [])
        a.execute("UPDATE EST004 SET DESCPRODUTO='Outro' WHERE CODPRODUTO='900015'")
        with self.assertRaises(DivergenciaCadastro):
            validar()
        self.assertEqual(log, [('900015', 'DESCPRODUTO')])
        a.execute("UPDATE EST004 SET REGSTAMP='2026-12-28 15:11:00' WHERE CODPRODUTO='900015'")
        validar()
        self.assertEqual(log, [('900015', 'REGSTAMP')])
        b.execute("DELETE FROM EST004 WHERE CODPRODUTO='900001'")
        bloqueadas = set()
        tentativas.clear()
        _revalidar_auxiliar(ler, lambda: None, salvar, bloqueadas)
        self.assertEqual(len(tentativas), 2)
        self.assertEqual(len(bloqueadas), 2)
        self.assertTrue(any('900001' in chave for _, chave in bloqueadas))
