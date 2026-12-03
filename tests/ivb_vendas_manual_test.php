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
    $hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
    $fim = $hoje->format('Y-m-d');
    $inicio = $hoje->modify('-1 day')->format('Y-m-d');
    $minimo = $hoje->modify('-2 days')->format('Y-m-d');
    $config = ['IntegraAuto' => 'N', 'DataInicialVendas' => $minimo];
    $estado = [];
    foreach ([[$fim, $inicio], ['2026-02-30', $fim], [$hoje->modify('-3 days')->format('Y-m-d'), $fim],
              [$inicio, $hoje->modify('+1 day')->format('Y-m-d')]] as [$i, $f]) {
        conferirVendasManual(422, ivbVendasPedir($estado, 7, $codigo, $i, $f, $config)[0]);
        conferirVendasManual([], $estado);
    }
    $diaUnico = [];
    conferirVendasManual(202, ivbVendasPedir($diaUnico, 7, $codigo, $fim, $fim, $config)[0]);
    $pedir = static function (&$estado) use ($codigo, $inicio, $fim, $config) {
        return ivbVendasPedir($estado, 7, $codigo, $inicio, $fim, $config);
    };
    conferirVendasManual(202, ivbVendasFila($pedir, 1)[0]);
    conferirVendasManual(409, ivbVendasFila($pedir, 1)[0]);
    $pedido = ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido'];
    conferirVendasManual($codigo, $pedido['id']);
    conferirVendasManual($inicio, $pedido['config']['DataInicialVendas']);
    conferirVendasManual($fim, $pedido['fim']);
    conferirVendasManual(null, ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido']);
    $recibo = ['id' => $codigo, 'resultado' => ['situacao' => 'concluido', 'integradas' => 0,
        'pendencias' => [['origem' => 42, 'produto' => '000001', 'motivo' => 'saldo_insuficiente',
            'itens_ajustaveis' => [['item' => 1, 'quantidade' => '0.5'], ['item' => 2, 'quantidade' => '0.25']]]]]];
    $concluir = static function (&$estado) use ($recibo) { return ivbVendasConcluir($estado, $recibo); };
    conferirVendasManual(200, ivbVendasFila($concluir, 1)[0]);
    conferirVendasManual(200, ivbVendasFila($concluir, 1)[0]);
    $revisao = ['lote' => $codigo, 'origem' => '42', 'substituto' => '000002', 'quantidades_auxiliares' => [1 => '1', 2 => '2']];
    $novo = str_repeat('b', 32);
    conferirVendasManual(422, ivbVendasFila(static function (&$estado) use ($novo, $minimo, $fim, $config, $revisao) {
        return ivbVendasPedir($estado, 7, $novo, $minimo, $fim, $config, $revisao);
    }, 1)[0]);
    foreach ([[1 => '1'], [1 => '0.5', 2 => '2'], [1 => '1', 2 => '2', 3 => '3']] as $qtd) {
        conferirVendasManual(422, ivbVendasFila(static function (&$estado) use ($novo, $inicio, $fim, $config, $revisao, $qtd) {
            return ivbVendasPedir($estado, 7, $novo, $inicio, $fim, $config, array_replace($revisao, ['quantidades_auxiliares' => $qtd]));
        }, 1)[0]);
    }
    conferirVendasManual(202, ivbVendasFila(static function (&$estado) use ($novo, $inicio, $fim, $config, $revisao) {
        return ivbVendasPedir($estado, 7, $novo, $inicio, $fim, $config, $revisao);
    }, 1)[0]);
    conferirVendasManual([1 => '1', 2 => '2'], ivbVendasFila('ivbVendasRetirar', 1)[1]['pedido']['trocas'][0]['quantidades_auxiliares']);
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
