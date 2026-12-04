<?php
// Uma linha por empresa serializa retiradas e confirmacoes dos dois conectores.
function ivbVendaJson($valor): string
{
    $json = json_encode($valor);
    if ($json === false) { throw new RuntimeException('Estado de vendas invalido.'); }
    return $json;
}

function ivbVendaImportarEstado(PDO $db, int $empresa, array $estado): void
{
    $pedidos = $estado['pedidos'] ?? [];
    unset($estado['pedidos']);
    if ($empresa === 1 && (!empty($estado['ativo']) || !empty($estado['ativo_previa']))) {
        throw new RuntimeException('Conclua a conferencia do lote ativo antes da migracao.');
    }
    $db->beginTransaction();
    try {
        if ($empresa === 1) { $estado['historico_oculto'] = array_fill_keys(array_keys($pedidos), true); }
        $db->prepare('INSERT INTO ivb_vendas_fila(empresa,estado) VALUES(?,?)')->execute([$empresa,ivbVendaJson($estado)]);
        $q = $db->prepare('INSERT INTO ivb_vendas_pedidos(empresa,pedido,dados) VALUES(?,?,?)');
        foreach ($pedidos as $id => $p) {
            if (($p['id'] ?? null) !== $id || !ivbProducaoCanalHex($id,32)) { throw new RuntimeException('Pedido legado invalido.'); }
            $q->execute([$empresa,$id,ivbVendaJson($p)]);
        }
        $q = $db->prepare('SELECT pedido,dados FROM ivb_vendas_pedidos WHERE empresa=? ORDER BY ordem');
        $q->execute([$empresa]);
        foreach ($pedidos as $id=>$p) {
            $copia = $q->fetch(PDO::FETCH_ASSOC);
            if (!$copia || $copia['pedido'] !== $id || $copia['dados'] !== ivbVendaJson($p)) {
                throw new RuntimeException('Pedido ou recibo divergente na migracao.');
            }
        }
        if ($q->fetch()) { throw new RuntimeException('Pedido inesperado na migracao.'); }
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}

function ivbVendaGarantirMigracao(PDO $db, int $empresa): void
{
    $q = $db->prepare('SELECT 1 FROM ivb_vendas_fila WHERE empresa=?');
    $q->execute([$empresa]);
    if ($q->fetchColumn()) { return; }
    // A primeira leitura autenticada importa o legado sem retirar ou confirmar pedidos.
    ivbProducaoCanalTransacao(static function ($estado,$dir) use ($q,$empresa,$db) {
        $q->execute([$empresa]);
        if (!$q->fetchColumn()) {
            if ($empresa === 1 && !is_file($dir.'/vendas-manuais.json')) {
                throw new RuntimeException('Arquivo original da empresa 1 ausente.');
            }
            ivbVendaImportarEstado($db,$empresa,$estado);
        }
        return [];
    },$empresa,true);
}

function ivbVendaEstadoMysql(PDO $db, int $empresa, callable $operacao): array
{
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT estado FROM ivb_vendas_fila WHERE empresa=? FOR UPDATE');
        $q->execute([$empresa]);
        $raw = $q->fetchColumn();
        $estado = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($estado)) { throw new RuntimeException('Fila de vendas nao migrada.'); }
        $meta = $estado;
        $q = $db->prepare('SELECT pedido, dados FROM ivb_vendas_pedidos WHERE empresa=? ORDER BY ordem');
        $q->execute([$empresa]);
        $antes = [];
        while ($r = $q->fetch(PDO::FETCH_ASSOC)) {
            $p = json_decode($r['dados'], true);
            if (!is_array($p) || ($p['id'] ?? null) !== $r['pedido']) { throw new RuntimeException('Pedido invalido.'); }
            $antes[$r['pedido']] = $p;
        }
        $estado['pedidos'] = $antes;
        $resposta = $operacao($estado);
        $pedidos = $estado['pedidos'];
        unset($estado['pedidos']);
        if (array_diff_key($antes, $pedidos)) { throw new RuntimeException('Remocao de recibos nao permitida.'); }
        foreach ($pedidos as $id => $pedido) {
            if (isset($antes[$id]) && $antes[$id] === $pedido) { continue; }
            $dados = ivbVendaJson($pedido);
            if (isset($antes[$id])) {
                $db->prepare('UPDATE ivb_vendas_pedidos SET dados=? WHERE empresa=? AND pedido=?')->execute([$dados,$empresa,$id]);
            } else {
                $db->prepare('INSERT INTO ivb_vendas_pedidos(empresa,pedido,dados) VALUES(?,?,?)')->execute([$empresa,$id,$dados]);
            }
        }
        if ($meta !== $estado) {
            $db->prepare('UPDATE ivb_vendas_fila SET estado=? WHERE empresa=?')->execute([ivbVendaJson($estado),$empresa]);
        }
        $db->commit();
        return $resposta;
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
