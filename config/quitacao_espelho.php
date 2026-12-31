<?php
// Não ressuscitar uma referência estornada quando o espelho recebe uma foto antiga.
function quitacaoReferenciaRetirada(PDO $pdo, string $ref): bool
{
    if (!preg_match('/^SD([QT]):([1-9][0-9]*)$/D',trim($ref),$m)) return false;
    $sql=$m[1]==='Q'
        ? "SELECT 1 FROM armazem_quitacao_eventos WHERE quitacao_id=? AND tipo='ESTORNO_RETORNO'"
        : "SELECT 1 FROM armazem_quitacao_taxas WHERE empresa_id=1 AND id=? AND estado='ESTORNADA'";
    $s=$pdo->prepare($sql.' LIMIT 1 FOR UPDATE');
    $s->execute([$m[2]]);
    return (bool)$s->fetchColumn();
}

function quitacaoIgnorarAnterior(PDO $pdo, string $tabela, array $d): bool
{
    if ((int)$d['EMPRESA']!==1) return false;
    if ($tabela==='cr001') {
        $sql="SELECT c.REGSTAMP FROM armazem_cr001 c
            JOIN armazem_quitacao_recebimentos q ON q.empresa_id=c.EMPRESA AND q.CRCONTADOR=c.CRCONTADOR
            WHERE c.EMPRESA=1 AND c.CRCONTADOR=? AND q.CMCONTADOR=14 AND q.origem='CIELO_API_OUTROS'";
        $id=$d['CRCONTADOR'];
    } else {
        $campo=$tabela==='cr003'?'OBSBAIXA':'HISTMOV';
        $chave=$tabela==='cr003'?'QTCRCONTADOR':'MOVCONTADOR';
        $id=$d[$chave];
        $ref=trim((string)($d[$campo] ?? ''));
        if (!preg_match('/^SD[QT]:[1-9][0-9]*$/D',$ref)) {
            // Com contadores compartilhados, os demais movimentos não reutilizam o ID.
            if (getenv('SD_QUIT_AMBIENTE')!=='homologacao') return false;
        }
        if (quitacaoReferenciaRetirada($pdo,$ref)) return true;
        $valor=$tabela==='bnc001'?',VALORMOV':'';
        $sql="SELECT REGSTAMP,$campo$valor FROM armazem_$tabela WHERE EMPRESA=1 AND $chave=?";
    }
    $s=$pdo->prepare($sql.' FOR UPDATE');
    $s->execute([$id]);
    $atual=$s->fetch(PDO::FETCH_NUM);
    if (!$atual || !$atual[0]) return false;
    if ($tabela!=='cr001') {
        $origem=trim((string)$atual[1]);
        if (!preg_match('/^SD[QT]:[1-9][0-9]*$/D',$origem) && !preg_match('/^SD[QT]:[1-9][0-9]*$/D',$ref)) return false;
    }
    if (empty($d['REGSTAMP'])) return true;
    $entrada=new DateTimeImmutable($d['REGSTAMP']);
    $anterior=new DateTimeImmutable($atual[0]);
    if ($entrada<$anterior) return true;
    // A API bancária transmite segundos. Em empate, descartar somente uma
    // composição anterior comprovada, sem ocultar alterações posteriores do LJ.
    if ($tabela==='bnc001' && $entrada==$anterior && $origem===$ref &&
        preg_match('/^SDT:([1-9][0-9]*)$/D',$ref,$m) && isset($d['VALORMOV']) && $d['VALORMOV']>$atual[2]) {
        $s=$pdo->prepare("SELECT e.detalhes FROM armazem_quitacao_eventos e
            JOIN armazem_quitacao_recebimentos q ON q.id=e.quitacao_id
            WHERE q.empresa_id=1 AND q.taxa_id=? AND e.tipo='ESTORNO_RETORNO'");
        $s->execute([$m[1]]);
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $t=json_decode($json,true)['taxa'] ?? [];
            if (($t['movcontador'] ?? null)==$id && ($t['valor'] ?? null)==$d['VALORMOV']) return true;
        }
    }
    if ($tabela==='bnc001' && $ref!==$origem && quitacaoReferenciaRetirada($pdo,$origem)) {
        // Limpar apenas a exclusão da referência aposentada, nunca uma exclusão manual.
        $pdo->prepare("UPDATE armazem_bnc001 SET deletado='N' WHERE EMPRESA=1 AND MOVCONTADOR=? AND deletado='S'")
            ->execute([$id]);
    }
    return false;
}
