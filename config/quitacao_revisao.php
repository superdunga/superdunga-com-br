<?php
function quitacaoProtegerVinculo(PDO $pdo, int $recebimento, int $cr): void
{
    $q=$pdo->prepare("SELECT estado FROM armazem_quitacao_recebimentos WHERE empresa_id=1
        AND origem='CIELO_API_OUTROS' AND CMCONTADOR=14 AND (CRCONTADOR=? OR recebimento_id=?)
        AND estado<>'PREPARADA' AND (estado NOT IN ('ESTORNADA','ESTORNADA_SD') OR NOT EXISTS (
            SELECT 1 FROM armazem_cr001 c WHERE c.EMPRESA=1 AND c.CRCONTADOR=armazem_quitacao_recebimentos.CRCONTADOR
            AND c.STATUS='AB' AND c.VLRRESTANTE=armazem_quitacao_recebimentos.bruto
            AND COALESCE(c.VLRPAGO,0)=0 AND c.DTPAGTO IS NULL AND c.excluido_firebird='N'
        )) LIMIT 1 FOR UPDATE");
    $q->execute([$cr,$recebimento]);
    if ($q->fetchColumn()) {
        throw new DomainException('Desvínculo bloqueado. Confira a baixa em Quitação automática de recebíveis.');
    }
}

function quitacaoPendencias(PDO $pdo): array
{
    return $pdo->query("SELECT q.CRCONTADOR,q.recebimento_id,q.bruto,q.estado,q.taxa_id,t.estado AS taxa_estado,
        (SELECT e.detalhes FROM armazem_quitacao_eventos e WHERE e.quitacao_id=q.id
            AND e.tipo IN ('CONFLITO','REVISAO','ESTORNADA','ESTORNADA_SD','TAXA_REVISAO') ORDER BY e.id DESC LIMIT 1) AS detalhe
        FROM armazem_quitacao_recebimentos q LEFT JOIN armazem_quitacao_taxas t ON t.id=q.taxa_id
        WHERE q.empresa_id=1 AND q.CMCONTADOR=14 AND q.origem='CIELO_API_OUTROS'
        AND (q.estado IN ('CONFLITO','REVISAO','ESTORNADA','ENVIANDO','ESTORNADA_SD','ESTORNO_PEDIDO','ESTORNO_ENVIANDO','ESTORNO_RETORNO') OR t.estado IN ('REVISAO','ENVIANDO'))
        ORDER BY q.estado='ESTORNADA',q.id DESC")->fetchAll(PDO::FETCH_ASSOC);
}

function quitacaoConflito(PDO $pdo, string $tipo, int $id, string $motivo): void
{
    $tabela = $tipo==='taxa' ? 'armazem_quitacao_taxas' : 'armazem_quitacao_recebimentos';
    $pdo->beginTransaction();
    try {
        $q=$pdo->prepare("SELECT id FROM $tabela WHERE empresa_id=1 AND CMCONTADOR=14
            AND origem='CIELO_API_OUTROS' AND id=? AND estado='ENVIANDO' FOR UPDATE");
        $q->execute([$id]);
        if (!$q->fetchColumn()) throw new DomainException('Operação não está em envio.');
        if ($tipo==='taxa') {
            quitacaoBloquearTaxa($pdo,$id,$motivo);
        } else {
            $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado='CONFLITO',atualizado_em=NOW() WHERE id=?")
                ->execute([$id]);
            quitacaoEvento($pdo,$id,'CONFLITO',['motivo'=>$motivo]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Nunca deduzir estorno só por uma tabela ausente ou por mudança de REGSTAMP.
function quitacaoDivergenciasSql(): string
{
    return "SELECT q.id,q.taxa_id,q.estado,
        CASE
        WHEN q.estado='ESTORNADA_SD' AND COALESCE(c.STATUS='AB' AND c.DTPAGTO IS NULL
             AND c.excluido_firebird='N' AND c.VLRRESTANTE=q.bruto AND COALESCE(c.VLRPAGO,0)=0,0) THEN NULL
        WHEN q.estado='ESTORNADA_SD' THEN 'POS_ESTORNO'
        WHEN COALESCE(b.QTCRESTORNO,0)>0 AND c.STATUS='AB' AND c.VLRRESTANTE=q.bruto
             AND COALESCE(c.VLRPAGO,0)=0 AND c.DTPAGTO IS NULL
             AND c.excluido_firebird='N' AND b.CRCONTADOR=q.CRCONTADOR
             AND b.excluido_firebird='N' AND b.OBSBAIXA=CONCAT('SDQ:',q.id)
             AND m.deletado='S' AND m.HISTMOV=CONCAT('SDQ:',q.id)
             AND NOT EXISTS (SELECT 1 FROM armazem_cr003 x WHERE x.EMPRESA=1 AND x.CRCONTADOR=q.CRCONTADOR
                AND x.QTCRCONTADOR<>q.qtcrcontador AND x.excluido_firebird='N' AND COALESCE(x.QTCRESTORNO,0)=0)
             THEN 'ESTORNO_LJ'
        WHEN q.estado='ESTORNADA' THEN 'POS_ESTORNO'
        WHEN COALESCE(b.QTCRESTORNO,0)<>0 THEN 'ESTORNO_PARCIAL'
        WHEN NOT (r.CRCONTADOR <=> q.CRCONTADOR) OR NOT (c.recebimento_id <=> q.recebimento_id)
             OR NOT (TRIM(c.CHAVEINTEGRACAO) <=> CAST(q.recebimento_id AS CHAR))
             OR EXISTS (SELECT 1 FROM conciliacao_recebimentos_desvinculos_firebird d
                WHERE d.empresa_id=1 AND d.crcontador=q.CRCONTADOR AND d.status IN ('PENDENTE','ERRO'))
             THEN 'VINCULO'
        WHEN NOT COALESCE(r.origem=q.origem AND r.CMCONTADOR=14 AND r.status='APROVADA'
             AND r.data_prevista=q.data_prevista AND r.valor_bruto=q.bruto
             AND r.valor_desconto=q.taxa AND r.valor_liquido=q.liquido
             AND (r.containterm <=> q.containterm) AND r.contabaixa=q.contabaixa,0)
             THEN 'RECEBIVEL'
        WHEN NOT COALESCE(c.STATUS='QT' AND c.VLRRESTANTE=0 AND c.VLRPAGO=q.bruto
             AND c.VLRPARCELA=q.bruto AND c.DTPAGTO=q.data_prevista AND DATE(c.DTVENC)=q.data_prevista
             AND c.CMCONTADOR=14 AND c.excluido_firebird='N',0) THEN 'CR001'
        WHEN NOT COALESCE(b.CRCONTADOR=q.CRCONTADOR AND b.excluido_firebird='N'
             AND b.BAIXADOAPRAZO='N' AND b.DTREC=q.data_prevista AND b.VLRRECEBIDO=q.bruto
             AND b.CONTACAIXA=q.conta_credito AND b.OBSBAIXA=CONCAT('SDQ:',q.id),0)
             OR EXISTS (SELECT 1 FROM armazem_cr003 x WHERE x.EMPRESA=1 AND x.CRCONTADOR=q.CRCONTADOR
                AND x.QTCRCONTADOR<>q.qtcrcontador AND x.excluido_firebird='N') THEN 'CR003'
        WHEN NOT COALESCE(m.HISTMOV=CONCAT('SDQ:',q.id) AND m.TIPODOCORIGEM='RECEB'
             AND m.NUMDOCORIGEM=CAST(q.CRCONTADOR AS CHAR) AND m.TIPOES=3 AND m.TIPOMOV='C'
             AND m.CBCONTADOR=q.conta_credito AND m.VALORMOV=q.bruto AND m.CMCONTADOR=14
             AND m.DTMOV=q.data_prevista AND COALESCE(m.deletado,'N')='N',0) THEN 'BNC001'
        END AS motivo
        FROM armazem_quitacao_recebimentos q
        LEFT JOIN armazem_conciliacao_recebimentos r ON r.empresa_id=1 AND r.id=q.recebimento_id
        LEFT JOIN armazem_cr001 c ON c.EMPRESA=1 AND c.CRCONTADOR=q.CRCONTADOR
        LEFT JOIN armazem_cr003 b ON b.EMPRESA=1 AND b.QTCRCONTADOR=q.qtcrcontador
        LEFT JOIN armazem_bnc001 m ON m.EMPRESA=1 AND m.MOVCONTADOR=q.movcontador
        WHERE q.empresa_id=1 AND q.CMCONTADOR=14 AND q.origem='CIELO_API_OUTROS'
          AND q.estado IN ('CONFIRMADA','REVISAO','ESTORNADA','ESTORNO_PEDIDO','ESTORNADA_SD')";
}

function quitacaoBloquearTaxa(PDO $pdo, int $id, string $motivo): void
{
    $q=$pdo->prepare("UPDATE armazem_quitacao_taxas SET estado='REVISAO'
        WHERE empresa_id=1 AND origem='CIELO_API_OUTROS' AND CMCONTADOR=14 AND id=?
        AND estado IN ('PREPARADA','ENVIANDO','CONFIRMADA')");
    $q->execute([$id]);
    if (!$q->rowCount()) return;
    $q=$pdo->prepare('SELECT id FROM armazem_quitacao_recebimentos WHERE empresa_id=1 AND taxa_id=?');
    $q->execute([$id]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $parte) {
        quitacaoEvento($pdo,(int)$parte,'TAXA_REVISAO',['taxa_id'=>$id,'motivo'=>$motivo]);
    }
}

function quitacaoRevisar(PDO $pdo): void
{
    $sql=quitacaoDivergenciasSql();
    $filtro=" HAVING (estado='CONFIRMADA' AND motivo IS NOT NULL)
        OR (estado='REVISAO' AND motivo='ESTORNO_LJ') OR motivo='POS_ESTORNO'";
    $ids=$pdo->query($sql.$filtro)->fetchAll(PDO::FETCH_COLUMN);
    $ler=$pdo->prepare($sql.' AND q.id=?'.$filtro.' FOR UPDATE');
    foreach ($ids as $id) {
        $pdo->beginTransaction();
        try {
            $ler->execute([$id]);
            $r=$ler->fetch(PDO::FETCH_ASSOC);
            $ler->closeCursor();
            if ($r) {
                $estado=$r['motivo']==='ESTORNO_LJ' ? 'ESTORNADA' : 'REVISAO';
                $pdo->prepare('UPDATE armazem_quitacao_recebimentos SET estado=?,atualizado_em=NOW() WHERE id=?')
                    ->execute([$estado,$id]);
                quitacaoEvento($pdo,(int)$id,$estado,['motivo'=>$r['motivo'],'anterior'=>$r['estado']]);
                if ($r['taxa_id']) quitacaoBloquearTaxa($pdo,(int)$r['taxa_id'],$r['motivo']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
    $taxas="SELECT t.id FROM armazem_quitacao_taxas t
        LEFT JOIN armazem_bnc001 m ON m.EMPRESA=1 AND m.MOVCONTADOR=t.movcontador
        WHERE t.empresa_id=1 AND t.CMCONTADOR=14 AND t.origem='CIELO_API_OUTROS' AND t.estado='CONFIRMADA'
        AND NOT COALESCE(m.HISTMOV=CONCAT('SDT:',t.id) AND m.TIPOMOV='D' AND m.TIPOES=147
            AND m.VALORMOV=t.valor AND m.CBCONTADOR=t.conta AND m.DTMOV=t.data_prevista
            AND m.CMCONTADOR=14 AND COALESCE(m.deletado,'N')='N',0)";
    foreach ($pdo->query($taxas)->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->beginTransaction();
        try {
            $q=$pdo->prepare($taxas.' AND t.id=? FOR UPDATE');
            $q->execute([$id]);
            if ($q->fetchColumn()) quitacaoBloquearTaxa($pdo,(int)$id,'BNC001_TAXA');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
