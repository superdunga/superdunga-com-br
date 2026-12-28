"""Standalone deployment; never invoke the worker or its HTTP transport."""
import ctypes
import json
import os
import secrets
import sys
import zipfile
from pathlib import Path
from contextlib import ExitStack, closing

PRINCIPAL = 'SuperDungaIVBCadastrosE1Principal'
AUX = 'SuperDungaIVBCadastrosE1Aux'
MAPA = '39c021bd1daff53ccdd61b1b1dacf036f8c6fe9fdd6b78e4df8521badf368a99'


def copiar(root):
    arquivos = ['gravar_cadastros_producao_ivb.py','agente_cadastros_periodico.py']
    with zipfile.ZipFile(sys.argv[0]) as z:
        novos = {n:z.read(n) for n in arquivos}
    antigos = {n:(root/n).read_bytes() for n in arquivos}
    if novos == antigos:
        print('Arquivos ja instalados.')
        return
    backup = root/('backup-conf-'+secrets.token_hex(8))
    backup.mkdir()
    print('Backup:',backup)
    for n in arquivos:
        (backup/n).write_bytes(antigos[n])
        (backup/(n+'.novo')).write_bytes(novos[n])
    try:
        for n in arquivos:
            os.replace(backup/(n+'.novo'), root/n)
            if (root/n).read_bytes()!=novos[n]:
                raise RuntimeError('Falha na verificacao em disco.')
    except BaseException:
        for n in arquivos:
            (root/n).write_bytes(antigos[n])
        raise
    print('OK em disco:',root,'| sem reiniciar o servico')


def instalar_principal(fdb, root, mapa, bancos, produtos, comparar):
    from agente_cadastros_periodico import dpapi, validar_marcacao
    from gravar_cadastros_producao_ivb import identidade, contratos, nome
    from plano_cadastros_manual_ivb import PARAMETROS, empacotar
    from validar_15_e1 import ler
    from montar_carga_ivb import registro
    pasta = Path(os.environ['ProgramData'])/(PRINCIPAL+'-Secrets')
    arq = pasta/'conferencia-v1.dpapi'
    if not (pasta/'leitura.dpapi').is_file() or (pasta/'leitura.dpapi').parent.resolve()!=pasta:
        raise SystemExit('Pasta protegida do servico nao confirmada.')
    contrato = contratos(mapa, PARAMETROS)
    spec = next(s for s in mapa['cadastros'] if s['tabela']=='EST004')
    senha = sys.stdin.readline().strip()
    if not senha:
        raise SystemExit('Entrada administrativa ausente.')
    with ExitStack() as stack:
        admins = {}
        for lado,dsn,banco in bancos:
            con = stack.enter_context(closing(fdb.connect(dsn=dsn,user='SYSDBA',password=senha,charset='UTF8')))
            cur = con.cursor()
            if identidade(cur,lado,dsn.split(':',1)[1])!=banco:
                raise SystemExit('Banco inesperado: '+lado)
            for t,(_,cols) in contrato.items():
                cur.execute(f'SELECT {", ".join(cols)} FROM {nome(t)} WHERE EMPRESA=1 AND 1=0').fetchall()
            con.rollback()
            admins[lado]=con
        if not arq.exists():
            dados = {}
            for lado,dsn,banco in bancos:
                dados[lado]=dict(USUARIO='SD_IVB_CONF_E1_'+lado[0].upper(),SENHA=secrets.token_hex(14),
                                 DSN=dsn,CAMINHO=dsn.split(':',1)[1],IDENTIDADE=banco)
                cur=admins[lado].cursor()
                cur.execute("SELECT SEC$USER_NAME FROM SEC$USERS WHERE SEC$USER_NAME=?",(dados[lado]['USUARIO'],))
                if cur.fetchall():
                    raise SystemExit('Conta preexistente. Nao substituida.')
                cur.execute("SELECT RDB$RELATION_NAME FROM RDB$RELATIONS WHERE RDB$RELATION_NAME STARTING WITH 'SD_IVB_CONF_E1_'")
                if cur.fetchall():
                    raise SystemExit('Views preexistentes. Nao substituidas.')
                admins[lado].rollback()
            with arq.open('xb') as out:
                out.write(dpapi(json.dumps(dados).encode(),True,maquina=True))
        dados=json.loads(dpapi(arq.read_bytes(),False))
        for lado,dsn,banco in bancos:
            conf=dados[lado]
            user='SD_IVB_CONF_E1_'+lado[0].upper()
            if (conf['DSN'],conf['USUARIO'],conf['IDENTIDADE'])!=(dsn,user,banco):
                raise SystemExit('Configuracao fora do escopo.')
            con=admins[lado]
            cur=con.cursor()
            cur.execute('SELECT SEC$USER_NAME FROM SEC$USERS WHERE SEC$USER_NAME=?',(user,))
            if not cur.fetchall():
                try:
                    con.execute_immediate("CREATE USER "+user+" PASSWORD '"+conf['SENHA']+"'")
                except Exception:
                    con.rollback()
                    raise SystemExit('Falha ao criar leitor '+lado) from None
                for t,(_,cols) in contrato.items():
                    v='SD_IVB_CONF_E1_'+t
                    con.execute_immediate(f'CREATE VIEW {v} AS SELECT {", ".join(cols)} FROM {t} WHERE EMPRESA=1')
                    con.execute_immediate(f'GRANT SELECT ON {v} TO USER {user}')
                con.commit()
            else:
                con.rollback()
    cfg=dict.fromkeys(PARAMETROS.values(),'S')
    cfg.update(EmpOrigem=1, EmpDestino=1)
    env=dados['principal'].__getitem__
    validar_marcacao(fdb,env,pasta,'teste',None,mapa,cfg,contrato,1)
    with ExitStack() as stack:
        curs=[]
        for lado,dsn,banco in bancos:
            conf=dados[lado]
            con=stack.enter_context(closing(fdb.connect(dsn=dsn,user=conf['USUARIO'],password=conf['SENHA'],charset='UTF8')))
            con.begin(tpb=bytes((fdb.isc_tpb_version3,fdb.isc_tpb_read,fdb.isc_tpb_concurrency,fdb.isc_tpb_nowait)))
            stack.callback(con.rollback)
            cur=con.cursor()
            cur.execute('SELECT CURRENT_USER, MON$READ_ONLY FROM MON$TRANSACTIONS WHERE MON$TRANSACTION_ID=CURRENT_TRANSACTION')
            u,ro=cur.fetchone()
            if u.strip()!=conf['USUARIO'] or ro!=1 or identidade(cur,lado,conf['CAMINHO'])!=banco:
                raise SystemExit('Falha no teste de leitura.')
            print(lado,u.strip(),'somente leitura OK')
            curs.append(cur)
        fonte='SD_IVB_CONF_E1_EST004'
        rc=comparar(*curs,spec,produtos,fonte)
        if rc==2:
            raise SystemExit('Faltam produtos.')
        plano=[]
        for codigo in produtos:
            row,=ler(curs[0],spec['colunas_destino'],codigo,fonte)
            campos=registro(spec,row,{'EMPRESA':1})['campos']
            chave={k:campos.pop(k) for k in spec['chave']}
            plano.append(dict(tabela='EST004',chave=chave,acao='upsert',
                              campos={k:empacotar(v) for k,v in campos.items()},
                              regstamp_origem=row['REGSTAMP'].isoformat(sep=' ')))
    from gravar_cadastros_producao_ivb import DivergenciaCadastro
    import tempfile
    with tempfile.TemporaryDirectory() as temp:
        try:
            validar_marcacao(fdb,env,Path(temp),'teste',plano,mapa,cfg,contrato,1)
        except DivergenciaCadastro:
            eventos=[json.loads(s) for s in (Path(temp)/'divergencias-E1.jsonl').read_text(encoding='utf8').splitlines()]
            if len(eventos)!=15 or {e['chave']['CODPRODUTO'] for e in eventos if e['campo']=='NCM'}!=set(produtos):
                raise SystemExit('Divergencias diferentes das previstas. Instalacao interrompida.')
            print('OK | 15 divergencias NCM bloquearam a marcacao simulada')
        else:
            if rc:
                raise SystemExit('Resultado inconsistente.')
            print('OK | 3825 campos iguais')
    copiar(root)
    return 0


def main():
    from hashlib import sha256
    host=os.environ.get('COMPUTERNAME','').upper()
    if host not in ('SRVARM','CAIXA02') or not ctypes.windll.shell32.IsUserAnAdmin():
        raise SystemExit('Requer administrador no SRVARM ou CAIXA02.')
    root=Path(os.environ['ProgramFiles'])/(PRINCIPAL if host=='SRVARM' else AUX)
    if sha256((root/'ivb_mapa_campos.json').read_bytes()).hexdigest()!=MAPA:
        raise SystemExit('Mapa nao reconhecido.')
    sys.path[:0]=[sys.argv[0],str(root)]
    import agente_cadastros_periodico
    if host=='CAIXA02':
        copiar(root)
        return
    import validar_15_e1
    sys.argv[1:]=['--instalar-e1']
    sys.exit(validar_15_e1.main())


if __name__=='__main__':
    main()
