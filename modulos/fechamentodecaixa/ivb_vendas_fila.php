<?php
require_once __DIR__ . '/ivb_producao_canal.php';

function ivbVendasAtivo(int $empresa): bool
{
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)
        || !ivbProducaoCanalHex(ivbProducaoHashVendas($empresa), 64)) {
        return false;
    }
    if ($empresa === 1) {
        $marcador = ivbProducaoCaminhoPrivadoVendas('ivb-vendas-e1/manual.habilitado');
        return $marcador !== false && is_file($marcador);
    }
    $dir = ivbProducaoPastaVendas($empresa);
    return $dir !== false && !is_link($dir . '/manual.habilitado') && is_file($dir . '/manual.habilitado');
}

function ivbVendasFila(callable $operacao, int $empresa): array
{
    return ivbProducaoCanalTransacao($operacao, $empresa, true);
}

function ivbVendasDataValida($data, DateTimeZone $fuso): bool
{
    if (!is_string($data) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $data)) {
        return false;
    }
    $convertida = DateTimeImmutable::createFromFormat('!Y-m-d', $data, $fuso);
    return $convertida !== false && $convertida->format('Y-m-d') === $data;
}

function ivbVendasMotivoPermiteSubstituto($motivo): bool
{
    return in_array($motivo, ['saldo_insuficiente', 'saldo_indisponivel', 'produto_ausente', 'unidade_incompativel',
        'substituto_ausente', 'ajuste_quantidade_invalido', 'ajuste_quantidade_indisponivel'], true);
}

function ivbVendasPedir(array &$estado, int $usuario, string $id, string $inicio, string $fim, array $config, array $revisao = []): array
{
    $fuso = new DateTimeZone('America/Sao_Paulo');
    $minimo = $config['DataInicialVendas'] ?? null;
    if ($usuario < 1 || !ivbProducaoCanalHex($id, 32) || !ivbVendasDataValida($minimo, $fuso)
        || ($config['IntegraAuto'] ?? '') !== 'N') {
        return [422, ['erro' => 'Pedido ou configuração de vendas inválido.']];
    }
    if (!ivbVendasDataValida($inicio, $fuso) || !ivbVendasDataValida($fim, $fuso)
        || $inicio < $minimo || $fim < $inicio || $fim > (new DateTimeImmutable('today', $fuso))->format('Y-m-d')) {
        return [422, ['erro' => 'Informe um intervalo válido, a partir da data inicial configurada e até hoje.']];
    }
    $config['DataInicialVendas'] = $inicio;
    if (isset($estado['pedidos'][$id])) {
        return [409, ['erro' => 'Identificador já utilizado.']];
    }
    if (($estado['ativo'] ?? null) !== null || count($estado['pedidos'] ?? []) >= 128) {
        return [409, ['erro' => 'Há um lote em andamento ou aguardando conferência.']];
    }
    $trocas = [];
    $ajuste = null;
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
                && ivbVendasMotivoPermiteSubstituto($p['motivo'] ?? null)) {
                $troca = ['origem' => $p['origem'], 'produto' => $p['produto'], 'codigo' => $revisao['substituto']];
                $quantidades = $revisao['quantidades_auxiliares'] ?? [];
                if (!is_array($quantidades) || count($quantidades) > 100) {
                    return [422, ['erro' => 'Quantidades do auxiliar inválidas.']];
                }
                $quantidades = array_filter($quantidades, static function ($q) { return $q !== ''; });
                if ($quantidades) {
                    $originais = array_column($p['itens_ajustaveis'] ?? [], 'quantidade', 'item');
                    if (array_diff_key($originais, $quantidades) || array_diff_key($quantidades, $originais)) {
                        return [422, ['erro' => 'O ajuste só aceita as quantidades dos itens fracionados indicados.']];
                    }
                    foreach ($quantidades as $q) {
                        if (!is_string($q) || !preg_match('/^[1-9][0-9]{0,8}$/D', $q)) {
                            return [422, ['erro' => 'Informe uma quantidade inteira positiva para cada item.']];
                        }
                    }
                    $troca['quantidades_auxiliares'] = $quantidades;
                    $ajuste = $troca + ['quantidades_originais' => $originais];
                }
                $trocas[] = $troca;
                break;
            }
        }
        if (!$trocas) { return [422, ['erro' => 'Venda não está pendente de produto.']]; }
    }
    $estado['pedidos'][$id] = ['id' => $id, 'operador' => $usuario, 'fim' => $fim,
        'config' => $config, 'trocas' => $trocas, 'situacao' => 'pendente'];
    if ($ajuste !== null) { $estado['pedidos'][$id]['ajuste_solicitado'] = $ajuste; }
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
