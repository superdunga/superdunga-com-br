<?php
// Run each request in its own process: the endpoint sets the response status.
$rota = __DIR__ . '/../modulos/fechamentodecaixa/ivb_producao_agente.php';
$vendas = str_repeat('a', 64);
$principal = str_repeat('b', 64);
$auxiliar = str_repeat('c', 64);
$vendas5 = str_repeat('d', 64);
$casos = [
    ['conferir_vendas', '1', 'on', 'POST', $vendas, 200, ['ok' => true, 'empresa' => 1, 'fila_consultada' => false]],
    ['conferir_vendas', '1', 'on', 'POST', $principal, 403, null],
    ['conferir_vendas', '1', 'on', 'POST', $auxiliar, 403, null],
    ['conferir_vendas', '1', 'off', 'POST', $vendas, 404, null],
    ['conferir_vendas', '2', 'on', 'POST', $vendas, 404, null],
    ['conferir_vendas', '5', 'on', 'POST', $vendas, 403, null],
    ['conferir_vendas', '1', 'on', 'POST', $vendas5, 403, null],
    ['conferir_vendas', '5', 'on', 'POST', $vendas5, 200, ['ok' => true, 'empresa' => 5, 'fila_consultada' => false]],
    ['retirar_vendas', '5', 'on', 'POST', $vendas5, 403, null],
    ['conferir_vendas', '1', 'on', 'GET', $vendas, 405, null],
    ['retirar_vendas', '1', 'on', 'POST', $vendas, 403, null],
    ['retirar_vendas_v2', '1', 'on', 'POST', $vendas, 403, null],
    ['concluir_vendas', '1', 'on', 'POST', $vendas, 403, null],
    ['retirar', '1', 'on', 'POST', $vendas, 403, null],
    ['retirar', '1', 'on', 'GET', $principal, 405, null],
];

foreach ($casos as [$acao, $empresa, $https, $metodo, $token, $status, $corpo]) {
    $servidor = ['HTTPS' => $https, 'REQUEST_METHOD' => $metodo, 'HTTP_X_IVB_PRODUCAO_TOKEN' => $token];
    $config = ['IVB_EMPRESAS_HABILITADAS' => '1,2,5', 'IVB_E1_PRODUCAO_CANAL' => 'S',
        'IVB_E1_PRODUCAO_DISPARO_MANUAL' => 'S', 'IVB_E1_VENDAS_MANUAL' => 'N',
        'IVB_E1_VENDAS_TOKEN_SHA256' => hash('sha256', $vendas),
        'IVB_E5_VENDAS_TOKEN_SHA256' => hash('sha256', $vendas5),
        'IVB_E1_PRODUCAO_PRINCIPAL_SHA256' => hash('sha256', $principal),
        'IVB_E1_PRODUCAO_AUXILIAR_SHA256' => hash('sha256', $auxiliar)];
    $codigo = '$_GET=' . var_export(compact('acao', 'empresa'), true) . ';$_SERVER='
        . var_export($servidor, true) . ';foreach (' . var_export($config, true)
        . ' as $k=>$v) {putenv($k."=".$v);}ob_start(); require ' . var_export($rota, true)
        . ';echo json_encode([http_response_code(), json_decode(ob_get_clean(), true)]);';
    $processo = proc_open(escapeshellarg(PHP_BINARY), [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    if (!is_resource($processo)) { throw new RuntimeException('PHP indisponivel.'); }
    fwrite($pipes[0], '<?php ' . $codigo);
    fclose($pipes[0]);
    $resultado = json_decode(stream_get_contents($pipes[1]), true);
    fclose($pipes[1]);
    if (proc_close($processo) !== 0 || ($resultado[0] ?? null) !== $status
        || ($corpo !== null && ($resultado[1] ?? null) !== $corpo)) {
        throw new RuntimeException("Resposta inesperada: $acao $empresa $metodo; esperado $status.");
    }
}
echo "IVB Vendas: HTTPS, credencial exclusiva e fila protegida conferidos.\n";
