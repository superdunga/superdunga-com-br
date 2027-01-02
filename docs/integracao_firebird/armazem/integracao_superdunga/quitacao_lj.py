"""Gravação individual LJ. Sem conexão implícita ou execução ao importar."""
from datetime import date, datetime
from decimal import Decimal
from pathlib import Path
import fdb


def exigir(condicao, motivo):
    if not condicao:
        raise ValueError(motivo)


def unico(c, sql, params=()):
    c.execute(sql, params)
    linha = c.fetchone()
    exigir(linha is not None and c.fetchone() is None, "Registro ausente ou ambíguo")
    return linha


def moeda(valor):
    numero = Decimal(str(valor))
    exigir(numero.is_finite() and numero == numero.quantize(Decimal('0.01')), "Valor inválido")
    return numero


CONTADORES = {
    'CR003': ('QTCRCONTADOR', 'ST_QTCRLANC', 'SD_QUIT_E1_QTCR'),
    'BNC001': ('MOVCONTADOR', 'ST_MOVBANCARIO', 'SD_QUIT_E1_MOV'),
}


def proximo(c, tabela):
    campo, proc, sequencia = CONTADORES[tabela]
    # Sem a reserva compartilhada do laboratório, não usar o antigo MAX+1.
    unico(c, """SELECT DISTINCT 1 FROM RDB$DEPENDENCIES
        WHERE RDB$DEPENDENT_TYPE=5 AND RDB$DEPENDENT_NAME=?
        AND RDB$DEPENDED_ON_TYPE=14 AND RDB$DEPENDED_ON_NAME=?""", (proc, sequencia))
    maior, = unico(c, f"SELECT MAX({campo}) FROM {tabela} WHERE EMPRESA=1")
    anterior, = unico(c, f"EXECUTE PROCEDURE {proc}(1)")
    exigir(anterior is not None and maior is not None and 0 < maior <= anterior < 2147483647,
           "Contador compartilhado fora de faixa")
    return anterior + 1


def bloquear_baixa(c, item):
    # Cada consulta usa a PK completa. Não bloquear a faixa de contadores.
    for tabela, chave, campo in (('CR001','CRCONTADOR','CRCONTADOR'),
                                 ('CR003','QTCRCONTADOR','qtcrcontador'),
                                 ('BNC001','MOVCONTADOR','movcontador')):
        unico(c, f"SELECT {chave} FROM {tabela} WHERE EMPRESA=1 AND {chave}=? WITH LOCK",
              (int(item[campo]),))


def mesmo_escopo(parte, ordem):
    return (int(parte['empresa_id']) == 1 and parte['origem'] == ordem['origem']
            and int(parte['CMCONTADOR']) == int(ordem['CMCONTADOR']))


def verificar_credito(c, item, dia, conta):
    cr = int(item['CRCONTADOR'])
    qtd, = unico(c, """SELECT COUNT(*) FROM CR001 r
        JOIN CR003 b ON b.EMPRESA=r.EMPRESA AND b.CRCONTADOR=r.CRCONTADOR
        JOIN BNC001 m ON m.EMPRESA=r.EMPRESA AND m.TIPODOCORIGEM='RECEB'
        WHERE r.EMPRESA=1 AND r.CRCONTADOR=? AND r.STATUS='QT' AND r.VLRRESTANTE=0
        AND r.VLRPAGO=? AND r.VLRPARCELA=r.VLRPAGO AND r.DTPAGTO=?
        AND r.CMCONTADOR=? AND r.CHAVEINTEGRACAO=?
        AND b.QTCRCONTADOR=? AND b.CONTACAIXA=? AND b.DTREC=r.DTPAGTO
        AND b.VLRRECEBIDO=r.VLRPAGO AND COALESCE(b.QTCRESTORNO,0)=0 AND b.BAIXADOAPRAZO='N'
        AND m.MOVCONTADOR=? AND m.NUMDOCORIGEM=? AND m.VALORMOV=r.VLRPAGO
        AND m.CBCONTADOR=b.CONTACAIXA AND m.DTMOV=b.DTREC AND m.TIPOES=3 AND m.TIPOMOV='C'
        AND m.CMCONTADOR=r.CMCONTADOR AND m.HISTMOV=? AND b.OBSBAIXA=m.HISTMOV""",
        (cr, moeda(item['bruto']), dia, int(item['CMCONTADOR']), str(item['recebimento_id']), int(item['qtcrcontador']),
         conta, int(item['movcontador']), str(cr), 'SDQ:'+str(item['id'])))
    exigir(qtd == 1, "Baixa ausente, alterada ou estornada")


def baixar(c, item, dia, conta, usuario, referencia):
    cr = int(item['CRCONTADOR'])
    bruto = moeda(item['bruto'])
    exigir(cr > 0 and int(item['recebimento_id']) > 0 and bruto > 0 and
           moeda(item['taxa']) >= 0 and bruto - moeda(item['taxa']) == moeda(item['liquido']) > 0,
           "Valores inconsistentes")
    cliente, doc = unico(c, """SELECT CLICONTADOR,NUMDOCORIGEM FROM CR001
        WHERE EMPRESA=1 AND CRCONTADOR=? AND CMCONTADOR=? AND CHAVEINTEGRACAO=?
        AND STATUS='AB' AND DTPAGTO IS NULL AND COALESCE(VLRPAGO,0)=0
        AND VLRRESTANTE=VLRPARCELA AND VLRPARCELA=? AND CAST(DTVENC AS DATE)=?
        AND REGSTAMP=? WITH LOCK""", (cr, int(item['CMCONTADOR']), str(item['recebimento_id']), bruto, dia,
                            datetime.fromisoformat(item['regstamp'])))
    qtd, = unico(c, "SELECT COUNT(*) FROM CR003 WHERE EMPRESA=1 AND CRCONTADOR=?", (cr,))
    exigir(not qtd, "CR003 já existente")
    qtd, = unico(c, """SELECT COUNT(*) FROM BNC001 WHERE EMPRESA=1
        AND TIPODOCORIGEM='RECEB' AND NUMDOCORIGEM=?""", (str(cr),))
    exigir(not qtd, "Recebimento já existente")
    c.execute("""UPDATE CR001 SET STATUS='QT',VLRPAGO=VLRPARCELA,VLRRESTANTE=0,DTPAGTO=?
        WHERE EMPRESA=1 AND CRCONTADOR=? AND STATUS='AB'""", (dia, cr))
    exigir(c.rowcount == 1, "Título modificado")
    qt = proximo(c, 'CR003')
    c.execute("""INSERT INTO CR003 (EMPRESA,QTCRCONTADOR,CRCONTADOR,DTREC,DTBAIXA,VLRRECEBIDO,
        CONTACAIXA,BAIXADOAPRAZO,USERBAIXA,TIPODOC,NUMDOC,OBSBAIXA,JUROS,DESCONTO,EMPDESTINO)
        VALUES (1,?,?,?,CURRENT_TIMESTAMP,?,?,'N',?,'BANCO',?,?,0,0,1)""",
        (qt, cr, dia, bruto, conta, usuario, doc, referencia))
    return qt, cliente, str(cr), bruto


def estornar(c, item, dia, conta, usuario):
    cr, qt, mov = (int(item[k]) for k in ('CRCONTADOR','qtcrcontador','movcontador'))
    bloquear_baixa(c,item)
    verificar_credito(c, item, dia, conta)
    versao = datetime.fromisoformat(item['versao_cr'])
    unico(c, """SELECT CRCONTADOR FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=?
        AND REGSTAMP=? AND CAST(DTVENC AS DATE)=?""", (cr,versao,dia))
    exigir(unico(c,"SELECT QTCRCONTADOR FROM CR003 WHERE EMPRESA=1 AND CRCONTADOR=?",(cr,))[0]==qt,
           "Outra baixa no título")
    exigir(unico(c,"""SELECT MOVCONTADOR FROM BNC001 WHERE EMPRESA=1
        AND TIPODOCORIGEM='RECEB' AND NUMDOCORIGEM=?""",(str(cr),))[0]==mov, "Outro crédito no título")
    unico(c,"""SELECT QTCRCONTADOR FROM CR003 WHERE EMPRESA=1 AND QTCRCONTADOR=?
        AND COALESCE(JUROS,0)=0 AND COALESCE(DESCONTO,0)=0 AND COALESCE(GEROUPONTUACAO,'N')='N'
        AND COALESCE(COMISSAOPAGA,'N')='N' AND COALESCE(CARTAOANTECIPADO,'N')='N'
        AND NOT EXISTS (SELECT 1 FROM REP085 WHERE EMPRESA=1 AND NUMLANCORIGEM=? AND DATA=? AND TIPOMOV='C')""",
        (qt,qt,dia))
    def movimento(numero, hist, tipo, sinal, valor):
        return unico(c,"""SELECT REGSTAMP FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?
            AND HISTMOV=? AND TIPOES=? AND TIPOMOV=? AND VALORMOV=? AND CMCONTADOR=?
            AND CBCONTADOR=? AND DTMOV=? AND COALESCE(PROCESSADO,'N')='N'
            AND CONTRAPARTIDA='N' AND DTPROCESSADO IS NULL WITH LOCK""",(numero,hist,tipo,sinal,valor,int(item['CMCONTADOR']),conta,dia))[0]
    movimento(mov,'SDQ:'+str(item['id']),3,'C',moeda(item['bruto']))
    if item['taxa_id']:
        t=item['despesa']
        partes=item['outras']
        exigir(mesmo_escopo(t,item) and t['id']==item['taxa_id'] and t['conta']==item['containterm'] and int(t['conta'])==conta
               and int(t['tipoes'])==147 and t['data_prevista']==item['data_prevista']
               and moeda(item['taxa'])>0, "Taxa incompatível")
        saldo=moeda(t['valor'])-moeda(item['taxa'])
        exigir(len({p['id'] for p in partes})==len(partes) and saldo==sum(moeda(p['taxa']) for p in partes),
               "Saldo da taxa divergente")
        for p in partes:
            exigir(mesmo_escopo(p,item) and p['taxa_id']==t['id'] and p['id']!=item['id'] and moeda(p['taxa'])>0, "Composição inválida")
            bloquear_baixa(c,p)
            verificar_credito(c,p,dia,conta)
        tm=int(t['movcontador'])
        ref='SDT:'+str(t['id'])
        anterior=movimento(tm,ref,147,'D',moeda(t['valor']))
        if saldo:
            c.execute("""UPDATE BNC001 SET VALORMOV=?,DTALT=CURRENT_TIMESTAMP,USERBNCALT=?
                WHERE EMPRESA=1 AND MOVCONTADOR=?""",(saldo,usuario,tm))
            exigir(movimento(tm,ref,147,'D',saldo)>anterior, "Taxa sem avanço do REGSTAMP")
        else:
            c.execute("DELETE FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?",(tm,))
            exigir(c.rowcount==1,"Taxa não removida")
    else:
        exigir(not item['containterm'] or moeda(item['taxa'])==0,"Falta composição da taxa")
    c.execute("DELETE FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?",(mov,))
    exigir(c.rowcount==1,"Crédito não removido")
    c.execute("DELETE FROM CR003 WHERE EMPRESA=1 AND QTCRCONTADOR=? AND CRCONTADOR=?",(qt,cr))
    exigir(c.rowcount==1,"Baixa não removida")
    c.execute("""UPDATE CR001 SET STATUS='AB',VLRRESTANTE=VLRPARCELA,VLRPAGO=0,DTPAGTO=NULL
        WHERE EMPRESA=1 AND CRCONTADOR=? AND STATUS='QT' AND REGSTAMP=?""",(cr,versao))
    exigir(c.rowcount==1,"Título alterado")
    unico(c,"""SELECT CRCONTADOR FROM CR001 WHERE EMPRESA=1 AND CRCONTADOR=? AND STATUS='AB'
        AND VLRRESTANTE=? AND VLRPAGO=0 AND DTPAGTO IS NULL AND REGSTAMP>?
        AND NOT EXISTS (SELECT 1 FROM CR003 WHERE EMPRESA=1 AND CRCONTADOR=?)
        AND NOT EXISTS (SELECT 1 FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?)""",
        (cr,moeda(item['bruto']),versao,cr,mov))
    return qt,mov


def gravar(con, arquivo, item, usuario):
    """Conexão dedicada à cópia de homologação. Nunca assumir o DSN padrão do LJ."""
    caminho = Path(arquivo).resolve()
    exigir(caminho.name.startswith('SD_QUIT_') and caminho.suffix.lower()=='.fdb'
           and not con.main_transaction.active and usuario > 0, "Ambiente inválido")
    return _gravar_validado(con,caminho,item,usuario)


def _gravar_validado(con, caminho, item, usuario, principal=False):
    exigir(not con.main_transaction.active and usuario > 0, "Conexão ou usuário inválido")
    estorno = item['tipo']=='estorno'
    exigir(int(item['empresa_id']) == 1 and isinstance(item['origem'], str) and item['origem'].strip()
           and int(item['CMCONTADOR']) > 0 and int(item['id']) > 0
           and item['estado'] == ('ESTORNO_ENVIANDO' if estorno else 'ENVIANDO'), "Fora do piloto")
    taxa = item['tipo'] == 'taxa'
    exigir(taxa or estorno or item['tipo'] == 'baixa', "Operação inválida")
    dia = date.fromisoformat(item['data_prevista'])
    conta = int(item['conta'] if taxa else item['conta_credito'])
    referencia = ('SDT:' if taxa else 'SDQ:') + str(item['id'])
    tipo, sinal = (147, 'D') if taxa else (3, 'C')
    tpb = fdb.TPB()
    tpb.isolation_level = (fdb.isc_tpb_read_committed, fdb.isc_tpb_rec_version)
    tpb.lock_resolution = fdb.isc_tpb_nowait
    con.begin(tpb=tpb)
    try:
        c = con.cursor()
        banco, hoje = unico(c, 'SELECT MON$DATABASE_NAME,CURRENT_DATE FROM MON$DATABASE')
        exigir(Path(banco).resolve() == caminho and dia <= hoje, "Banco ou data inválida")
        if principal:
            unico(c,"SELECT CODUSER FROM ZCONFIG005 WHERE EMPRESA=1 AND CODUSER=? AND DESATIVADO='0'",(usuario,))
        unico(c, """SELECT CBCONTADOR FROM BNC002 WHERE EMPRESA=1 AND CBCONTADOR=?
            AND COALESCE(CONTABLOQUEADA,'N')='N' AND COALESCE(BLOQLANCAMENTOS,'N')='N'""", (conta,))
        unico(c, """SELECT ESCONTADOR FROM BNC005 WHERE EMPRESA=1 AND ESCONTADOR=?
            AND TIPOMOV=? AND COALESCE(DESATIVARTIPOMOV,'N')='N'""", (tipo, sinal))
        if estorno:
            recibo=item.get('recibo','')
            exigir(len(recibo)==32 and all(ch in '0123456789abcdef' for ch in recibo),
                   "Comprovante de estorno inválido")
            exigir(not unico(c,"SELECT COUNT(*) FROM SD_QUIT_RECIBOS WHERE EMPRESA=1 AND ORDEM=?",
                              (int(item['id']),))[0],"Estorno já gravado")
            c.execute("""INSERT INTO SD_QUIT_RECIBOS (EMPRESA,ORDEM,RECIBO,CRCONTADOR)
                VALUES (1,?,?,?)""",(int(item['id']),recibo,int(item['CRCONTADOR'])))
            resultado=estornar(c,item,dia,conta,usuario)
            con.commit()
            return resultado
        if not taxa:
            # Não prolongar a disputa pela PK da CR003 com a busca por histórico.
            qtd, = unico(c, "SELECT COUNT(*) FROM BNC001 WHERE EMPRESA=1 AND HISTMOV=?", (referencia,))
            exigir(not qtd, "Referência já gravada")
        if taxa:
            qt, cliente, origem, valor = None, 0, None, moeda(item['valor'])
            partes = item['itens']
            exigir(valor > 0 and int(item['tipoes']) == 147 and len({p['id'] for p in partes}) == len(partes)
                   and sum(moeda(p['taxa']) for p in partes) == valor, "Composição da taxa inválida")
            for p in sorted(partes,key=lambda parte:int(parte['CRCONTADOR'])):
                exigir(mesmo_escopo(p,item) and p['taxa_id'] == item['id'] and p['data_prevista'] == item['data_prevista']
                       and p['containterm'] == item['conta'] and p['estado'] == 'CONFIRMADA'
                       and moeda(p['taxa']) > 0, "Vínculo da taxa inválido")
                bloquear_baixa(c,p)
                verificar_credito(c, p, dia, conta)
            qtd, = unico(c, "SELECT COUNT(*) FROM BNC001 WHERE EMPRESA=1 AND HISTMOV=?", (referencia,))
            exigir(not qtd, "Referência já gravada")
        else:
            exigir(conta == int(item['contabaixa'] if item['containterm'] is None else item['containterm']),
                   "Conta divergente")
            qt, cliente, origem, valor = baixar(c, item, dia, conta, usuario, referencia)
        mov = proximo(c, 'BNC001')
        c.execute("""INSERT INTO BNC001 (EMPRESA,MOVCONTADOR,DTMOV,DTLANC,TIPOMOV,PAGTOEM,
            CBCONTADOR,TIPOES,CLICONTADOR,FCONTADOR,HISTMOV,VALORMOV,TIPODOCORIGEM,NUMDOCORIGEM,
            USERBNCLANC,CMCONTADOR,CONTRAPARTIDA,ORIGEMCPART,EMPORIGEM)
            VALUES (1,?,?,CURRENT_TIMESTAMP,?,'CC',?,?,?,0,?,?,?,?,?,?,'N',0,1)""",
            (mov,dia,sinal,conta,tipo,cliente,referencia,valor,None if taxa else 'RECEB',origem,usuario,int(item['CMCONTADOR'])))
        if not taxa:
            verificar_credito(c, dict(item,qtcrcontador=qt,movcontador=mov), dia, conta)
            unico(c, """SELECT r.CRCONTADOR FROM CR001 r JOIN CR003 b
                ON b.EMPRESA=r.EMPRESA AND b.CRCONTADOR=r.CRCONTADOR
                WHERE r.EMPRESA=1 AND b.QTCRCONTADOR=? AND r.REGSTAMP>? AND b.REGSTAMP IS NOT NULL""",
                (qt,datetime.fromisoformat(item['regstamp'])))
        unico(c, """SELECT MOVCONTADOR FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?
            AND DTMOV=? AND VALORMOV=? AND CBCONTADOR=? AND HISTMOV=? AND REGSTAMP IS NOT NULL""",
            (mov,dia,valor,conta,referencia))
        con.commit()
        return qt, mov
    except Exception:
        if con.main_transaction.active:
            con.rollback()
        raise

def transferir_recebiveis(con, caminho, grupo, usuario):
    e, itens = grupo['extrato'], grupo['itens']
    dia = date.fromisoformat(e['data_movimento'][:10])
    destino, origem = int(e['cbcontador']), int(itens[0]['containterm'])
    cm = int(itens[0]['CMCONTADOR'])
    valor = moeda(e['valor'])
    referencia = 'SDX:' + str(int(e['id']))
    exigir(not con.main_transaction.active and usuario > 0 and int(e['id']) > 0 and valor > 0
           and origem > 0 and destino > 0 and origem != destino and cm > 0, 'Transferência inválida')
    exigir(len({int(r['CRCONTADOR']) for r in itens}) == len(itens)
           and sum(moeda(r['liquido']) for r in itens) == valor, 'Composição inválida')
    tpb = fdb.TPB()
    tpb.isolation_level = (fdb.isc_tpb_read_committed, fdb.isc_tpb_rec_version)
    tpb.lock_resolution = fdb.isc_tpb_nowait
    con.begin(tpb=tpb)
    try:
        c = con.cursor()
        nome, hoje = unico(c, 'SELECT MON$DATABASE_NAME,CURRENT_DATE FROM MON$DATABASE')
        exigir(Path(nome).resolve() == caminho and dia <= hoje, 'Destino ou data inválida')
        unico(c, "SELECT CODUSER FROM ZCONFIG005 WHERE EMPRESA=1 AND CODUSER=? AND DESATIVADO='0'", (usuario,))
        for conta in (origem, destino):
            unico(c, """SELECT CBCONTADOR FROM BNC002 WHERE EMPRESA=1 AND CBCONTADOR=?
                AND COALESCE(CONTABLOQUEADA,'N')='N' AND COALESCE(BLOQLANCAMENTOS,'N')='N'""", (conta,))
        for r in itens:
            previsto = date.fromisoformat(r['data_prevista'])
            exigir(int(r['containterm']) == origem and int(r['contabaixa']) == destino
                   and int(r['CMCONTADOR']) == cm and r['origem'] == itens[0]['origem']
                   and previsto <= hoje and moeda(r['taxa']) >= 0 and moeda(r['liquido']) > 0
                   and moeda(r['bruto']) - moeda(r['taxa']) == moeda(r['liquido']), 'Baixa incompatível')
            bloquear_baixa(c, r)
            verificar_credito(c, r, previsto, origem)
            if moeda(r['taxa']):
                unico(c, """SELECT MOVCONTADOR FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?
                    AND TIPOES=147 AND TIPOMOV='D' AND CBCONTADOR=? AND VALORMOV=?
                    AND DTMOV=? AND CMCONTADOR=? AND HISTMOV=? WITH LOCK""",
                      (int(r['taxa_mov']), origem, moeda(r['taxa_total']), previsto, cm, 'SDT:'+str(r['taxa_id'])))
        # Não assumir que um lançamento manual de mesmo valor é a nossa transferência.
        pares = grupo.get('pares_confirmados', {})
        esperados = {}
        if pares:
            exigir(len(itens)==1 and (itens[0]['origem'],cm) in (
                ('CIELO_API_OUTROS',7), ('CIELO_API_COMERCIAL',12),
                ('BB_PIX_OUTROS',7), ('BB_PIX_COMERCIAL',12)), 'Exceção restrita a PIX')
            for ref, (deb,cred,cm_par) in pares.items():
                exigir(ref!=referencia and ref.startswith('SDX:') and ref[4:].isdecimal()
                       and 0<deb<cred and deb not in esperados and cred not in esperados
                       and cm_par==cm, 'Par inválido')
                esperados[deb]=(ref,143,'D',origem,'S',0,cm)
                esperados[cred]=(ref,179,'C',destino,'N',deb,cm)
        c.execute("""SELECT MOVCONTADOR,HISTMOV,TIPOES,TIPOMOV,CBCONTADOR,
            CONTRAPARTIDA,COALESCE(ORIGEMCPART,0),CMCONTADOR FROM BNC001 WHERE EMPRESA=1 AND
            (HISTMOV=? OR (DTMOV=? AND VALORMOV=? AND
            ((TIPOMOV='C' AND CBCONTADOR=?) OR (TIPOMOV='D' AND TIPOES=143 AND CBCONTADOR=?))))""",
                     (referencia, dia, valor, destino, origem))
        encontrados={m[0]:m[1:] for m in c.fetchall()}
        exigir(encontrados==esperados, 'Movimento anterior ou ambíguo')
        movimentos = []
        for tipo, sinal, conta in ((143,'D',origem), (179,'C',destino)):
            unico(c, """SELECT ESCONTADOR FROM BNC005 WHERE EMPRESA=1 AND ESCONTADOR=?
                AND TIPOMOV=? AND COALESCE(DESATIVARTIPOMOV,'N')='N'""", (tipo,sinal))
            mov = proximo(c, 'BNC001')
            vinculo = movimentos[0] if movimentos else None
            c.execute("""INSERT INTO BNC001 (EMPRESA,MOVCONTADOR,DTMOV,DTLANC,TIPOMOV,PAGTOEM,
                CBCONTADOR,TIPOES,CLICONTADOR,FCONTADOR,HISTMOV,VALORMOV,USERBNCLANC,
                CMCONTADOR,CONTRAPARTIDA,ORIGEMCPART,EMPORIGEM)
                VALUES (1,?,?,CURRENT_TIMESTAMP,?,'CC',?,?,0,0,?,?,?,?,?,?,1)""",
                      (mov,dia,sinal,conta,tipo,referencia,valor,usuario,cm,'N' if vinculo else 'S',vinculo))
            unico(c, """SELECT MOVCONTADOR FROM BNC001 WHERE EMPRESA=1 AND MOVCONTADOR=?
                AND HISTMOV=? AND TIPOES=? AND TIPOMOV=? AND VALORMOV=? AND CBCONTADOR=?
                AND DTMOV=? AND REGSTAMP IS NOT NULL AND COALESCE(ORIGEMCPART,0)=?""",
                  (mov,referencia,tipo,sinal,valor,conta,dia,vinculo or 0))
            movimentos.append(mov)
        exigir(unico(c,"SELECT COUNT(*) FROM BNC001 WHERE EMPRESA=1 AND ORIGEMCPART=?",
                     (movimentos[0],))[0] == 1, 'Contrapartida inesperada')
        con.commit()
        return movimentos
    except Exception:
        if con.main_transaction.active:
            con.rollback()
        raise
