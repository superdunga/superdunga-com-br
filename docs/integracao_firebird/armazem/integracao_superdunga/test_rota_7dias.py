"""Contrato HTTP local. Copia somente a rota e o mapa, sem conexao.php ou receptores."""
import hashlib
import base64
import json
import os
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
from urllib.request import Request, urlopen
from urllib.error import HTTPError
import completa_7dias as j


def par_teste(temp):
    exe = shutil.which('openssl') or 'C:/xampp/apache/bin/openssl.exe'
    pem = Path(temp)/'teste.pem'
    subprocess.run([exe,'genrsa','-out',str(pem),'2048'],check=True,stderr=subprocess.DEVNULL)
    publica = subprocess.check_output([exe,'rsa','-in',str(pem),'-pubout'],stderr=subprocess.DEVNULL)
    def sign(body):
        return base64.b64encode(subprocess.check_output([exe,'dgst','-sha256','-sign',str(pem)],input=body)).decode()
    return publica.decode(), sign


class RotaLocal(unittest.TestCase):
    def test_contrato(self):
        origem = j.BASE.parents[3] / 'modulos/tesouraria'
        with tempfile.TemporaryDirectory() as local, tempfile.TemporaryDirectory() as keys:
            publica,chave=par_teste(keys)
            emp = Path(keys)/'emp'
            emp.mkdir()
            outra,assinar=par_teste(emp)
            (Path(local)/'janela7-emporio-publica.pem').write_text(outra)
            for nome in ('janela7.json','receber_janela7.php'):
                shutil.copyfile(origem/nome, Path(local)/nome)
            with socket.socket() as sock:
                sock.bind(('127.0.0.1',0))
                addr = '127.0.0.1:%d' % sock.getsockname()[1]
            php = shutil.which('php') or 'C:/xampp/php/php.exe'
            proc = subprocess.Popen([php,'-S',addr],cwd=local,env=dict(os.environ,SD_J7_PUBLIC=publica),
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
                    sign = key(body)
                    try:
                        with urlopen(Request('http://'+addr+'/receber_janela7.php',body,
                                   {'X-SD-J7':sign,'Content-Type':'application/json'}),timeout=3) as r:
                            self.assertEqual(json.load(r)['status'],'ok')
                            return r.status
                    except HTTPError as e:
                        e.close()
                        return e.code
                self.assertEqual(status(),200)
                anterior = {k:v for k,v in mapa.items() if k!='cr003'}
                legado = hashlib.sha256(j.serializar(anterior)).hexdigest()
                self.assertEqual(status(mapa=legado),200)
                self.assertIn(status(mapa=legado,acao='dados',tabela='cr003',
                                     leitura=int(time.time()),dados=[{'EMPRESA':1}],total=1), (409,422))
                for origem,destino in ((1,4),(6,5)):
                    self.assertEqual(status(assinar,empresa=destino,origem=origem),200)
                    self.assertEqual(status(empresa=destino,origem=origem),403)
                    self.assertEqual(status(assinar,empresa=destino,origem=7-origem),409)
                    self.assertEqual(status(assinar,empresa=destino,origem=origem,acao='dados',
                        tabela='est007',leitura=int(time.time()),dados=[{'EMPRESA':origem}],total=1),422)
                self.assertEqual(status(assinar),403)
                self.assertEqual(status(key=lambda _:chave(b'invalida')),403)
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
