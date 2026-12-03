<?php
$escVenda = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$avisoVenda = $_SESSION['ivb_empresas'][$empresaId]['aviso_vendas'] ?? '';
unset($_SESSION['ivb_empresas'][$empresaId]['aviso_vendas']);
$fusoVenda = new DateTimeZone('America/Sao_Paulo');
$hojeVenda = (new DateTimeImmutable('today', $fusoVenda))->format('Y-m-d');
$inicioVenda = '';
$configVendaOk = false;
require_once __DIR__ . '/ivb_configuracao.php';
try {
    $padraoVenda = ivbConfigPadroes(ivbConfigDefinicao($empresaId)['ivb']);
    $configVenda = array_replace($padraoVenda, ivbConfigCarregar($pdo_master, $empresaId));
    if (ivbVendasDataValida($configVenda['DataInicialVendas'] ?? null, $fusoVenda)) {
        $inicioVenda = $configVenda['DataInicialVendas'];
        $configVendaOk = $inicioVenda <= $hojeVenda;
    }
} catch (Throwable $erro) {
    $configVendaOk = false;
}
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
    <?php if (!$configVendaOk): ?><p role="alert">Data inicial da configuração indisponível ou posterior a hoje.</p><?php endif; ?>
    <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
        <div><label for="ivb-inicio-manual">Data inicial</label>
            <input class="form-control" type="date" id="ivb-inicio-manual" name="inicio"
                   value="<?= $escVenda($inicioVenda) ?>" min="<?= $escVenda($inicioVenda) ?>" max="<?= $hojeVenda ?>" required></div>
        <div><label for="ivb-fim-manual">Data final</label>
            <input class="form-control" type="date" id="ivb-fim-manual" name="fim"
                   value="<?= $hojeVenda ?>" min="<?= $escVenda($inicioVenda) ?>" max="<?= $hojeVenda ?>" required></div>
        <button class="btn btn-primary" name="integrar_vendas_manual" value="<?= bin2hex(random_bytes(16)) ?>"
                <?= !$manualVendaAtivo || !$filaVendaOk || !$configVendaOk || $ativoVenda !== null ? 'disabled' : '' ?>>Integrar vendas</button>
    </form>
    <?php foreach ($ultimosVenda as $pedidoVenda): ?>
        <?php $inicioPedidoVenda = $pedidoVenda['config']['DataInicialVendas'] ?? ''; ?>
        <details class="mb-2">
            <summary><?php if ($inicioPedidoVenda !== ''): ?><?= $escVenda($inicioPedidoVenda) ?> a <?php endif; ?><?= $escVenda($pedidoVenda['fim']) ?> · <?= $escVenda($pedidoVenda['situacao']) ?>
                <?php if (isset($pedidoVenda['resultado'])): ?> · <?= (int)$pedidoVenda['resultado']['integradas'] ?> integradas<?php endif; ?>
            </summary>
            <?php if (isset($pedidoVenda['ajuste_solicitado'])): $ajusteVenda = $pedidoVenda['ajuste_solicitado']; ?>
                <div><?= ($pedidoVenda['resultado']['integradas'] ?? 0) === 1 ? 'Ajuste aplicado' : 'Ajuste solicitado' ?>:
                    venda <?= $escVenda($ajusteVenda['origem']) ?> · <?= $escVenda($ajusteVenda['produto']) ?>
                    → <?= $escVenda($ajusteVenda['codigo']) ?>
                </div>
                <ul class="mb-2">
                    <?php foreach ($ajusteVenda['quantidades_auxiliares'] as $seqVenda => $novaQtdeVenda): ?>
                        <li>Item <?= $escVenda($seqVenda) ?>: <?= $escVenda($ajusteVenda['quantidades_originais'][$seqVenda]) ?> no principal,
                            <?= $escVenda($novaQtdeVenda) ?> no auxiliar</li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php foreach ($pedidoVenda['resultado']['pendencias'] ?? [] as $pendenciaVenda): ?>
                <div>Venda <?= $escVenda($pendenciaVenda['origem'] ?? '') ?> · <?= $escVenda($pendenciaVenda['produto'] ?? '') ?>
                    · <?= $escVenda($pendenciaVenda['motivo'] ?? '') ?>
                    <?php if (isset($pendenciaVenda['quantidade'])): ?> · Qtd. original: <?= $escVenda($pendenciaVenda['quantidade']) ?><?php endif; ?>
                    <?php if (isset($pendenciaVenda['motivo_revisao'])): ?> · <?= $escVenda($pendenciaVenda['motivo_revisao']) ?><?php endif; ?>
                    <?php if (isset($pendenciaVenda['sugestao']['codigo'])): ?>
                        · Sugestão: <?= $escVenda($pendenciaVenda['sugestao']['codigo']) ?>
                    <?php endif; ?>
                </div>
                <?php if ($configVendaOk && $inicioPedidoVenda >= $inicioVenda && $ativoVenda === null && $pedidoVenda['id'] === $ultimoPedidoId
                    && isset($pendenciaVenda['produto']) && ivbVendasMotivoPermiteSubstituto($pendenciaVenda['motivo'] ?? null)): ?>
                    <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mb-2">
                        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                        <input type="hidden" name="inicio" value="<?= $escVenda($inicioPedidoVenda) ?>">
                        <input type="hidden" name="fim" value="<?= $escVenda($pedidoVenda['fim']) ?>">
                        <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                        <input type="hidden" name="origem" value="<?= (int)$pendenciaVenda['origem'] ?>">
                        <label>Código do substituto
                            <input class="form-control form-control-sm" name="substituto"
                                   pattern="[0-9]{6}" maxlength="6" value="<?= $escVenda($pendenciaVenda['sugestao']['codigo'] ?? '') ?>" required>
                        </label>
                        <?php foreach ($pendenciaVenda['itens_ajustaveis'] ?? [] as $itemVenda): ?>
                            <label>Qtd. no auxiliar (item <?= (int)$itemVenda['item'] ?>)
                                <input class="form-control form-control-sm" name="quantidades_auxiliares[<?= (int)$itemVenda['item'] ?>]"
                                       type="text" inputmode="numeric" pattern="[1-9][0-9]{0,8}" maxlength="9">
                            </label>
                        <?php endforeach; ?>
                        <button class="btn btn-outline-primary btn-sm" name="integrar_vendas_manual"
                                value="<?= bin2hex(random_bytes(16)) ?>">Integrar venda com substituto</button>
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>
        </details>
    <?php endforeach; ?>
</section>
