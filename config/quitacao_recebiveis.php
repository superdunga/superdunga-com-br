<?php
// Núcleo do piloto, sem agendamento ou envio ao LJ.
function quitacaoHoje(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
}

function quitacaoCandidatos(PDO $pdo, int $id = 0, bool $bloquear = false, int $reserva = 0, bool $previaSemFila = false): array
{
    if ($previaSemFila && ($id || $bloquear || $reserva || !$pdo->inTransaction())) {
        throw new LogicException('Consulta sem fila exclusiva para prévia.');
    }
    if ($bloquear && (!$pdo->inTransaction() || $id <= 0)) {
        throw new LogicException('Reserva exige transação e recebível individual.');
    }
    // Na varredura, materializar as chaves uma vez. Na reserva, manter a leitura individual.
    $joins = '';
    $filtro = "AND NOT EXISTS (SELECT 1 FROM armazem_conciliacao_recebimentos x
            WHERE x.empresa_id=1 AND x.CRCONTADOR=c.CRCONTADOR AND x.id<>r.id)
        AND NOT EXISTS (SELECT 1 FROM armazem_bnc001 m WHERE m.EMPRESA=1
            AND m.TIPODOCORIGEM='RECEB' AND m.NUMDOCORIGEM=c.CRCONTADOR)";
    if ($id===0) {
        // NUMDOCORIGEM é texto; preservar a comparação numérica inclusive com zeros à esquerda.
        $joins = "LEFT JOIN (SELECT DISTINCT NUMDOCORIGEM+0 AS cr FROM armazem_bnc001
            WHERE EMPRESA=1 AND TIPODOCORIGEM='RECEB') bm ON bm.cr=c.CRCONTADOR
            LEFT JOIN (SELECT CRCONTADOR FROM armazem_conciliacao_recebimentos
                WHERE empresa_id=1 AND CRCONTADOR>0 GROUP BY CRCONTADOR HAVING COUNT(*)>1) dup
                ON dup.CRCONTADOR=c.CRCONTADOR";
        $filtro = 'AND bm.cr IS NULL AND dup.CRCONTADOR IS NULL';
    }
    $sql = "SELECT r.empresa_id, r.origem, r.CMCONTADOR, r.id AS recebimento_id,
        c.CRCONTADOR, c.REGSTAMP AS regstamp, r.data_prevista, r.containterm, r.contabaixa,
        r.valor_bruto AS bruto, r.valor_desconto AS taxa, r.valor_liquido AS liquido,
        COALESCE(r.containterm,r.contabaixa) AS conta_credito
        FROM armazem_conciliacao_recebimentos r
        JOIN armazem_cr001 c ON c.EMPRESA=r.empresa_id AND c.CRCONTADOR=r.CRCONTADOR
        AND c.recebimento_id=r.id AND TRIM(c.CHAVEINTEGRACAO)=CAST(r.id AS CHAR)
        AND c.CMCONTADOR=r.CMCONTADOR AND DATE(c.DTVENC)=r.data_prevista
        $joins
        WHERE r.empresa_id=1 AND r.origem='CIELO_API_OUTROS' AND r.CMCONTADOR=14
        AND r.CRCONTADOR>0 AND r.data_prevista BETWEEN '1000-01-01' AND ?
        AND r.data_recebimento IS NULL AND r.status='APROVADA'
        AND r.valor_bruto>0 AND r.valor_desconto>=0 AND r.valor_liquido>0
        AND r.valor_bruto-r.valor_desconto=r.valor_liquido
        AND c.enviado_firebird='S' AND c.REGSTAMP IS NOT NULL
        AND c.STATUS='AB' AND c.DTPAGTO IS NULL AND COALESCE(c.VLRPAGO,0)=0
        AND c.VLRRESTANTE=c.VLRPARCELA AND c.VLRPARCELA=r.valor_bruto
        AND COALESCE(c.excluido_firebird,'N')='N'
        AND r.contabaixa>0 AND (r.containterm IS NULL OR
            (r.containterm>0 AND r.containterm<>r.contabaixa))
        AND EXISTS (SELECT 1 FROM armazem_bnc002 a WHERE a.EMPRESA=1
            AND a.CBCONTADOR=COALESCE(r.containterm,r.contabaixa)
            AND COALESCE(a.CONTABLOQUEADA,'N')='N' AND COALESCE(a.excluido_firebird,'N')='N')
        $filtro
        AND NOT EXISTS (SELECT 1 FROM armazem_cr001 x
            WHERE x.EMPRESA=1 AND x.CRCONTADOR<>c.CRCONTADOR AND x.recebimento_id=r.id)
        AND NOT EXISTS (SELECT 1 FROM conciliacao_recebimentos_desvinculos_firebird d
            WHERE d.empresa_id=1 AND d.crcontador=c.CRCONTADOR AND d.status IN ('PENDENTE','ERRO'))
        AND NOT EXISTS (SELECT 1 FROM armazem_cr003 b WHERE b.EMPRESA=1 AND b.CRCONTADOR=c.CRCONTADOR)
        ";
    $params = [quitacaoHoje()];
    if (!$previaSemFila) {
        foreach (['recebimento_id'=>'r.id','CRCONTADOR'=>'c.CRCONTADOR'] as $campo=>$valor) {
            $sql .= " AND NOT EXISTS (SELECT 1 FROM armazem_quitacao_recebimentos q
                WHERE q.empresa_id=1 AND q.id<>? AND q.$campo=$valor)";
            $params[]=$reserva;
        }
    }
    if ($id > 0) {
        $sql .= ' AND r.id=?';
        $params[] = $id;
    }
    $stmt = $pdo->prepare($sql.' ORDER BY r.data_prevista,r.id'.($bloquear ? ' FOR UPDATE' : ''));
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function quitacaoEvento(PDO $pdo, int $id, string $tipo, array $dados): void
{
    $json = json_encode($dados, JSON_UNESCAPED_UNICODE);
    if ($json === false) throw new RuntimeException('Erro ao registrar histórico.');
    $pdo->prepare('INSERT INTO armazem_quitacao_eventos (quitacao_id,tipo,detalhes) VALUES (?,?,?)')
        ->execute([$id,$tipo,$json]);
}

// Reserva não significa quitação. A chave única continua ocupada mesmo após estorno.
function quitacaoPreparar(PDO $pdo, int $recebimento, ?int $versaoAgenda = null): ?int
{
    $pdo->beginTransaction();
    try {
        $linhas = quitacaoCandidatos($pdo, $recebimento, true);
        if ($versaoAgenda !== null) {
            $controle = $pdo->prepare("SELECT 1 FROM armazem_quitacao_agenda
                WHERE empresa_id=1 AND ativa='S' AND versao=? FOR UPDATE");
            $controle->execute([$versaoAgenda]);
            if (!$controle->fetchColumn()) {
                $pdo->rollBack();
                return null;
            }
        }
        if (count($linhas)!==1) {
            $pdo->rollBack();
            return null;
        }
        $r = $linhas[0];
        $pdo->prepare('INSERT INTO armazem_quitacao_recebimentos
            (empresa_id,origem,CMCONTADOR,recebimento_id,CRCONTADOR,regstamp,data_prevista,
            containterm,contabaixa,bruto,taxa,liquido,conta_credito) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute(array_values($r));
        $id = (int)$pdo->lastInsertId();
        quitacaoEvento($pdo,$id,'PREPARADA',$r);
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// Somente baixas confirmadas, nunca previsões. Chegadas tardias geram complemento.
function quitacaoPrepararTaxas(PDO $pdo, int $conta, string $data): ?int
{
    if ($conta<=0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$data) || $data>quitacaoHoje()) {
        throw new DomainException('Conta ou data inválida.');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT id,taxa FROM armazem_quitacao_recebimentos
            WHERE empresa_id=1 AND origem='CIELO_API_OUTROS' AND CMCONTADOR=14
            AND containterm=? AND data_prevista=? AND estado='CONFIRMADA'
            AND qtcrcontador>0 AND movcontador>0 AND taxa>0 AND taxa_id IS NULL
            ORDER BY id FOR UPDATE");
        $stmt->execute([$conta,$data]);
        $itens = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!$itens) {
            $pdo->rollBack();
            return null;
        }
        $ids = implode(',',array_map('intval',array_keys($itens)));
        $pdo->prepare("INSERT INTO armazem_quitacao_taxas
            (empresa_id,origem,CMCONTADOR,conta,data_prevista,tipoes,valor)
            SELECT 1,'CIELO_API_OUTROS',14,?,?,147,SUM(taxa)
            FROM armazem_quitacao_recebimentos WHERE id IN ($ids)")->execute([$conta,$data]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE armazem_quitacao_recebimentos SET taxa_id=? WHERE id IN ($ids)")->execute([$id]);
        foreach ($itens as $item=>$valor) {
            quitacaoEvento($pdo,$item,'TAXA_PREPARADA',['taxa_id'=>$id,'valor'=>$valor]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
