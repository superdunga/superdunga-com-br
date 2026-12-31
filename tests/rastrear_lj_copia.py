"""Observador temporário do LJ em SRVARM. Não inicia baixas nem altera o banco."""
import ast
import os
import re
import secrets
import threading
from pathlib import Path

import fdb
import fdb.services


BANCO = Path(r'C:\Adm_EmporioDunga\Data\ESTOQUE - Copia (3).FDB')
EXE = Path(r'C:\LJ_TESTE\Controle de Estoque.exe')
PADRAO = (str(BANCO).upper().replace('\\', r'\\').replace('_', '[_]')
          .replace('-', r'\-').replace('(', r'\(').replace(')', r'\)'))
CONFIG = 'database = "' + PADRAO + '"\n' + """{
    enabled = true
    log_statement_start = true
    log_procedure_start = true
    log_transactions = true
    log_errors = true
    max_sql_length = 1200
    max_arg_count = 0
}"""


def verificar(ok, mensagem):
    if not ok:
        raise RuntimeError(mensagem)


def credencial():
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


def conexoes(c, mostrar=False):
    c.execute('SELECT MON$DATABASE_NAME FROM MON$DATABASE')
    verificar(Path(c.fetchone()[0]).resolve() == BANCO, 'Banco divergente')
    c.execute("""SELECT MON$ATTACHMENT_ID, MON$REMOTE_PID, MON$REMOTE_PROCESS,
        MON$REMOTE_PROTOCOL, MON$REMOTE_ADDRESS
        FROM MON$ATTACHMENTS WHERE MON$SYSTEM_FLAG=0 AND MON$ATTACHMENT_ID<>CURRENT_CONNECTION""")
    linhas = c.fetchall()
    if mostrar:
        print('Copia:', BANCO, '| conexoes externas:', len(linhas), flush=True)
        for a,p,exe,proto,_ in linhas:
            print('ATT', a, '| PID', p, '|', proto, '|', exe or 'sem caminho', flush=True)
    # O agente pode estar na mesma cópia. Não atribuir suas operações ao LJ.
    teste = [(a,p) for a,p,exe,proto,addr in linhas
             if p and exe and Path(exe.strip()) == EXE
             and ((proto or '').strip().upper() == 'XNET'
                  or (addr or '').split('/')[0] in ('127.0.0.1', '::1'))]
    verificar(teste, 'Nenhuma conexão identificada de ' + str(EXE) + ' na cópia (3).')
    verificar(len({p for _,p in teste}) == 1, 'Mais de um PID de LJ_TESTE na cópia.')
    return teste[0][1], {a for a,_ in teste}


def classificar(evento, ids):
    att = re.search(r'\bATT_(\d+)\b', evento)
    if not att or int(att[1]) not in ids:
        return
    tra = re.search(r'\bTRA_(\d+)\b', evento)
    operacao = evento.splitlines()[0].split()[-1]
    if operacao == 'EXECUTE_PROCEDURE_START':
        achou = re.search(r'\b(ST_QTCRLANC|ST_MOVBANCARIO)\b', evento)
    elif operacao == 'EXECUTE_STATEMENT_START':
        achou = re.search(r'\b(?:INSERT\s+INTO|UPDATE\s+OR\s+INSERT\s+INTO|MERGE\s+INTO)\s+"?(?:CR003|BNC001)\b'
                          r'|\bMAX\s*\(\s*(?:\w+\.)?(?:QTCRCONTADOR|MOVCONTADOR)\b'
                          r'|\b(?:ST_QTCRLANC|ST_MOVBANCARIO)\b'
                          r'|\bFROM\s+"?CR001\b', evento)
    elif operacao.startswith(('COMMIT_', 'ROLLBACK_')) or 'ERROR' in operacao:
        achou = None
    else:
        return
    if achou or operacao.startswith(('COMMIT_', 'ROLLBACK_')) or 'ERROR' in operacao:
        return (att[1], tra[1] if tra else '-', operacao, achou[0] if achou else '-')


def observar(con, senha, pid, ids):
    prova = 'SD_PROVA_' + secrets.token_hex(8).upper()
    pronto, falha = threading.Event(), threading.Event()
    controle = fdb.services.connect(host='localhost/3050', user='SYSDBA', password=senha)
    leitor = fdb.services.connect(host='localhost/3050', user='SYSDBA', password=senha)
    eventos = []

    def registrar(bloco):
        if not bloco:
            return
        info = classificar('\n'.join(bloco), ids)
        if info:
            eventos.append(info)
            if info[3] != '-' or 'ERROR' in info[2]:
                print(bloco[0][:19], *info, flush=True)

    def ler():
        bloco = []
        try:
            # O iterador do fdb aguarda um bloco cheio em sessões de Trace.
            while True:
                linha = leitor._Q(fdb.ibase.isc_info_svc_line, leitor.QUERY_TYPE_PLAIN_STRING)
                if not linha:
                    break
                linha = linha.upper()
                if re.match(r'^\d{4}-\d\d-\d\d[T ]\d\d:', linha):
                    registrar(bloco)
                    bloco = []
                if linha.strip() == 'SELECT 1 AS '+prova+' FROM RDB$DATABASE':
                    pronto.set()
                if linha.strip():
                    bloco.append(linha)
            registrar(bloco)
        except Exception:
            falha.set()

    sessao = None
    t = threading.Thread(target=ler, daemon=True)
    try:
        sessao = leitor.trace_start(CONFIG, name='SD_LJ_'+secrets.token_hex(6))
        t.start()
        c = con.cursor()
        c.execute('SELECT 1 AS '+prova+' FROM RDB$DATABASE')
        c.fetchall()
        con.rollback()
        verificar(pronto.wait(12) and t.is_alive(), 'Trace não registrou a prova. Não operar o LJ.')
        print('TRACE ATIVO | PID',pid,'| conexoes',sorted(ids),'| copia (3) | limite 5 minutos',flush=True)
        for _ in range(60):
            if falha.wait(5) or not t.is_alive():
                raise RuntimeError('Trace interrompido')
            con.begin(tpb=TPB)
            verificar(conexoes(con.cursor()) == (pid,ids), 'Conexões mudaram. Revalidar.')
            con.rollback()
    finally:
        try:
            if sessao is not None:
                controle.trace_stop(sessao)
                t.join(8)
        finally:
            controle.close()
            if not t.is_alive():
                leitor.close()
            print('Eventos de interesse:', sum(e[3] != '-' for e in eventos))
            for evento in eventos:
                if evento[3] != '-' or any(e[:2]==evento[:2] and e[3]!='-' for e in eventos):
                    print(*evento)


TPB = next(getattr(fdb,n) for n in ('ISOLATION_LEVEL_READ_COMMITTED_RO',
                                    'ISOLATION_LEVEL_READ_COMMITED_RO') if hasattr(fdb,n))


def main():
    verificar(os.environ.get('COMPUTERNAME','').upper() == 'SRVARM', 'Somente SRVARM')
    verificar(BANCO.resolve() == BANCO and BANCO.stat().st_nlink == 1 and
              not BANCO.samefile(BANCO.with_name('ESTOQUE.FDB')), 'Cópia não isolada')
    senha = credencial()
    con = fdb.connect(dsn='localhost/3050:'+str(BANCO), user='SYSDBA', password=senha,
                      charset='WIN1252', no_db_triggers=True)
    try:
        con.begin(tpb=TPB)
        pid,ids = conexoes(con.cursor(), mostrar=True)
        con.rollback()
        con.begin(tpb=TPB)
        print('Banco conferido:',BANCO,'| LJ:',EXE,'| PID:',pid,flush=True)
        observar(con,senha,pid,ids)
    finally:
        if con.main_transaction.active:
            con.rollback()
        con.close()


if __name__ == '__main__':
    main()
