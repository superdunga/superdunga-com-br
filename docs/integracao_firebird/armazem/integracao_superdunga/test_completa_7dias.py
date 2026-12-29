import json
import sqlite3
import unittest
from datetime import date
from unittest.mock import Mock
import completa_7dias as j

MAPA = json.loads((j.BASE.parents[3] / 'modulos/tesouraria/janela7.json').read_text())
PERIODO = j.janela(date(2026, 12, 15))


class Janela(unittest.TestCase):
    def test_limites(self):
        self.assertEqual(PERIODO, ('2026-12-09', '2026-12-16'))
        self.assertEqual(j.janela(date(2027, 1, 1)), ('2026-12-26', '2027-01-02'))

    def test_tabelas(self):
        self.assertEqual(len(MAPA), 17)
        self.assertEqual(MAPA["cr003"], [["DTREC", "REGSTAMP"], ["QTCRCONTADOR"]])
        for nome, regra in MAPA.items():
            with self.subTest(nome=nome), sqlite3.connect(':memory:') as db:
                fields = set(regra[0]) | set(regra[1]) | {'EMPRESA'}
                if nome == 'cr003':
                    fields.update(['NUMCHEQUE', 'BAIXADODEVCRED'])
                if nome == 'zconfig005':
                    fields.update(['NOMEUSER','DESATIVADO','CODCX'])
                if len(regra) == 3:
                    pai, pk, fk, dt = regra[2]
                    db.execute(f'CREATE TABLE {pai}(EMPRESA,{pk},{dt})')
                    db.execute(f"INSERT INTO {pai} VALUES(1,127687,'2026-12-12')")
                db.execute(f"CREATE TABLE {nome}({','.join(sorted(fields))})")
                def inserir(empresa, data, vinculo=1):
                    row = {k:1 for k in fields}
                    row.update({k:data for k in regra[0]})
                    row['EMPRESA'] = empresa
                    if nome=='est008':
                        row['ITEMVENDACONTADOR'] = vinculo if vinculo!=1 else 55908
                    if nome=='est006':
                        row['ITEMCOMPRACONTADOR'] = vinculo
                    if nome=='zconfig005':
                        row['DESATIVADO'] = '0'
                    db.execute(f"INSERT INTO {nome} VALUES({','.join('?' for k in fields)})",
                               [row[k] for k in sorted(fields)])
                inserir(1,'2026-12-08 23:59:59')
                inserir(1,'2026-12-09 00:00:00')
                inserir(1,'2026-12-15 23:59:59.999')
                inserir(1,'2026-12-16 00:00:00')
                inserir(2,'2026-12-10')
                sql = j.sql_tabela(nome, regra, PERIODO)
                self.assertEqual(len(db.execute(*sql).fetchall()),2)
                if len(regra)==3:
                    inserir(1,'2026-11-01',127687)
                    self.assertEqual(len(db.execute(*sql).fetchall()),3)
                if nome=='cr001':
                    db.execute("UPDATE cr001 SET REGSTAMP='2026-12-15' WHERE DTLANC < '2026-12-09'")
                    self.assertEqual(len(db.execute(*sql).fetchall()),3)

    def test_sem_exclusao_parcial(self):
        enviar = Mock(side_effect=[{},RuntimeError('falha')])
        rows = [{'CRCONTADOR':i} for i in range(1,502)]
        with self.assertRaises(RuntimeError):
            j.processar('cr001', MAPA['cr001'], rows, enviar)
        self.assertEqual([c.args[0] for c in enviar.call_args_list], ['dados','dados'])
        enviar.reset_mock()
        j.processar('cr001', MAPA['cr001'], [], enviar)
        with self.assertRaises(ValueError):
            j.processar('cr001', MAPA['cr001'], rows*2, enviar)
        enviar.assert_not_called()

    def test_limite_bytes(self):
        self.assertEqual(len(list(j.lotes([{'a':'x'*450000}]*2))),2)

    def test_contagem(self):
        s = Mock()
        s.post.return_value.status_code=200
        s.post.return_value.json.return_value={'status':'ok','processados':0}
        with self.assertRaises(RuntimeError):
            j.enviar(s,lambda _: 'teste',{},'dados','cr001',[{}])
        self.assertFalse(s.post.call_args.kwargs['allow_redirects'])

if __name__ == '__main__':
    unittest.main()
