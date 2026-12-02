<?php
declare(strict_types=1);

// A provisioned company gets a second, read-only preview queue. Published jobs keep priority.
function ivbPreviaLocalOperador(): bool
{
    return PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true)
        && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__DIR__ . '/integracao_vendas.php')
        && isset($_GET['previa']);
}

function ivbPreviaCanalPdo(): PDO
{
    global $pdo_master;
    if (!($pdo_master instanceof PDO)) {
        require __DIR__ . '/../../config/conexao.php';
    }
    return $pdo_master;
}

function ivbPreviaCanalSql(PDO $db, int $empresa, callable $operacao, string $somente = ''): ?array
{
    $sql = 'SELECT estado FROM ivb_previa_fila_leitura WHERE empresa_id=?';
    $params = [$empresa];
    if ($somente !== '') {
        $sql .= ' AND situacao=?';
        $params[] = $somente;
    }
    $db->beginTransaction();
    try {
        $q = $db->prepare($sql . ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
        $q->execute($params);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) { $db->commit(); return null; }
        $estado = $row['estado'] === null ? null : json_decode($row['estado'], true, 32);
        if ($row['estado'] !== null && (!is_array($estado) || ($estado['empresa'] ?? null) !== $empresa)) {
            throw new RuntimeException('Estado da fila de leitura invalido.');
        }
        $agora = time();
        $alterar = false;
        if ($estado && $estado['expira'] <= $agora) { $estado = null; $alterar = true; }
        $resposta = $operacao($estado, $agora, $alterar);
        if ($alterar) {
            if ($estado !== null) { $estado['empresa'] = $empresa; }
            $json = $estado === null ? null : json_encode($estado, JSON_UNESCAPED_UNICODE);
            if ($json === false || ($json !== null && strlen($json) > IVB_PREVIA_MAX_BYTES + 65536)) {
                throw new RuntimeException('Resultado da previa invalido.');
            }
            $q = $db->prepare('UPDATE ivb_previa_fila_leitura SET estado=?, situacao=? WHERE empresa_id=?');
            $q->execute([$json, $estado['situacao'] ?? 'livre', $empresa]);
        }
        $db->commit();
        return $resposta;
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        throw $e;
    }
}

function ivbPreviaFilaRoteada(callable $operacao, int $empresa): array
{
    if (ivbPreviaLocalOperador()) {
        $res = ivbPreviaCanalSql(ivbPreviaCanalPdo(), $empresa, $operacao);
        if ($res !== null) { return $res; }
    }
    $original = ivbPreviaFilaPrivada($operacao, $empresa);
    $acao = $_GET['acao'] ?? '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST'
        || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__DIR__ . '/ivb_previa_agente.php')
        || !(($acao === 'retirar' && $original[0] === 200 && array_key_exists('pedido', $original[1]) && $original[1]['pedido'] === null)
          || ($acao === 'concluir' && $original[0] === 409))) {
        return $original;
    }
    // Agent authentication has already succeeded in ivb_previa_agente.php.
    try {
        return ivbPreviaCanalSql(ivbPreviaCanalPdo(), $empresa, $operacao,
            $acao === 'retirar' ? 'pendente' : 'consultando') ?? $original;
    } catch (Throwable $e) {
        error_log('IVB: fila compartilhada de leitura indisponivel (' . get_class($e) . ').');
        // A failed delivery must be retried, not mistaken for an expired job.
        return $acao === 'concluir' ? [503, ['erro'=>'Fila de leitura indisponivel.']] : $original;
    }
}
