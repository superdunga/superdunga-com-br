<?php
declare(strict_types=1);

function ivbMonitorEmpresa(int $empresa): bool
{
    $lista = getenv('IVB_EMPRESAS_HABILITADAS');
    return $empresa > 0 && in_array((string)$empresa, explode(',', $lista === false ? '1' : $lista), true);
}

function ivbMonitorInforme($dados): bool
{
    if (!is_array($dados) || array_diff_key($dados, array_flip(['estado', 'caminho']))
        || !isset($dados['estado'])) {
        return false;
    }
    if ($dados['estado'] === 'falha') {
        return !array_key_exists('caminho', $dados);
    }
    return $dados['estado'] === 'ok' && is_string($dados['caminho'] ?? null)
        && strlen($dados['caminho']) <= 512
        && preg_match('~^(?:[A-Za-z]:[\\\\/]|/(?!/))[^\x00-\x1f\x7f<>"|?*:]+$~uD', $dados['caminho']) === 1;
}

function ivbMonitorRegistrar(PDO $pdo, int $empresa, string $lado, string $token, array $dados): bool
{
    if (!ivbMonitorEmpresa($empresa) || !in_array($lado, ['principal','auxiliar'], true)
        || !preg_match('/^[a-f0-9]{64}$/D', $token) || !ivbMonitorInforme($dados)) {
        return false;
    }
    $hash = hash('sha256', $token);
    $stmt = $pdo->prepare('SELECT verificador FROM ivb_monitor_conexoes WHERE empresa_id=? AND lado=?');
    $stmt->execute([$empresa, $lado]);
    $salvo = $stmt->fetchColumn();
    if (!is_string($salvo) || !hash_equals($salvo, $hash)) {
        return false;
    }
    // A failed probe must not replace the last confirmed path. Never trust the agent's clock.
    $stmt = $pdo->prepare('UPDATE ivb_monitor_conexoes SET estado=?, caminho=COALESCE(?, caminho),
        recebido_utc=UTC_TIMESTAMP() WHERE empresa_id=? AND lado=? AND verificador=?');
    $stmt->execute([$dados['estado'], $dados['caminho'] ?? null, $empresa, $lado, $hash]);
    return true;
}

function ivbMonitorEstados(PDO $pdo, int $empresa, int $agora): array
{
    $vazio = ['estado'=>'nao_configurado', 'recebido'=>null, 'caminho'=>null];
    $res = ['principal'=>$vazio, 'auxiliar'=>$vazio];
    $stmt = $pdo->prepare('SELECT lado, estado, recebido_utc, caminho FROM ivb_monitor_conexoes WHERE empresa_id=?');
    $stmt->execute([$empresa]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (!isset($res[$row['lado']])) {
            continue;
        }
        if ($row['recebido_utc'] === null) {
            $res[$row['lado']]['estado'] = 'aguardando';
            continue;
        }
        $hora = new DateTimeImmutable($row['recebido_utc'], new DateTimeZone('UTC'));
        $res[$row['lado']] = [
            'estado' => $agora - $hora->getTimestamp() > 600 ? 'sem_comunicacao' : $row['estado'],
            'recebido' => $hora->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i:s'),
            'caminho' => $row['caminho'],
        ];
    }
    return $res;
}
