"""SRVARM E1. Sem usuário local e autorização Master, apenas diagnóstico."""
import ast
import os
import sys
import time
from contextlib import closing
from pathlib import Path

import fdb

from agente_quitacao import CanalQuitacao, assinar_windows
from migrar_contadores_e1 import BANCO, diagnosticar, exigir, unico
from quitacao_lj import _gravar_validado, transferir_recebiveis

LIMITE_RETIRADA = time.monotonic()+90


class CanalPrincipal(CanalQuitacao):
    canal = 'quitacao-srvarm-e1-v1'

    def __init__(self):
        self.usuario = 0
        self.agenda = 0
        super().__init__('https://www.superdunga.com.br',
                         assinar=lambda corpo: assinar_windows(corpo, producao=True))

    def solicitar(self, acao, **campos):
        exigir(acao == 'status' or (self.usuario > 0 and self.agenda > 0), 'Ação financeira bloqueada')
        return super().solicitar(acao, escopo='CONFIGURADAS', versao='1.2.0',
                                 usuario_lj=self.usuario, agenda=self.agenda, **campos)

    def status(self, estado):
        self.agenda = 0
        resposta = self.solicitar('status', estado=estado)
        exigir(resposta.get('modo') in ('PREVIA','PAUSADA','INDIVIDUAL','REAL') and resposta.get('pendentes') == [],
               'Resposta incompatível com a prévia')
        if resposta['modo'] in ('INDIVIDUAL','REAL'):
            exigir(estado=='PRONTO' and self.usuario>0 and type(resposta.get('agenda')) is int
                   and resposta['agenda']>0,'Ativação inválida')
            self.agenda=resposta['agenda']
        self.transferencias = resposta['modo']=='REAL' and resposta.get('transferencias') is True
        return resposta['modo']

    def executar(self, con):
        modo=self.status('PRONTO')
        if not self.agenda:
            print('SRVARM E1 | SD_QUIT_RECIBOS OK |',modo,'| ZERO ORDENS')
            return
        def gravar_e1(conexao, caminho, item, usuario):
            exigir(caminho==BANCO and usuario==self.usuario and self.agenda>0,'Destino inválido')
            return _gravar_validado(conexao,caminho,item,usuario,principal=True)
        try:
            resultados=self._processar(con,BANCO,self.usuario,True,gravar_e1,LIMITE_RETIRADA)
            print('SRVARM E1 |',modo,'| operações:',len(resultados))
            if self.transferencias and time.monotonic()<LIMITE_RETIRADA:
                ordens=self.solicitar('transferencias')['ordens']
                for grupo in ordens:
                    try:
                        transferir_recebiveis(con,BANCO,grupo,self.usuario)
                    except (ValueError, fdb.DatabaseError) as erro:
                        print('Revisar extrato',grupo['extrato']['id'],type(erro).__name__)
                        if con.main_transaction.active:
                            raise
        finally:
            self.agenda=0


def credencial():
    # Ler o literal já provisionado, sem executar a API nem replicar a senha.
    for pasta in (r'C:\xampp\htdocs', r'C:\htdocs', r'C:\integracao_superdunga'):
        api = Path(pasta) / 'firebird_teste.py'
        if not api.is_file():
            continue
        for fn in ast.parse(api.read_text(encoding='utf-8-sig')).body:
            if isinstance(fn, ast.FunctionDef) and fn.name == 'conectar':
                for s in fn.body:
                    if (isinstance(s, ast.Assign) and getattr(s.targets[0], 'id', '') == 'senha'
                            and isinstance(s.value, ast.Constant) and isinstance(s.value.value, str)):
                        return s.value.value
    raise RuntimeError('Configuração local ausente')


CRIACAO = '2024-03-04 17:56:15.1430 GMT'


def conferir(con, banco, instalar=False, usuario=0):
    exigir(not con.main_transaction.active, 'Conexão exclusiva do agente exigida')
    try:
        con.begin(tpb=fdb.ISOLATION_LEVEL_READ_COMMITED_RO)
        c = con.cursor()
        nome, modo, versao, criacao = unico(c, """SELECT MON$DATABASE_NAME,MON$SHUTDOWN_MODE,
            RDB$GET_CONTEXT('SYSTEM','ENGINE_VERSION'),CAST(MON$CREATION_DATE AS VARCHAR(64))
            FROM MON$DATABASE""")
        exigir(Path(nome).resolve() == banco and modo == 0 and versao.startswith('4.')
               and criacao == CRIACAO, 'Identidade ou modo inválido')
        estados = diagnosticar(c)
        if usuario:
            unico(c,"SELECT CODUSER FROM ZCONFIG005 WHERE EMPRESA=1 AND CODUSER=? AND DESATIVADO='0'",(usuario,))
        exigir(all(v[1] is not None for v in estados.values()),'Contadores ausentes')
        existe, = unico(c, "SELECT COUNT(*) FROM RDB$RELATIONS WHERE RDB$RELATION_NAME='SD_QUIT_RECIBOS'")
        if not existe:
            exigir(instalar, 'Recibos ausentes')
            con.rollback()
            tpb = fdb.TPB()
            tpb.lock_resolution = fdb.isc_tpb_nowait
            con.begin(tpb=tpb)
            # Apenas CREATE TABLE fixo; nunca corrigir ou substituir estrutura preexistente.
            nome_sql = 'quitacao_recibos_lab.sql'
            if hasattr(__loader__, 'archive'):
                from zipfile import ZipFile
                with ZipFile(__loader__.archive) as pacote:
                    sql = pacote.read(nome_sql).decode('utf8')
            else:
                sql = Path(__file__).with_name(nome_sql).read_text(encoding='utf8')
            con.execute_immediate(sql)
            con.commit()
            return conferir(con,banco,usuario=usuario)
        c.execute("""SELECT TRIM(r.RDB$FIELD_NAME),f.RDB$FIELD_TYPE,
            COALESCE(r.RDB$NULL_FLAG,0),f.RDB$CHARACTER_LENGTH
            FROM RDB$RELATION_FIELDS r JOIN RDB$FIELDS f ON f.RDB$FIELD_NAME=r.RDB$FIELD_SOURCE
            WHERE r.RDB$RELATION_NAME='SD_QUIT_RECIBOS' ORDER BY r.RDB$FIELD_POSITION""")
        exigir(c.fetchall()==[('EMPRESA',8,1,None),('ORDEM',16,1,None),('RECIBO',14,1,32),
                              ('CRCONTADOR',16,1,None),('CRIADO',35,1,None),('ENTREGUE',35,0,None)],
               'Colunas de recibos divergentes')
        c.execute("""SELECT TRIM(r.RDB$CONSTRAINT_TYPE),TRIM(s.RDB$FIELD_NAME)
            FROM RDB$RELATION_CONSTRAINTS r JOIN RDB$INDEX_SEGMENTS s ON s.RDB$INDEX_NAME=r.RDB$INDEX_NAME
            WHERE r.RDB$RELATION_NAME='SD_QUIT_RECIBOS' ORDER BY 1,s.RDB$FIELD_POSITION""")
        exigir(c.fetchall()==[('PRIMARY KEY','EMPRESA'),('PRIMARY KEY','ORDEM'),('UNIQUE','RECIBO')],
               'Chaves de recibos divergentes')
    finally:
        if con.main_transaction.active:
            con.rollback()


def instalar_agenda():
    import shutil
    import subprocess
    from zipfile import ZipFile
    origem = Path(sys.argv[0]).resolve()
    local = Path(os.environ['LOCALAPPDATA'])
    exigir(Path(sys.executable).resolve()==local/'Programs/Python/Python314/python.exe','Python inesperado')
    destino = local/'SuperDunga-Quitacao-E1/agente.pyz'
    destino.parent.mkdir(exist_ok=True)
    exigir(destino.resolve()==destino,'Destino redirecionado')
    if not destino.exists():
        with origem.open('rb') as entrada, destino.open('xb') as saida:
            shutil.copyfileobj(entrada,saida)
    if destino.read_bytes()!=origem.read_bytes():
        import hashlib
        exigir(hashlib.sha256(destino.read_bytes()).hexdigest() in (
               '749018afef2dfd17228f130e1668405dadb5340c340f2bd25f937b488f4b7850',
               'c6108e7a63a037719b54390c47c34366a69d13c46fe54048e6fec2ac097b31b1',
               '7f1cf3feeb2504dd17fce8cd44b7f4e7555d2c16dfe5829646afd9f0313298dd'),
               'Versão instalada desconhecida')
        temporario=destino.with_suffix('.novo')
        with temporario.open('xb') as saida:
            saida.write(origem.read_bytes())
        exigir(temporario.read_bytes()==origem.read_bytes(),'Cópia divergente')
        temporario.replace(destino)
    with ZipFile(origem) as pacote:
        script=pacote.read('instalar_quitacao_e1.ps1').decode('ascii')
    subprocess.run(['powershell.exe','-NoProfile','-NonInteractive','-Command',script], check=True)


def main():
    exigir(os.environ.get('COMPUTERNAME','').upper()=='SRVARM'
           and os.environ.get('USERNAME','').lower()=='armuser03'
           and BANCO.resolve()==BANCO and BANCO.stat().st_nlink==1,'Servidor ou usuário inesperado')
    exigir(sys.argv[1:] in ([],['--instalar']),'Opção inválida')
    canal = CanalPrincipal()
    instalar=len(sys.argv)>1
    with closing(fdb.connect(dsn='localhost/3050:'+str(BANCO),user='SYSDBA',
                             password=credencial(),charset='WIN1252',no_db_triggers=True)) as con:
        try:
            arquivo=Path(os.environ['LOCALAPPDATA'])/'SuperDunga-Quitacao-E1/usuario_lj.txt'
            if not instalar and arquivo.exists():
                codigo=arquivo.read_text(encoding='utf-8-sig').strip()
                exigir(codigo.isascii() and codigo.isdecimal() and 0<int(codigo)<=2147483647,'Usuário inválido')
                canal.usuario=int(codigo)
            conferir(con,BANCO,instalar,canal.usuario)
        except Exception:
            if not instalar:
                canal.usuario=0
                canal.status('FALHA_BANCO')
            raise
        if not instalar:
            canal.executar(con)
            return
    if len(sys.argv)>1:
        print('SRVARM E1 | SD_QUIT_RECIBOS OK | ZERO ORDENS')
        instalar_agenda()
        return


if __name__ == '__main__':
    main()
