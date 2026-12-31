<?php
require_once __DIR__.'/quitacao_recebiveis.php';
require_once __DIR__.'/quitacao_revisao.php';
require_once __DIR__.'/quitacao_estorno.php';

// Reserva única antes da entrega. Não voltar a PREPARADA por timeout.
function quitacaoRetirar(PDO $pdo, string $tipo, int $id, int $versao=0, int $lj=0): array
{
    if (!in_array($tipo,['baixa','taxa'],true) || $id<=0) throw new DomainException('Operação inválida.');
    $tabela = $tipo==='taxa' ? 'armazem_quitacao_taxas' : 'armazem_quitacao_recebimentos';
    $pdo->beginTransaction();
    try {
        $agenda=$pdo->query("SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1 AND ativa='S' FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
        if (!$agenda) {
            throw new DomainException('Piloto pausado.');
        }
        $principal=$pdo->query('SELECT DATABASE()')->fetchColumn()==='etelema_superdunga';
        if ($principal && !quitacaoModoFinanceiro($agenda)) throw new DomainException('Somente prévia.');
        $q = $pdo->prepare("SELECT * FROM $tabela WHERE empresa_id=1 AND id=? AND estado='PREPARADA'
            AND data_prevista<=? FOR UPDATE");
        $q->execute([$id,quitacaoHoje()]);
        $item = $q->fetch(PDO::FETCH_ASSOC);
        if (!$item) throw new DomainException('Operação indisponível.');
        if ($tipo==='baixa') {
            $atuais = quitacaoCandidatos($pdo,(int)$item['recebimento_id'],true,$id);
            if (count($atuais)!==1 || array_diff_assoc($atuais[0],$item)) {
                $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado='REVISAO',atualizado_em=NOW() WHERE id=?")->execute([$id]);
                quitacaoEvento($pdo,$id,'REVISAO',['motivo'=>'ALTERADA_ANTES_ENVIO']);
                $pdo->commit();
                throw new DomainException('Recebível alterado desde a preparação.');
            }
            $partes = [$item];
        } else {
            $validar=$pdo->prepare(quitacaoDivergenciasSql().' AND q.taxa_id=? HAVING motivo IS NOT NULL FOR UPDATE');
            $validar->execute([$id]);
            if ($validar->fetchColumn()) {
                $validar->closeCursor();
                quitacaoBloquearTaxa($pdo,$id,'COMPOSICAO');
                $pdo->commit();
                throw new DomainException('Baixa alterada antes da taxa.');
            }
            $q = $pdo->prepare("SELECT * FROM armazem_quitacao_recebimentos WHERE taxa_id=? FOR UPDATE");
            $q->execute([$id]);
            $partes = $item['itens'] = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$partes) throw new DomainException('Taxa sem composição.');
            foreach ($partes as $p) {
                if ($p['origem']!==$item['origem'] || $p['CMCONTADOR']!=$item['CMCONTADOR'] ||
                    $p['estado']!=='CONFIRMADA' || $p['containterm']!=$item['conta'] ||
                    $p['data_prevista']!==$item['data_prevista'] || (int)$p['empresa_id']!==1) {
                    throw new DomainException('Composição alterada.');
                }
            }
        }
        if ($principal) quitacaoAutorizarEnvio($agenda,$versao,$lj,$partes);
        $pdo->prepare("UPDATE $tabela SET estado='ENVIANDO' WHERE id=?")->execute([$id]);
        foreach ($partes as $p) quitacaoEvento($pdo,(int)$p['id'],'ENVIANDO',['tipo'=>$tipo,'id'=>$id]);
        $pdo->commit();
        $item['tipo']=$tipo;
        $item['estado']='ENVIANDO';
        return $item;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// A incremental pode entregar as três tabelas em ordens diferentes.
// Identificar pela referência persistida, mesmo se a resposta do agente se perder.
function quitacaoConferirIncremental(PDO $pdo): int
{
    $total = 0;
    foreach (['baixa','taxa'] as $tipo) {
        $baixa = $tipo==='baixa';
        $tabela = $baixa ? 'armazem_quitacao_recebimentos' : 'armazem_quitacao_taxas';
        $ids = $pdo->query("SELECT id FROM $tabela WHERE empresa_id=1 AND estado='ENVIANDO'")->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) continue;
        $filtro = $baixa ? "
            JOIN armazem_cr001 c ON c.EMPRESA=1 AND c.CRCONTADOR=q.CRCONTADOR
            JOIN armazem_cr003 b ON b.EMPRESA=1 AND b.CRCONTADOR=c.CRCONTADOR
            WHERE c.STATUS='QT' AND c.VLRPAGO=q.bruto AND c.VLRRESTANTE=0 AND c.VLRPARCELA=q.bruto
            AND c.REGSTAMP>q.regstamp AND c.DTPAGTO=q.data_prevista AND c.CMCONTADOR=q.CMCONTADOR
            AND c.recebimento_id=q.recebimento_id AND TRIM(c.CHAVEINTEGRACAO)=CAST(q.recebimento_id AS CHAR)
            AND c.excluido_firebird='N' AND b.excluido_firebird='N' AND b.BAIXADOAPRAZO='N'
            AND b.DTREC=q.data_prevista AND b.VLRRECEBIDO=q.bruto AND b.CONTACAIXA=q.conta_credito
            AND COALESCE(b.QTCRESTORNO,0)=0 AND b.OBSBAIXA=m.HISTMOV
            AND m.HISTMOV=CONCAT('SDQ:',q.id) AND m.TIPODOCORIGEM='RECEB'
            AND m.NUMDOCORIGEM=CAST(q.CRCONTADOR AS CHAR) AND m.TIPOES=3 AND m.TIPOMOV='C'
            AND m.CBCONTADOR=q.conta_credito AND m.VALORMOV=q.bruto" : "
            WHERE m.HISTMOV=CONCAT('SDT:',q.id) AND m.TIPOES=147 AND m.TIPOMOV='D'
            AND m.CBCONTADOR=q.conta AND m.VALORMOV=q.valor";
        $campos = $baixa ? ',b.QTCRCONTADOR AS qt' : '';
        $stmt = $pdo->prepare("SELECT m.MOVCONTADOR AS mov $campos FROM $tabela q
            JOIN armazem_bnc001 m ON m.EMPRESA=q.empresa_id AND m.DTMOV=q.data_prevista
            $filtro AND q.id=? AND q.empresa_id=1 AND q.estado='ENVIANDO'
            AND COALESCE(m.deletado,'N')='N' AND m.CMCONTADOR=q.CMCONTADOR FOR UPDATE");
        foreach ($ids as $id) {
            $pdo->beginTransaction();
            try {
                $stmt->execute([$id]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if (count($rows)!==1) {
                    $pdo->rollBack();
                    continue;
                }
                $row = $rows[0];
                if ($baixa) {
                    $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado='CONFIRMADA',
                        atualizado_em=NOW(),qtcrcontador=?,movcontador=? WHERE id=?")->execute([$row['qt'],$row['mov'],$id]);
                    $validar=$pdo->prepare(quitacaoDivergenciasSql().' AND q.id=? FOR UPDATE');
                    $validar->execute([$id]);
                    $motivo=$validar->fetch(PDO::FETCH_ASSOC)['motivo'] ?? null;
                    if ($motivo!==null) {
                        $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET estado='REVISAO' WHERE id=?")->execute([$id]);
                        quitacaoEvento($pdo,(int)$id,'REVISAO',['motivo'=>$motivo]+$row);
                        $pdo->commit();
                        continue;
                    }
                    quitacaoEvento($pdo,(int)$id,'CONFIRMADA',$row);
                } else {
                    $pdo->prepare("UPDATE armazem_quitacao_taxas SET estado='CONFIRMADA',movcontador=? WHERE id=?")
                        ->execute([$row['mov'],$id]);
                    $p = $pdo->prepare('SELECT id FROM armazem_quitacao_recebimentos WHERE taxa_id=?');
                    $p->execute([$id]);
                    foreach ($p->fetchAll(PDO::FETCH_COLUMN) as $parte) quitacaoEvento($pdo,(int)$parte,'TAXA_CONFIRMADA',$row);
                }
                $pdo->commit();
                $total++;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
    }
    quitacaoRetornoEstornos($pdo);
    quitacaoRevisar($pdo);
    $grupos = $pdo->query("SELECT DISTINCT origem,CMCONTADOR,containterm,data_prevista FROM armazem_quitacao_recebimentos
        WHERE empresa_id=1 AND estado='CONFIRMADA'
        AND containterm>0 AND taxa>0 AND taxa_id IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($grupos as $grupo) quitacaoPrepararTaxas($pdo,(int)$grupo['containterm'],$grupo['data_prevista'],$grupo['origem'],(int)$grupo['CMCONTADOR']);
    return $total;
}
