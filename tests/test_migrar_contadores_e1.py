"""Teste offline. SD_ARM_COPIA deve apontar para uma cópia inativa."""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

import fdb

sys.path.insert(0, str(Path(__file__).resolve().parents[1] /
                       'docs/integracao_firebird/armazem/integracao_superdunga'))
from migrar_contadores_e1 import executar, CONTADORES
from quitacao_lj import proximo, unico


class Migracao(unittest.TestCase):
    def test_ciclo(self):
        cliente = Path(os.environ['SD_FBCLIENT']).resolve(strict=True)
        with tempfile.TemporaryDirectory() as pasta:
            banco = Path(pasta).resolve() / 'SD_QUIT_ARM.fdb'
            shutil.copyfile(os.environ['SD_ARM_COPIA'], banco)

            def abrir():
                return fdb.connect(database=str(banco), user='SYSDBA', charset='WIN1252',
                                   no_db_triggers=True, fb_library_name=str(cliente))

            def exclusivo():
                # Exclusivamente o arquivo temporário criado acima, nunca o DSN remoto.
                subprocess.run([str(cliente.with_name('gfix.exe')), '-shut','single',
                                '-force','0','-user','SYSDBA',str(banco)],check=True)

            con = abrir()
            try:
                executar(con,banco,'diagnostico')
                with self.assertRaisesRegex(ValueError,'single-user'):
                    executar(con,banco,'instalar')
            finally:
                con.close()
            exclusivo()
            con = abrir()
            try:
                executar(con,banco,'instalar')
                with self.assertRaisesRegex(ValueError,'Já instalado'):
                    executar(con,banco,'instalar')
                executar(con,banco,'reverter')
                executar(con,banco,'instalar')
                c = con.cursor()
                for tabela,(campo,proc,seq) in CONTADORES.items():
                    maior, = unico(c,f'SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA=1')
                    self.assertEqual(unico(c,f'EXECUTE PROCEDURE {proc}(2)'),
                                     unico(c,f'SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA=2'))
                    self.assertEqual(proximo(c,tabela),maior+1)
                    con.rollback()
                    self.assertEqual(proximo(c,tabela),maior+2)
                    con.rollback()
                with self.assertRaisesRegex(ValueError,'Reserva já utilizada'):
                    executar(con,banco,'reverter')
                executar(con,banco,'diagnostico')
            finally:
                con.close()


if __name__ == '__main__':
    unittest.main()
