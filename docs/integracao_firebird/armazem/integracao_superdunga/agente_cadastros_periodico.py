"""Independent catalog-only HTTPS worker. Run one per side and company."""
import hashlib
import json
import logging
import os
import time
from contextlib import closing
from pathlib import Path

from agente_producao_ivb import transporte
from gravar_cadastros_producao_ivb import contratos_config, executor_cadastros, identidade, role_cadastro
from plano_cadastros_manual_ivb import preparar, dados_para_agente


def conferir_previa(ops, esperados):
    def chave(t, ks, stamp):
        return t, tuple(sorted((k, str(v).rstrip()) for k, v in ks.items() if k != 'EMPRESA')), stamp
    atuais = sorted(chave(o['tabela'], o['chave'], o['regstamp_origem']) for o in ops)
    if atuais != sorted(chave(*r) for r in esperados):
        raise ValueError('Previa desatualizada; gere outra previa.')


def main():
    import fdb
    env = lambda k: os.environ['IVB_CAD_' + k]
    empresa, lado = int(env('EMPRESA')), env('LADO')
    if empresa < 1 or lado not in ('principal', 'auxiliar'):
        raise ValueError('Empresa ou lado invalido.')
    mapa = json.loads(Path(env('MAPA')).read_text(encoding='utf-8-sig'))
    url = env('URL')
    if not url.endswith('/ivb_cadastros_executor.php'):
        raise ValueError('Use o endpoint exclusivo de cadastros.')
    postar = transporte(url, env('TOKEN'), empresa=empresa, limite=16*1024*1024)
    usuario, caminho, banco_id = env('USUARIO'), env('CAMINHO'), env('IDENTIDADE')
    def conectar(leitura=False):
        return fdb.connect(dsn=env('DSN'), user=env('USUARIO_LEITURA') if leitura else usuario,
                           password=env('SENHA_LEITURA') if leitura else env('SENHA'),
                           role=None if leitura else role_cadastro(lado, empresa), charset='UTF8')
    while True:
        try:
            p = postar('retirar')['pedido']
            if p:
                etapa = p['etapa']
                r = {'id': p['id'], 'etapa': etapa}
                try:
                    if p['empresa'] != empresa or etapa not in (('preparar','marcar') if lado=='principal' else ('aplicar',)):
                        raise ValueError('Pedido fora do escopo.')
                    ctx = p['contexto']
                    cfg = ctx['config']
                    if cfg['IntegraCadastros'] != 'S':
                        raise ValueError('Cadastros desabilitados.')
                    if etapa == 'preparar':
                        if env('USUARIO_LEITURA').upper() in ('SYSDBA','RDB$ADMIN'):
                            raise ValueError('Conta de leitura invalida.')
                        with closing(conectar(True)) as con:
                            with closing(con.cursor()) as cur:
                                if identidade(cur,lado,caminho) != banco_id:
                                    raise ValueError('Identidade da origem divergente.')
                            con.rollback()
                            plano = preparar(con,mapa,cfg,empresa=empresa,somente_pendentes=True,views_e1=empresa == 1)
                        if 'esperados' in ctx:
                            conferir_previa(plano['operacoes'],ctx['esperados'])
                        r['plano'] = dados_para_agente(plano,empresa=empresa).decode()
                        if len(r['plano']) > 6*1024*1024:
                            raise ValueError('Lote excede limite de transporte.')
                    else:
                        b = p['plano'].encode()
                        if hashlib.sha256(b).hexdigest() != p['assinatura']:
                            raise ValueError('Assinatura divergente.')
                        executar = executor_cadastros(conectar,lado,usuario=usuario,caminho=caminho,
                            identidade_esperada=banco_id,contrato=contratos_config(mapa,cfg),empresa=empresa,
                            origem=int(cfg['EmpOrigem']),destino=int(cfg['EmpDestino']))
                        r['prova'] = executar({'empresa':empresa,'lado':lado,'fase':'cadastros',
                            'prova_auxiliar':p['assinatura'] if lado=='principal' else None},b)
                    r['ok'] = True
                except Exception as exc:
                    r = {'id':p['id'],'etapa':etapa,'ok':False,'erro':type(exc).__name__}
                    if isinstance(exc, ValueError) and str(exc).startswith('Previa desatualizada'):
                        r['erro'] = 'Previa desatualizada'
                # A lost response must never repeat a Firebird write.
                while True:
                    try:
                        postar('confirmar',r)
                        break
                    except Exception as exc:
                        logging.warning('Recibo pendente %s: %s',p['id'],type(exc).__name__)
                        time.sleep(15)
        except Exception as exc:
            logging.warning('Canal de cadastros: %s',type(exc).__name__)
        time.sleep(15)


if __name__ == '__main__':
    main()
