<?php
$raiz = sys_get_temp_dir() . '/ivb-vendas-' . bin2hex(random_bytes(8));
$site = $raiz . '/public_html/superdunga';
$mod = $site . '/modulos/fechamentodecaixa';
$privado = $raiz . '/.superdunga/secrets';
$fila = $privado . '/ivb-vendas-e1';
$marcador = $fila . '/manual.habilitado';
$hash = $privado . '/ivb-vendas-e1.sha256';
$codigo = str_repeat('a', 32);
$fontes = ['ivb_acesso.php', 'ivb_producao_canal.php', 'ivb_vendas_fila.php'];

function conferirVendasManual($esperado, $real): void
{
    if ($esperado !== $real) { throw new RuntimeException(var_export([$esperado, $real], true)); }
}

mkdir($mod, 0700, true);
mkdir($fila, 0700, true);
try {
    foreach ($fontes as $nome) { copy(__DIR__ . '/../modulos/fechamentodecaixa/' . $nome, $mod . '/' . $nome); }
    require $mod . '/ivb_vendas_fila.php';
    $_SERVER['DOCUMENT_ROOT'] = $site;
    $_SERVER['HTTPS'] = 'on';
    putenv('IVB_EMPRESAS_HABILITADAS=1,2');
    putenv('IVB_PRODUCAO_CANAL=N');
    putenv('IVB_E1_PRODUCAO_CANAL=N');
    putenv('IVB_VENDAS_TOKEN_SHA256');
    putenv('IVB_E1_VENDAS_TOKEN_SHA256');
    file_put_contents($hash, str_repeat('f', 64));
    conferirVendasManual(false, ivbVendasAtivo(1));
    touch($marcador);
    conferirVendasManual(false, ivbVendasAtivo(2));
    conferirVendasManual(true, ivbVendasAtivo(1));
    conferirVendasManual(null, ivbSecaoRequisitada(['cadastros' => 'Cadastros'], [], ['integrar_vendas_manual' => $codigo]));
    conferirVendasManual('vendas', ivbSecaoRequisitada(['vendas' => 'Vendas'], ['secao' => 'vendas'], ['integrar_vendas_manual' => $codigo]));
    $fim = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
    $pedir = static function (&$estado) use ($codigo, $fim) {
        return ivbVendasPedir($estado, 7, $codigo, $fim, ['IntegraAuto' => 'N']);
    };
    conferirVendasManual(202, ivbVendasFila($pedir, 1)[0]);
    conferirVendasManual(409, ivbVendasFila($pedir, 1)[0]);
    conferirVendasManual($codigo, ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido']['id']);
    conferirVendasManual(null, ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido']);
    $recibo = ['id' => $codigo, 'resultado' => ['situacao' => 'concluido', 'integradas' => 0, 'pendencias' => []]];
    $concluir = static function (&$estado) use ($recibo) { return ivbVendasConcluir($estado, $recibo); };
    conferirVendasManual(200, ivbVendasFila($concluir, 1)[0]);
    conferirVendasManual(200, ivbVendasFila($concluir, 1)[0]);
    unset($_SERVER['HTTPS']);
    conferirVendasManual(false, ivbVendasAtivo(1));
} finally {
    foreach (array_merge([$marcador, $hash, $fila . '/vendas-manuais.lock', $fila . '/vendas-manuais.json'],
                         array_map(static function ($nome) use ($mod) { return $mod . '/' . $nome; }, $fontes)) as $arquivo) {
        if (is_file($arquivo)) { unlink($arquivo); }
    }
    foreach ([$fila, $privado, $raiz . '/.superdunga', $mod, dirname($mod), $site, dirname($site), $raiz] as $pasta) { rmdir($pasta); }
}
echo "IVB Vendas: ativacao manual, acesso e recibo idempotente conferidos.\n";
