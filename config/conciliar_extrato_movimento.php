<?php
function conciliarExtratoComMovimento(PDO $pdo, int $empresaId, int $empresaExtratoId, int $cbcontadorSistema, int $usuarioId, int $extratoId, int $movcontador, string $tipoMatch = 'manual'): int
{
    if ($extratoId <= 0 || $movcontador <= 0) {
        throw new RuntimeException('Informe um match valido para conciliar.');
    }

    $stmtExtratoManual = $pdo->prepare("
        SELECT id, empresa_id, cbcontador, tipo, valor, conciliado, bnc001_movcontador
        FROM financeiro_extrato_bancario
        WHERE id = ?
          AND empresa_id = ?
        FOR UPDATE
    ");
    $stmtExtratoManual->execute([$extratoId, $empresaExtratoId]);
    $extratoManual = $stmtExtratoManual->fetch(PDO::FETCH_ASSOC);

    $stmtMovManual = $pdo->prepare("
        SELECT MOVCONTADOR, EMPRESA, CBCONTADOR, TIPOMOV, VALORMOV
        FROM armazem_bnc001
        WHERE MOVCONTADOR = ?
          AND EMPRESA = ?
          AND COALESCE(deletado, 'N') <> 'S'
        FOR UPDATE
    ");
    $stmtMovManual->execute([$movcontador, $empresaId]);
    $movManual = $stmtMovManual->fetch(PDO::FETCH_ASSOC);

    if (!$extratoManual || !$movManual) {
        throw new RuntimeException('Lancamento nao encontrado para esta empresa.');
    }

    if (($extratoManual['conciliado'] ?? 'N') === 'S' || !empty($extratoManual['bnc001_movcontador'])) {
        return 0;
    }

    if ($cbcontadorSistema > 0 && (int)$movManual['CBCONTADOR'] !== $cbcontadorSistema) {
        throw new RuntimeException('A conta bancaria do sistema nao confere com a conta selecionada.');
    }

    if ((string)$extratoManual['tipo'] !== (string)$movManual['TIPOMOV']) {
        throw new RuntimeException('O D/C do extrato e do sistema nao confere.');
    }

    if (abs(abs((float)$extratoManual['valor']) - abs((float)$movManual['VALORMOV'])) >= 0.01) {
        throw new RuntimeException('O valor do extrato e do sistema nao confere.');
    }

    $stmtMovJaConciliado = $pdo->prepare("
        SELECT COUNT(*)
        FROM financeiro_extrato_bancario
        WHERE bnc001_empresa = ?
          AND bnc001_movcontador = ?
          AND conciliado = 'S'
    ");
    $stmtMovJaConciliado->execute([$empresaId, $movcontador]);

    if ((int)$stmtMovJaConciliado->fetchColumn() > 0) {
        throw new RuntimeException('Este lancamento do sistema ja esta conciliado com outro extrato.');
    }

    $stmtUpdateManual = $pdo->prepare("
        UPDATE financeiro_extrato_bancario
        SET conciliado = 'S',
            bnc001_empresa = ?,
            bnc001_movcontador = ?
        WHERE id = ?
          AND empresa_id = ?
          AND conciliado = 'N'
          AND bnc001_movcontador IS NULL
    ");
    $stmtUpdateManual->execute([$empresaId, $movcontador, $extratoId, $empresaExtratoId]);

    if ($stmtUpdateManual->rowCount() <= 0) {
        return 0;
    }

    $stmtLogManual = $pdo->prepare("
        INSERT INTO financeiro_extrato_conciliacoes_log
            (empresa_id, cbcontador, extrato_id, movcontador, tipo_match, usuario_id)
        VALUES (?, ?, ?, ?, ?, ?)
    ");
    $stmtLogManual->execute([$empresaId, (int)$movManual['CBCONTADOR'], $extratoId, $movcontador, $tipoMatch, $usuarioId]);

    return 1;
}
