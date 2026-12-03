<?php
require_once __DIR__ . '/ivb_producao_canal.php';

function ivbVendasAtivo(int $empresa): bool
{
    if ($empresa !== 1 || !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)
        || !ivbProducaoCanalHex(ivbProducaoHashVendas($empresa), 64)) {
        return false;
    }
    $marcador = ivbProducaoCaminhoPrivadoVendas('ivb-vendas-e1/manual.habilitado');
    return $marcador !== false && is_file($marcador);
}

function ivbVendasFila(callable $operacao, int $empresa): array
{
    return ivbProducaoCanalTransacao($operacao, $empresa, true);
}

function ivbVendasPedir(array &$estado, int $usuario, string $id, string $fim, array $config, array $revisao = []): array
{
    $fuso = new DateTimeZone('America/Sao_Paulo');
    $data = DateTimeImmutable::createFromFormat('!Y-m-d', $fim, $fuso);
    if ($usuario < 1 || !ivbProducaoCanalHex($id, 32) || !$data || $data->format('Y-m-d') !== $fim
        || $data > new DateTimeImmutable('today', $fuso) || ($config['IntegraAuto'] ?? '') !== 'N') {
        return [422, ['erro' => 'Pedido ou configuração de vendas inválido.']];
    }
    if (isset($estado['pedidos'][$id])) {
        return [409, ['erro' => 'Identificador já utilizado.']];
    }
    if (($estado['ativo'] ?? null) !== null || count($estado['pedidos'] ?? []) >= 128) {
        return [409, ['erro' => 'Há um lote em andamento ou aguardando conferência.']];
    }
    $trocas = [];
    if ($revisao) {
        $anterior = end($estado['pedidos']);
        if (!$anterior || $anterior['operador'] !== $usuario || $anterior['situacao'] !== 'concluido'
            || $anterior['id'] !== ($revisao['lote'] ?? null) || $anterior['fim'] !== $fim
            || $anterior['config'] !== $config || !is_string($revisao['substituto'] ?? null)
            || !preg_match('/^[0-9]{6}$/D', $revisao['substituto'])) {
            return [422, ['erro' => 'A revisão mudou ou o código do substituto é inválido.']];
        }
        foreach ($anterior['resultado']['pendencias'] ?? [] as $p) {
            if (is_int($p['origem'] ?? null) && (string)$p['origem'] === ($revisao['origem'] ?? null)
                && isset($p['produto']) && $p['produto'] !== $revisao['substituto']
                && in_array($p['motivo'] ?? null, ['saldo_insuficiente', 'saldo_indisponivel', 'produto_ausente'], true)) {
                $trocas[] = ['origem' => $p['origem'], 'produto' => $p['produto'], 'codigo' => $revisao['substituto']];
                break;
            }
        }
        if (!$trocas) { return [422, ['erro' => 'Venda não está pendente de produto.']]; }
    }
    $estado['pedidos'][$id] = ['id' => $id, 'operador' => $usuario, 'fim' => $fim,
        'config' => $config, 'trocas' => $trocas, 'situacao' => 'pendente'];
    $estado['ativo'] = $id;
    return [202, ['id' => $id]];
}

function ivbVendasRetirar(array &$estado): array
{
    $id = $estado['ativo'] ?? null;
    if ($id === null || ($estado['pedidos'][$id]['situacao'] ?? '') !== 'pendente') {
        return [200, ['pedido' => null]];
    }
    $pedido = $estado['pedidos'][$id];
    $estado['pedidos'][$id]['situacao'] = 'executando';
    return [200, ['pedido' => array_intersect_key($pedido, array_flip(['id', 'fim', 'config', 'trocas']))]];
}

function ivbVendasConcluir(array &$estado, array $recibo): array
{
    $id = $recibo['id'] ?? null;
    $resultado = $recibo['resultado'] ?? null;
    if (!ivbProducaoCanalHex($id, 32) || !is_array($resultado)
        || !in_array($resultado['situacao'] ?? '', ['concluido', 'conferencia'], true)
        || !is_int($resultado['integradas'] ?? null) || $resultado['integradas'] < 0 || $resultado['integradas'] > 100
        || !is_array($resultado['pendencias'] ?? null)) {
        return [422, ['erro' => 'Resultado inválido.']];
    }
    $pedido = $estado['pedidos'][$id] ?? [];
    if (isset($pedido['resultado'])) {
        return $pedido['resultado'] === $resultado ? [200, ['ok' => true]] : [409, ['erro' => 'Recibo divergente.']];
    }
    if (($estado['ativo'] ?? null) !== $id || ($pedido['situacao'] ?? '') !== 'executando') {
        return [409, ['erro' => 'Pedido não retirado.']];
    }
    $estado['pedidos'][$id]['resultado'] = $resultado;
    $estado['pedidos'][$id]['situacao'] = $resultado['situacao'];
    if ($resultado['situacao'] === 'concluido') {
        $estado['ativo'] = null;
    }
    return [200, ['ok' => true]];
}
