import unittest
import json
import os
import shutil
import subprocess
from tempfile import TemporaryDirectory
from pathlib import Path
from urllib.error import HTTPError
from agente_cadastros_periodico import (conferir_previa, mensagens_confirmacao, confirmar_com_limite,
                                        ConfirmacaoSuspensa, MAX_POST, serializar, entregar_recibo)


class PreviaExecutavel(unittest.TestCase):
    def test_compara_codigo_interno_e_versao(self):
        ops = [dict(tabela='EST004', chave=dict(EMPRESA=1,CODPRODUTO='000003'), regstamp_origem='v1')]
        conferir_previa(ops,[['EST004',dict(CODPRODUTO='000003'),'v1']])
        for esperados in ([], [['EST004',dict(CODPRODUTO='3'),'v1']], [['EST004',dict(CODPRODUTO='000003'),'v2']]):
            with self.assertRaisesRegex(ValueError,'desatualizada'):
                conferir_previa(ops,esperados)


class Confirmacoes(unittest.TestCase):
    def test_blocos_mesmo_pedido(self):
        from agente_cadastros_periodico import planos_cadastros, assinatura
        ops = [dict(tabela='EST004', acao='upsert', chave={'CODPRODUTO':str(i)},
                    campos={'texto':'a'*6200}) for i in range(1352)]
        plano = dict(operacoes=ops, hash_operacoes=assinatura(ops), empresa=1, automatico=False, fase='cadastros')
        paginas = planos_cadastros(plano, 1)
        self.assertEqual([len(json.loads(p)) for p in paginas], [200]*6+[152])
        recibo = dict(id='grande', etapa='preparar', ok=True, paginas=paginas, total=len(ops))
        msgs = list(mensagens_confirmacao(recibo))
        self.assertTrue(all(len(serializar(m).encode())<=MAX_POST for m in msgs))
        teste = Path(__file__).resolve().parents[4] / 'tests' / 'ivb_cadastros_execucoes_test.php'
        proc = subprocess.run(['php', str(teste), '--blocos'], input=serializar(msgs).encode(), capture_output=True)
        self.assertEqual(proc.returncode, 0, proc.stderr.decode(errors='replace')[:2000])
        self.assertIn(b'1352 OK', proc.stdout)

    def test_539_ficticios_python_php(self):
        plano = json.dumps([dict(acao='upsert', tabela='EST004', chave=i,
                                 texto=('A"\\\u00e7\U0001f600' * 450)) for i in range(539)], ensure_ascii=False)
        r = dict(id='job-sintetico', etapa='preparar', ok=True, plano=plano)
        partes = list(mensagens_confirmacao(r))
        self.assertGreater(len(serializar(r)), 1048576)
        self.assertTrue(all(len(serializar(p).encode()) <= MAX_POST for p in partes))
        self.assertEqual(''.join(p['trecho'] for p in partes[:-1]), plano)
        if not shutil.which('php'):
            self.skipTest('PHP CLI necessario para testar o receptor')
        teste = Path(__file__).resolve().parents[4] / 'tests' / 'ivb_cadastros_execucoes_test.php'
        proc = subprocess.run(['php', str(teste), '--partes-sinteticas'],
                              input=serializar(partes).encode(), capture_output=True)
        self.assertEqual(proc.returncode, 0, proc.stderr.decode(errors='replace')[:2000])
        self.assertIn(b'539 ficticios', proc.stdout)

    def simular(self, falhas):
        self.chamadas, self.esperas = [], []
        def post(acao, dados):
            self.chamadas.append((acao, dados.copy()))
            if falhas:
                exc = falhas.pop(0)
                if isinstance(exc, int):
                    raise HTTPError('https://teste.invalid', exc, '', {}, None)
                raise exc
            return {'ok': True}
        confirmar_com_limite(post, dict(id='simulado', etapa='aplicar', prova='a'*64, ok=True), self.esperas.append)

    def test_erros_permanentes(self):
        for status in (301,302,307,308,400,401,403,409,413):
            with self.assertRaisesRegex(ConfirmacaoSuspensa, str(status)):
                self.simular([status])
            self.assertEqual((len(self.chamadas), self.esperas), (1, []))

    def test_transitorios_repetem_so_o_recibo(self):
        self.simular([503, TimeoutError(), ConnectionResetError()])
        self.assertEqual(self.esperas, [5,10,20])
        self.assertEqual(self.chamadas, [self.chamadas[0]]*4)
        self.assertEqual(self.chamadas[0][0], 'confirmar')
        with self.assertRaisesRegex(ConfirmacaoSuspensa, 'tentativa 4'):
            self.simular([504]*5)
        self.assertEqual(len(self.chamadas), 4)

    @unittest.skipUnless(os.name == 'nt', 'DPAPI do servico Windows')
    def test_reinicio_sem_retirar_nem_reenviar_partes_confirmadas(self):
        plano = '["' + 'x'*1600000 + '"]'
        r = dict(id='sintetico', etapa='preparar', ok=True, plano=plano)
        with TemporaryDirectory() as d:
            arquivo = Path(d)/'pendente.dpapi'
            confirmado = []
            def post(acao, msg):
                self.assertEqual(acao, 'confirmar')
                if msg.get('indice') == 1 and not confirmado.count(1):
                    confirmado.append(1)
                    raise SystemExit('simula queda antes do ACK')
                confirmado.append(msg.get('indice','final'))
                return dict(ok=True, indice=msg.get('indice'))
            with self.assertRaises(SystemExit):
                entregar_recibo(post, arquivo, r)
            self.assertNotIn(b'x'*64, arquivo.read_bytes())
            entregar_recibo(post, arquivo)
            self.assertEqual(confirmado.count(0), 1)
            self.assertEqual(confirmado.count(1), 2)
            self.assertEqual(confirmado[-1], 'final')
            self.assertFalse(arquivo.exists())
