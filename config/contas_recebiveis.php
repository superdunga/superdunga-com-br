<?php

function contasRecebiveisDisponiveis(PDO $pdo, int $empresa): array
{
    $stmt = $pdo->prepare("SELECT CBCONTADOR, COALESCE(NULLIF(TRIM(TITULAR),''),
        NULLIF(TRIM(DESCABREV),''),'Conta') FROM armazem_bnc002
        WHERE EMPRESA=? AND CBCONTADOR>0 AND COALESCE(excluido_firebird,'N')<>'S'
        AND COALESCE(CONTABLOQUEADA,'N')<>'S' ORDER BY CBCONTADOR");
    $stmt->execute([$empresa]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function contasRecebiveisListar(PDO $pdo, int $empresa): array
{
    $stmt = $pdo->prepare("SELECT pares.origem, pares.CMCONTADOR, c.containterm, c.contabaixa,
        COALESCE(c.versao,0) AS versao FROM (
            SELECT origem, CMCONTADOR FROM armazem_conciliacao_config_contas WHERE empresa_id=?
            UNION
            SELECT CONVERT(origem USING utf8mb4) COLLATE utf8mb4_unicode_ci, CMCONTADOR FROM armazem_conciliacao_recebimentos
            WHERE empresa_id=? AND CMCONTADOR>0 AND TRIM(origem)<>''
        ) pares LEFT JOIN armazem_conciliacao_config_contas c
        ON c.empresa_id=? AND c.origem=pares.origem AND c.CMCONTADOR=pares.CMCONTADOR
        ORDER BY pares.origem, pares.CMCONTADOR");
    $stmt->execute([$empresa, $empresa, $empresa]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function contasRecebiveisAplicar(PDO $pdo, array $chave, ?int $inter, int $baixa): int
{
    // Vinculo ausente nos dois sentidos ou titulo integralmente aberto, sem baixa ativa.
    $stmt = $pdo->prepare("UPDATE armazem_conciliacao_recebimentos r
        LEFT JOIN armazem_cr001 c ON c.EMPRESA=r.empresa_id AND c.CRCONTADOR=r.CRCONTADOR
        LEFT JOIN (
            SELECT recebimento_id, MIN(CRCONTADOR) AS cr, COUNT(*) AS qtd
            FROM armazem_cr001 WHERE EMPRESA=? AND recebimento_id>0 GROUP BY recebimento_id
        ) v ON v.recebimento_id=r.id
        SET r.containterm=?, r.contabaixa=?
        WHERE r.empresa_id=? AND r.origem=? AND r.CMCONTADOR=?
          AND r.data_recebimento IS NULL
          AND (r.status IN ('APROVADA','APROVADO','PROCESSADA','PENDENTE')
               OR (r.origem IN ('SIPAG_POS_COMERCIAL','SIPAG_POS_OUTROS') AND r.status='Transação Processada'))
          AND NOT (r.containterm <=> ? AND r.contabaixa <=> ?)
          AND (v.qtd IS NULL OR (v.qtd=1 AND v.cr=r.CRCONTADOR))
          AND (r.CRCONTADOR IS NULL OR (
              c.STATUS='AB' AND c.DTPAGTO IS NULL AND COALESCE(c.VLRPAGO,0)=0
              AND c.VLRRESTANTE=c.VLRPARCELA AND c.VLRRESTANTE>0
              AND (c.recebimento_id IS NULL OR c.recebimento_id=r.id)
              AND COALESCE(c.excluido_firebird,'N')<>'S'
              AND NOT EXISTS (SELECT 1 FROM armazem_cr003 b WHERE b.EMPRESA=c.EMPRESA
                  AND b.CRCONTADOR=c.CRCONTADOR AND COALESCE(b.excluido_firebird,'N')<>'S')
          ))");
    $stmt->execute(array_merge([$chave[0], $inter, $baixa], $chave, [$inter, $baixa]));
    return $stmt->rowCount();
}

function contasRecebiveisSalvar(PDO $pdo, int $empresa, int $usuario, array $dados): int
{
    $origem = $dados['origem'] ?? '';
    $cm = filter_var($dados['cm'] ?? '', FILTER_VALIDATE_INT);
    $versao = filter_var($dados['versao'] ?? '', FILTER_VALIDATE_INT);
    $baixa = filter_var($dados['contabaixa'] ?? '', FILTER_VALIDATE_INT);
    $inter = ($dados['containterm'] ?? null) === '' ? null : filter_var($dados['containterm'] ?? '', FILTER_VALIDATE_INT);
    $escopo = $dados['escopo'] ?? '';
    if ($empresa <= 0 || $usuario <= 0 || !is_string($origem) || trim($origem)==='' || $cm <= 0
        || $versao === false || $versao < 0 || !in_array($escopo, ['novos','abertos'], true)) {
        throw new DomainException('Configuração inválida. Atualize a página.');
    }
    $chave = [$empresa, $origem, $cm];
    $pdo->beginTransaction();
    try {
        $contas = contasRecebiveisDisponiveis($pdo, $empresa);
        if (!isset($contas[$baixa]) || ($inter !== null && !isset($contas[$inter])) || $inter === $baixa) {
            throw new DomainException('Selecione contas ativas e diferentes da empresa.');
        }
        $stmt = $pdo->prepare("SELECT versao, containterm, contabaixa FROM armazem_conciliacao_config_contas
            WHERE empresa_id=? AND origem=? AND CMCONTADOR=? FOR UPDATE");
        $stmt->execute($chave);
        $antes = $stmt->fetch(PDO::FETCH_ASSOC);
        if ((int)($antes['versao'] ?? 0) !== $versao) {
            throw new DomainException('Outra pessoa alterou esta configuração. Reabra a edição.');
        }
        if (!$antes) {
            $stmt = $pdo->prepare("SELECT 1 FROM armazem_conciliacao_recebimentos
                WHERE empresa_id=? AND origem=? AND CMCONTADOR=? LIMIT 1");
            $stmt->execute($chave);
            if (!$stmt->fetchColumn()) {
                throw new DomainException('Origem e CM não encontrados nesta empresa.');
            }
            $stmt = $pdo->prepare("INSERT INTO armazem_conciliacao_config_contas
                (containterm,contabaixa,empresa_id,origem,CMCONTADOR) VALUES (?,?,?,?,?)");
        } else {
            $stmt = $pdo->prepare("UPDATE armazem_conciliacao_config_contas SET containterm=?,contabaixa=?,versao=versao+1
                WHERE empresa_id=? AND origem=? AND CMCONTADOR=?");
        }
        $stmt->execute(array_merge([$inter, $baixa], $chave));
        $aplicar = $escopo === 'abertos';
        $total = $aplicar ? contasRecebiveisAplicar($pdo, $chave, $inter, $baixa) : 0;
        $stmt = $pdo->prepare("INSERT INTO armazem_conciliacao_config_historico
            (empresa_id,origem,CMCONTADOR,usuario_id,inter_anterior,baixa_anterior,containterm,contabaixa,aplicar_abertos,atualizados)
            VALUES (?,?,?,?,?,?,?,?,?,?)");
        $stmt->execute(array_merge($chave, [$usuario, $antes['containterm'] ?? null, $antes['contabaixa'] ?? null,
            $inter, $baixa, (int)$aplicar, $total]));
        $pdo->commit();
        return $total;
    } catch (Throwable $erro) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $erro;
    }
}
