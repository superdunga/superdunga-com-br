<?php
function quitacaoLab(PDO $pdo): bool
{
    return getenv('SD_QUIT_AMBIENTE')==='homologacao'
        && preg_match('/^teste_quitacao_[a-f0-9]{12}$/D',(string)$pdo->query('SELECT DATABASE()')->fetchColumn());
}

function quitacaoModoFinanceiro(array $agenda): bool
{
    return in_array($agenda['modo'] ?? '', ['INDIVIDUAL','REAL'],true)
        && (int)($agenda['usuario_lj'] ?? 0)>0 && (int)($agenda['cr_piloto'] ?? 0)>0;
}

function quitacaoAutorizarEnvio(array $agenda, int $versao, int $lj, array $partes): void
{
    if (!quitacaoModoFinanceiro($agenda) || $agenda['ativa']!=='S' || (int)$agenda['versao']!==$versao
        || (int)$agenda['usuario_lj']!==$lj || !$partes) throw new DomainException('Autorização expirada.');
    foreach ($partes as $p) {
        if ((int)$p['empresa_id']!==1 || (int)$p['CMCONTADOR']<=0 || empty($p['origem'])
            || ($agenda['modo']==='INDIVIDUAL' && (int)$p['CRCONTADOR']!==(int)$agenda['cr_piloto']))
            throw new DomainException('Título fora do piloto.');
    }
}

function quitacaoEstorno(PDO $pdo, int $id, string $acao, int $usuario=0, string $motivo='', string $recibo='', int $versao=0, int $lj=0): array
{
    $lab=quitacaoLab($pdo);
    if ((!$lab && $pdo->query('SELECT DATABASE()')->fetchColumn()!=='etelema_superdunga') || $id<=0 || !in_array($acao,['solicitar','retirar','gravado','conflito'],true))
        throw new DomainException('Estorno indisponível.');
    $pedido=$acao==='solicitar';
    if ($pedido && ($usuario<=0 || trim($motivo)==='' || strlen($motivo)>250))
        throw new DomainException('Informe o motivo do estorno.');
    $pdo->beginTransaction();
    try {
        $agenda=$pdo->query('SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        $ativa=$agenda['ativa'] ?? 'N';
        $envio=$acao==='retirar';
        if (($envio || $pedido) && $pdo->query("SELECT 1 FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name='armazem_transferencias_itens'")->fetchColumn()) {
            $vinculo=$pdo->prepare("SELECT 1 FROM armazem_transferencias_itens WHERE quitacao_id=?");
            $vinculo->execute([$id]);
            if ($vinculo->fetchColumn()) throw new DomainException('Revise a transferência antes de estornar.');
        }
        if ($acao==='gravado') {
            // A agenda serializa duas entregas do mesmo comprovante, inclusive após a incremental.
            $eventos=$pdo->prepare("SELECT tipo,detalhes FROM armazem_quitacao_eventos WHERE quitacao_id=?
                AND tipo IN ('ESTORNO_ENVIANDO','ESTORNO_RETORNO') ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $eventos->execute([$id]);
            $ultimo=$eventos->fetch(PDO::FETCH_ASSOC);
            if (!$ultimo || !preg_match('/^[a-f0-9]{32}$/D',$recibo) ||
                !hash_equals(json_decode($ultimo['detalhes'],true)['recibo'] ?? '',$recibo))
                throw new DomainException('Comprovante de estorno inválido.');
            if ($ultimo['tipo']==='ESTORNO_RETORNO') {
                $pdo->commit();
                return [];
            }
        }
        if (($pedido || $envio) && $ativa!=='S') throw new DomainException('Piloto pausado.');
        $anterior=$pedido?'CONFIRMADA':($envio?'ESTORNO_PEDIDO':'ESTORNO_ENVIANDO');
        $s=$pdo->prepare("SELECT q.*,c.REGSTAMP AS versao_cr FROM armazem_quitacao_recebimentos q
            JOIN armazem_cr001 c ON c.EMPRESA=1 AND c.CRCONTADOR=q.CRCONTADOR
            WHERE q.empresa_id=1
            AND q.id=? AND q.estado=? AND q.data_prevista<=? FOR UPDATE");
        $s->execute([$id,$anterior,quitacaoHoje()]);
        $q=$s->fetch(PDO::FETCH_ASSOC);
        if (!$q) throw new DomainException('Baixa indisponível para estorno.');
        if (!$lab && ($pedido || $envio)) {
            quitacaoAutorizarEnvio($agenda,$versao,$lj,[$q]);
        }
        $tid=$q['taxa_id'];
        $detalhe=['usuario'=>$usuario,'motivo'=>$motivo,'qt'=>$q['qtcrcontador'],'mov'=>$q['movcontador']];
        if ($envio) $q['recibo']=$detalhe['recibo']=bin2hex(random_bytes(16));
        if ($acao==='gravado') $detalhe['recibo']=$recibo;
        if ($pedido || $envio) {
            $v=$pdo->prepare(quitacaoDivergenciasSql().' AND q.id=? FOR UPDATE');
            $v->execute([$id]);
            $r=$v->fetch(PDO::FETCH_ASSOC);
            $semBaixa=quitacaoSemBaixaSql();
            $livre=$pdo->prepare("SELECT id FROM armazem_conciliacao_recebimentos r WHERE empresa_id=1
                AND id=? AND CRCONTADOR=? AND $semBaixa FOR UPDATE");
            $livre->execute([$q['recebimento_id'],$q['CRCONTADOR']]);
            if (!$r || $r['motivo']!==null || !$livre->fetchColumn() || (!$tid && $q['containterm'] && $q['taxa']>0))
                throw new DomainException('Confira o título e a taxa antes de estornar.');
        }
        if ($tid) {
            $t=$pdo->prepare("SELECT * FROM armazem_quitacao_taxas WHERE id=? AND empresa_id=1 AND CMCONTADOR=?
                AND origem=? AND conta=? AND data_prevista=? AND tipoes=147 AND estado=? FOR UPDATE");
            $t->execute([$tid,$q['CMCONTADOR'],$q['origem'],$q['conta_credito'],$q['data_prevista'],$anterior]);
            $taxa=$t->fetch(PDO::FETCH_ASSOC);
            if (!$taxa) throw new DomainException('Taxa pendente ou em ajuste.');
            $q['despesa']=$taxa;
            $detalhe['taxa']=$taxa;
            if ($pedido || $envio) {
                $s=$pdo->prepare("SELECT MOVCONTADOR FROM armazem_bnc001 WHERE EMPRESA=1 AND MOVCONTADOR=?
                    AND HISTMOV=? AND TIPOES=147 AND TIPOMOV='D' AND CMCONTADOR=? AND VALORMOV=?
                    AND CBCONTADOR=? AND DTMOV=? AND COALESCE(deletado,'N')='N' FOR UPDATE");
                $s->execute([$taxa['movcontador'],'SDT:'.$tid,$q['CMCONTADOR'],$taxa['valor'],$taxa['conta'],$taxa['data_prevista']]);
                if (!$s->fetchColumn()) throw new DomainException('Despesa divergente.');
                $s=$pdo->prepare("SELECT * FROM armazem_quitacao_recebimentos WHERE taxa_id=? AND id<>?
                    AND estado<>'ESTORNADA_SD' FOR UPDATE");
                $s->execute([$tid,$id]);
                $q['outras']=$s->fetchAll(PDO::FETCH_ASSOC);
                foreach ($q['outras'] as $parte) {
                    if ($parte['estado']!=='CONFIRMADA' || $parte['origem']!==$q['origem']
                        || $parte['CMCONTADOR']!=$q['CMCONTADOR'] || $parte['containterm']!=$taxa['conta']
                        || $parte['data_prevista']!==$q['data_prevista']) throw new DomainException('Taxa compartilhada em revisão.');
                }
            }
        }
        $estado=['solicitar'=>'ESTORNO_PEDIDO','retirar'=>'ESTORNO_ENVIANDO',
            'gravado'=>'ESTORNO_RETORNO','conflito'=>'CONFLITO'][$acao];
        if ($acao==='gravado') {
            // Exclusões físicas não passam pelo REGSTAMP. Só marcar a referência autenticada.
            $marcar=function($sql,$args) use ($pdo) {
                $s=$pdo->prepare($sql);
                $s->execute($args);
                if ($s->rowCount()!==1) throw new DomainException('Referência divergente no retorno.');
            };
            $marcar("UPDATE armazem_cr003 SET excluido_firebird='S' WHERE EMPRESA=1 AND QTCRCONTADOR=? AND CRCONTADOR=? AND OBSBAIXA=?",
                [$q['qtcrcontador'],$q['CRCONTADOR'],'SDQ:'.$id]);
            $del="UPDATE armazem_bnc001 SET deletado='S' WHERE EMPRESA=1 AND MOVCONTADOR=? AND HISTMOV=?";
            $marcar($del,[$q['movcontador'],'SDQ:'.$id]);
            if ($tid && $taxa['valor']==$q['taxa']) $marcar($del,[$taxa['movcontador'],'SDT:'.$tid]);
        }
        if ($tid) {
            $pdo->prepare("UPDATE armazem_quitacao_taxas SET estado=? WHERE id=?")
                ->execute([$acao==='conflito'?'REVISAO':$estado,$tid]);
        }
        $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado=?,atualizado_em=NOW() WHERE id=?")->execute([$estado,$id]);
        quitacaoEvento($pdo,$id,$estado,$detalhe);
        $pdo->commit();
        $q['estado']=$estado;
        $q['tipo']='estorno';
        return $q;
    } catch (DomainException $e) {
        if ($envio && !empty($q)) {
            try {
                $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado='REVISAO',atualizado_em=NOW()
                    WHERE id=? AND estado='ESTORNO_PEDIDO'")->execute([$id]);
                if ($tid) {
                    $pdo->prepare("UPDATE armazem_quitacao_taxas SET estado='REVISAO'
                        WHERE id=? AND estado='ESTORNO_PEDIDO'")->execute([$tid]);
                }
                quitacaoEvento($pdo,$id,'REVISAO',['motivo'=>'ESTORNO_DIVERGENTE','erro'=>$e->getMessage()]);
                $pdo->commit();
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        } else {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function quitacaoRetornoEstornos(PDO $pdo): void
{
    $sql="SELECT q.id,q.taxa_id,q.taxa FROM armazem_quitacao_recebimentos q
        JOIN armazem_cr001 c ON c.EMPRESA=1 AND c.CRCONTADOR=q.CRCONTADOR
        LEFT JOIN armazem_quitacao_taxas t ON t.id=q.taxa_id
        LEFT JOIN armazem_bnc001 m ON m.EMPRESA=1 AND m.MOVCONTADOR=t.movcontador
        WHERE q.empresa_id=1 AND q.estado='ESTORNO_RETORNO'
        AND c.STATUS='AB' AND c.DTPAGTO IS NULL AND c.VLRRESTANTE=q.bruto AND COALESCE(c.VLRPAGO,0)=0
        AND c.excluido_firebird='N' AND c.recebimento_id=q.recebimento_id AND c.CMCONTADOR=q.CMCONTADOR
        AND TRIM(c.CHAVEINTEGRACAO)=CAST(q.recebimento_id AS CHAR)
        AND NOT EXISTS (SELECT 1 FROM armazem_cr003 b WHERE b.EMPRESA=1 AND b.CRCONTADOR=q.CRCONTADOR AND b.excluido_firebird='N')
        AND (q.taxa_id IS NULL OR (t.estado='ESTORNO_RETORNO' AND m.HISTMOV=CONCAT('SDT:',t.id)
            AND t.empresa_id=q.empresa_id AND t.origem=q.origem AND t.CMCONTADOR=q.CMCONTADOR
            AND m.CMCONTADOR=q.CMCONTADOR AND m.CBCONTADOR=t.conta AND m.TIPOES=147 AND m.TIPOMOV='D' AND m.DTMOV=t.data_prevista
            AND ((t.valor=q.taxa AND m.deletado='S') OR (m.VALORMOV=t.valor-q.taxa AND t.valor>q.taxa AND COALESCE(m.deletado,'N')='N'))))";
    foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->beginTransaction();
        try {
            $s=$pdo->prepare($sql.' AND q.id=? FOR UPDATE');
            $s->execute([$id]);
            if ($q=$s->fetch(PDO::FETCH_ASSOC)) {
                if ($q['taxa_id']) {
                    $pdo->prepare("UPDATE armazem_quitacao_taxas SET estado=IF(valor=?,'ESTORNADA','CONFIRMADA'),
                        movcontador=IF(valor=?,NULL,movcontador),valor=valor-? WHERE id=?")
                        ->execute([$q['taxa'],$q['taxa'],$q['taxa'],$q['taxa_id']]);
                }
                // O LJ usa MAX + 1. Preservar os IDs antigos nos eventos, não como chaves ativas.
                $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado='ESTORNADA_SD',
                    qtcrcontador=NULL,movcontador=NULL,atualizado_em=NOW() WHERE id=?")->execute([$id]);
                quitacaoEvento($pdo,(int)$id,'ESTORNADA_SD',['motivo'=>'ESTORNADA_SD']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
