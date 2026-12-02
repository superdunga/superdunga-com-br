<?php
require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_producao_canal.php';

function conferirDisparo($esperado, $recebido): void
{
    if ($esperado !== $recebido) {
        throw new RuntimeException(var_export([$esperado, $recebido], true));
    }
}

$agora = 1000;
$estado = [];
$aprovacao = ['operador' => 7, 'expira_em' => 1200, 'etapas' => []];
$fases = ['cadastros', 'compras_cte', 'vendas_aptas'];
foreach ($fases as $i => $fase) {
    $aprovacao['etapas'][$fase] = ['empresa' => 1, 'automatico' => false, 'fase' => $fase,
        'lote' => str_repeat('a', 32), 'tentativa' => str_repeat((string)$i, 32), 'plano' => str_repeat('b', 64)];
}

conferirDisparo(422, ivbProducaoCanalDisparar($estado, $aprovacao, 8, $agora)[0]);
conferirDisparo(422, ivbProducaoCanalDisparar($estado, $aprovacao, 7, 1200)[0]);
foreach ($fases as $i => $fase) {
    $cadastros = ['cadastros', 'compras_cte'];
    $vendas = ['vendas_aptas'];
    $faseDeVendas = $fase === 'vendas_aptas';
    $anterior = $estado;
    conferirDisparo(409, ivbProducaoCanalDisparar($estado, $aprovacao, 7, $agora, $faseDeVendas ? $cadastros : $vendas)[0]);
    conferirDisparo($anterior, $estado);
    conferirDisparo(201, ivbProducaoCanalDisparar($estado, $aprovacao, 7, $agora, $faseDeVendas ? $vendas : $cadastros)[0]);
    conferirDisparo($fase, $estado['pedido']['fase']);
    conferirDisparo(409, ivbProducaoCanalDisparar($estado, $aprovacao, 7, $agora)[0]);
    conferirDisparo(null, ivbProducaoCanalRetirar($estado, 'principal')[1]['pedido']);
    foreach (['auxiliar', 'principal'] as $lado) {
        $pedido = ivbProducaoCanalRetirar($estado, $lado)[1]['pedido'];
        conferirDisparo($lado, $pedido['lado']);
        $recibo = array_intersect_key($pedido, array_flip(['lote', 'tentativa', 'plano', 'lado']))
            + ['situacao' => 'confirmado', 'prova' => str_repeat('f', 64)];
        conferirDisparo(200, ivbProducaoCanalConfirmar($estado, $lado, $recibo)[0]);
    }
    $mudou = $aprovacao;
    $mudou['etapas']['vendas_aptas']['plano'] = str_repeat('e', 64);
    conferirDisparo(409, ivbProducaoCanalDisparar($estado, $mudou, 7, $agora)[0]);
}
conferirDisparo(409, ivbProducaoCanalDisparar($estado, $aprovacao, 7, $agora)[0]);
echo "IVB: disparo manual validado.\n";
