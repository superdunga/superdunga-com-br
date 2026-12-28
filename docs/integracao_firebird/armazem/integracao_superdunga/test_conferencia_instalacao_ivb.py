import tempfile
import unittest
from pathlib import Path
from unittest.mock import Mock, patch

import conferencia_instalacao_ivb as ci


class Instalacao(unittest.TestCase):
    def setUp(self):
        self.perfil = dict(empresa=5, tabelas_cadastros=['EST004'], bancos={
            lado: dict(host=lado, caminho=r'C:\Dados\TESTE.FDB', codigo_empresa=codigo, identidade=letra*64)
            for lado, codigo, letra in [('principal', 4, 'a'), ('auxiliar', 7, 'b')]})
        self.mapa = dict(cadastros=[dict(tabela='EST004', chave=['EMPRESA', 'CODPRODUTO'],
                         colunas_destino=['EMPRESA', 'CODPRODUTO', 'NCM', 'REGSTAMP'],
                         ligacoes={'NCM': dict(tipo='leitura_jdbc', campo_lido='NCM')})])
        self.dados = ci.definir(5, self.perfil, self.mapa)
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.arq = Path(self.tmp.name) / 'teste.dpapi'
        self.fdb = Mock()
        self.cons = [Mock() for _ in range(4)]
        self.fdb.connect.side_effect = self.cons
        for i, con in enumerate(self.cons):
            cur = con.cursor.return_value
            cur.fetchall.side_effect = [[(4 if i%2==0 else 7,)], [], [], [], []]
            cur.fetchone.return_value = ('SD_IVB_E5_' + ('P' if i%2==0 else 'A') + '_CONF', 'NONE', 1)
        for alvo, valor in [('identidade', lambda cur, lado, caminho: self.dados[lado]['IDENTIDADE']),
                            ('getpass', lambda prompt: 'teste')]:
            p = patch.object(ci, alvo, valor)
            p.start()
            self.addCleanup(p.stop)
        p = patch.object(ci.sys, 'stdin', Mock())
        p.start()
        self.addCleanup(p.stop)

    def instalar(self):
        ci.instalar(self.fdb, 5, self.dados, self.arq, lambda b, *a, **kw: b)

    def test_escopo(self):
        self.instalar()
        for i, codigo in enumerate([4, 7]):
            sql = [c.args[0] for c in self.cons[i].execute_immediate.call_args_list]
            self.assertEqual(4, len(sql))
            self.assertIn('CREATE VIEW SD_IVB_CONF_E5_EST004', sql[2])
            self.assertTrue(sql[2].endswith(f'WHERE EMPRESA={codigo}'))
            self.assertEqual(i == 0, 'REGSTAMP' in sql[2])
            self.assertTrue(all(s.startswith('GRANT SELECT') for s in (sql[1], sql[3])))
            self.cons[i+2].rollback.assert_called_once()
            self.cons[i+2].commit.assert_not_called()

    def test_conflito_auxiliar_antes_de_gravar(self):
        self.cons[1].cursor.return_value.fetchall.side_effect = [[(7,)], [], [('existente',)], [], []]
        with self.assertRaises(ValueError):
            self.instalar()
        self.assertFalse(self.arq.exists())
        self.cons[0].execute_immediate.assert_not_called()

    def test_rejeita_escopo_incorreto(self):
        self.cons[1].cursor.return_value.fetchall.side_effect = [[(4,)]]
        with self.assertRaises(ValueError):
            self.instalar()
        self.cons[0].execute_immediate.assert_not_called()
        with self.assertRaises(ValueError):
            ci.definir(1, self.perfil, self.mapa)

    def test_bloqueia_transacao_de_escrita(self):
        self.cons[3].cursor.return_value.fetchone.return_value = ('SD_IVB_E5_A_CONF', 'NONE', 0)
        with self.assertRaises(ValueError):
            self.instalar()
        self.cons[3].rollback.assert_called_once()

    def test_retoma_sem_recriar_principal(self):
        self.cons[1].commit.side_effect = RuntimeError('falha auxiliar')
        with self.assertRaises(RuntimeError):
            self.instalar()
        self.cons[1].rollback.assert_called()
        self.assertTrue(self.arq.exists())
        self.dados = ci.definir(5, self.perfil, self.mapa)
        principal, auxiliar, leitor_p, leitor_a = self.cons
        cols = self.dados['principal']['COLUNAS']['EST004']
        principal.reset_mock()
        principal.cursor.return_value.fetchall.side_effect = [
            [(4,)], [], [('SD_IVB_E5_P_CONF',)],
            [('SD_IVB_CONF_E5_EST004', f'SELECT {cols} FROM EST004 WHERE EMPRESA=4')],
            [('S', 'SD_IVB_CONF_E5_EST004'), ('S', 'SD_IVB_VR_E5_EMPRESA')]]
        auxiliar.commit.side_effect = None
        leitor_p.cursor.return_value.fetchall.side_effect = [[(4,)], [(4,)]]
        auxiliar.cursor.return_value.fetchall.side_effect = [[(7,)], [], [], [], []]
        self.fdb.connect.side_effect = [principal, leitor_p, auxiliar, leitor_p, leitor_a]
        self.instalar()
        principal.execute_immediate.assert_not_called()
