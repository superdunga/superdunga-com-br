"""Contrato HTTP local. Copia somente a rota e o mapa, sem conexao.php ou receptores."""
import hashlib
import hmac
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from urllib.request import Request, urlopen
from urllib.error import HTTPError
import completa_7dias as j


class RotaLocal(unittest.TestCase):
    def test_contrato(self):
        origem = j.BASE.parents[3] / 'modulos/tesouraria'
        chave = secrets.token_hex(32)
        with tempfile.TemporaryDirectory() as local:
            for nome in ('janela7.json','receber_janela7.php'):
                shutil.copyfile(origem/nome, Path(local)/nome)
            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0))
                addr = '127.0.0.1:%d' % sock.getsockname()[1]
            php = shutil.which('php') or 'C:/xampp/php/php.exe'
            proc = subprocess.Popen([php,'-S',addr],cwd=local,env=dict(os.environ,SD_ARMAZEM_J7=chave),
                                    stderr=subprocess.DEVNULL)
            try:
                for _ in range(50):
                    try:
                        with socket.create_connection(('127.0.0.1',int(addr.split(':')[1])),timeout=.1):
                            break
                    except OSError:
                        time.sleep(.05)
                mapa = json.loads((origem/'janela7.json').read_text())
                inicio,fim = j.janela(j.datetime.now(j.BR).date())
                def status(key=chave,**overrides):
                    req = dict(empresa=1,inicio=inicio,fim=fim,ts=int(time.time()),acao='validar',
                               mapa=hashlib.sha256(j.serializar(mapa)).hexdigest())
                    req.update(overrides)
                    body = j.serializar(req)
                    sign = hmac.new(key.encode(),body,'sha256').hexdigest()
                    try:
                        with urlopen(Request('http://'+addr+'/receber_janela7.php',body,
                                   {'X-SD-J7':sign,'Content-Type':'application/json'}),timeout=3) as r:
                            self.assertEqual(json.load(r)['status'],'ok')
                            return r.status
                    except HTTPError as e:
                        e.close()
                        return e.code
                self.assertEqual(status(),200)
                self.assertEqual(status(key='invalida'),403)
                self.assertEqual(status(empresa=2),409)
                self.assertEqual(status(inicio='2000-01-01'),409)
                self.assertEqual(status(mapa='outro'),409)
                self.assertEqual(status(acao='ativos',tabela='cr001',leitura=int(time.time()),
                                        dados=[[1],[1]],total=2),422)
            finally:
                proc.terminate()
                proc.wait(timeout=5)


if __name__ == '__main__':
    unittest.main()
