<?php
$escVenda = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$avisoVenda = $_SESSION['ivb_empresas'][$empresaId]['aviso_vendas'] ?? '';
unset($_SESSION['ivb_empresas'][$empresaId]['aviso_vendas']);
$hojeVenda = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
$manualVendaAtivo = ivbVendasAtivo($empresaId);
$filaVendaOk = true;
$ultimosVenda = [];
$ativoVenda = null;
$ultimoPedidoId = null;
try {
    if ($manualVendaAtivo) {
        [$ativoVenda, $ultimosVenda, $ultimoPedidoId] = ivbVendasFila(static function ($estado) use ($usuarioIvb): array {
            $lista = array_filter(array_reverse($estado['pedidos'] ?? []), static function ($p) use ($usuarioIvb) {
                return $p['operador'] === $usuarioIvb;
            });
            $pedidos = $estado['pedidos'] ?? [];
            $ultimo = end($pedidos);
            return [$estado['ativo'] ?? null, array_slice($lista, 0, 10), $ultimo['id'] ?? null];
        }, $empresaId);
    }
} catch (Throwable $erro) {
    $filaVendaOk = false;
}
?>
<section aria-labelledby="ivb-venda-manual">
    <h2 id="ivb-venda-manual" class="h5">Integração de vendas</h2>
    <?php if ($avisoVenda !== ''): ?><p role="status"><?= $escVenda($avisoVenda) ?></p><?php endif; ?>
    <?php if (!$manualVendaAtivo): ?><p role="status">Execução manual de vendas desabilitada.</p><?php endif; ?>
    <?php if (!$filaVendaOk): ?><p role="alert">Fila de vendas indisponível.</p><?php endif; ?>
    <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
        <div><label for="ivb-fim-manual">Vendas até</label>
            <input class="form-control" type="date" id="ivb-fim-manual" name="fim"
                   value="<?= $hojeVenda ?>" max="<?= $hojeVenda ?>" required></div>
        <button class="btn btn-primary" name="integrar_vendas_manual" value="<?= bin2hex(random_bytes(16)) ?>"
                <?= !$manualVendaAtivo || !$filaVendaOk || $ativoVenda !== null ? 'disabled' : '' ?>>Integrar vendas</button>
    </form>
    <?php foreach ($ultimosVenda as $pedidoVenda): ?>
        <details class="mb-2">
            <summary><?= $escVenda($pedidoVenda['fim']) ?> · <?= $escVenda($pedidoVenda['situacao']) ?>
                <?php if (isset($pedidoVenda['resultado'])): ?> · <?= (int)$pedidoVenda['resultado']['integradas'] ?> integradas<?php endif; ?>
            </summary>
            <?php foreach ($pedidoVenda['resultado']['pendencias'] ?? [] as $pendenciaVenda): ?>
                <div>Venda <?= $escVenda($pendenciaVenda['origem'] ?? '') ?> · <?= $escVenda($pendenciaVenda['produto'] ?? '') ?>
                    · <?= $escVenda($pendenciaVenda['motivo'] ?? '') ?>
                    <?php if (isset($pendenciaVenda['sugestao']['codigo'])): ?>
                        · Sugestão: <?= $escVenda($pendenciaVenda['sugestao']['codigo']) ?>
                    <?php endif; ?>
                </div>
                <?php if ($ativoVenda === null && $pedidoVenda['id'] === $ultimoPedidoId
                    && isset($pendenciaVenda['produto']) && in_array($pendenciaVenda['motivo'] ?? '',
                        ['saldo_insuficiente', 'saldo_indisponivel', 'produto_ausente'], true)): ?>
                    <form method="post" action="?secao=vendas" class="d-flex gap-2 mb-2">
                        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                        <input type="hidden" name="fim" value="<?= $escVenda($pedidoVenda['fim']) ?>">
                        <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                        <input type="hidden" name="origem" value="<?= (int)$pendenciaVenda['origem'] ?>">
                        <input class="form-control form-control-sm" name="substituto" aria-label="Código do substituto"
                               pattern="[0-9]{6}" maxlength="6" value="<?= $escVenda($pendenciaVenda['sugestao']['codigo'] ?? '') ?>" required>
                        <button class="btn btn-outline-primary btn-sm" name="integrar_vendas_manual"
                                value="<?= bin2hex(random_bytes(16)) ?>">Integrar venda com substituto</button>
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>
        </details>
    <?php endforeach; ?>
</section>
