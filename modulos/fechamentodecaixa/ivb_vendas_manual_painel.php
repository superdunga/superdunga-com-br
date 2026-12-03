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
$ativoEmConferenciaVenda = false;
$previaEmAndamentoVenda = false;
try {
    if ($manualVendaAtivo) {
        [$ativoVenda, $ultimosVenda, $ultimoPedidoId, $ativoEmConferenciaVenda, $previaEmAndamentoVenda] = ivbVendasFila(static function ($estado) use ($usuarioIvb): array {
            $lista = array_filter(array_reverse($estado['pedidos'] ?? []), static function ($p) use ($usuarioIvb) {
                return $p['operador'] === $usuarioIvb;
            });
            $pedidos = $estado['pedidos'] ?? [];
            $ultimo = end($pedidos);
            $ativo = $estado['ativo'] ?? null;
            return [$ativo, array_slice($lista, 0, 10), $ultimo['id'] ?? null,
                ($pedidos[$ativo]['situacao'] ?? '') === 'conferencia', ($estado['ativo_previa'] ?? null) !== null];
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
    <?php if ($ativoEmConferenciaVenda): ?><p role="alert">Envios bloqueados: há um lote aguardando conferência. Consultas continuam disponíveis.</p><?php endif; ?>
    <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
        <div><label for="ivb-inicio-manual">Data inicial</label>
            <input class="form-control" type="date" id="ivb-inicio-manual" name="inicio"
                   value="<?= $escVenda($inicioVenda) ?>" min="<?= $escVenda($inicioVenda) ?>" max="<?= $hojeVenda ?>" required></div>
        <div><label for="ivb-fim-manual">Data final</label>
            <input class="form-control" type="date" id="ivb-fim-manual" name="fim"
                   value="<?= $hojeVenda ?>" min="<?= $escVenda($inicioVenda) ?>" max="<?= $hojeVenda ?>" required></div>
        <button class="btn btn-primary" name="integrar_vendas_manual" value="<?= bin2hex(random_bytes(16)) ?>"
                <?= !$manualVendaAtivo || !$filaVendaOk || !$configVendaOk || $previaEmAndamentoVenda
                    || ($ativoVenda !== null && !$ativoEmConferenciaVenda) ? 'disabled' : '' ?>>Consultar vendas</button>
    </form>
    <?php foreach ($ultimosVenda as $pedidoVenda): ?>
        <?php
        $inicioPedidoVenda = $pedidoVenda['config']['DataInicialVendas'] ?? '';
        $resultadoVenda = $pedidoVenda['resultado'] ?? null;
        $relatorioVenda = $resultadoVenda['relatorio'] ?? [];
        $confirmadasVenda = $relatorioVenda['vendas_confirmadas_auxiliar'] ?? null;
        $concluidoVenda = $pedidoVenda['situacao'] === 'concluido';
        $conferenciaVenda = $pedidoVenda['situacao'] === 'conferencia';
        $ePreviaVenda = ($pedidoVenda['modo'] ?? '') === 'previa';
        $linhasPreviaVenda = $resultadoVenda['previa_vendas'] ?? [];
        $podeUsarPrevia = $ePreviaVenda && $concluidoVenda && $configVendaOk && $inicioPedidoVenda >= $inicioVenda
            && !$previaEmAndamentoVenda && ($ativoVenda === null || $ativoEmConferenciaVenda)
            && $pedidoVenda['id'] === $ultimoPedidoId;
        $podeEnviarPrevia = $podeUsarPrevia && $ativoVenda === null;
        $formPreviaVenda = 'ivb-enviar-' . $pedidoVenda['id'];
        $qtAptasVenda = $relatorioVenda['aptas'] ?? null;
        $pendenciasPorVenda = array_column($resultadoVenda['pendencias'] ?? [], null, 'origem');
        $avisosPreviaVenda = [
            'intervalo_extenso' => 'O relatório excede o limite. Consulte um intervalo menor.',
            'dados_alterados' => 'Os dados das vendas selecionadas mudaram. Nenhuma venda deste envio foi gravada. Consulte novamente.',
            'consulta_falhou' => 'A consulta não foi concluída. Nenhum dado foi gravado no Firebird.',
        ];
        $etapasVenda = [
            'coleta' => 'Conexão ou seleção das vendas no principal',
            'planejamento' => 'Análise das vendas selecionadas',
            'preparacao_gravacao' => 'Preparação da gravação',
            'gravacao_auxiliar' => 'Gravação no auxiliar sem comprovante confirmado',
            'marcacao_principal' => 'Gravação confirmada no auxiliar; marcação não confirmada no principal',
        ];
        ?>
        <details class="mb-2" <?= $podeUsarPrevia ? 'open' : '' ?>>
            <summary><?= $ePreviaVenda ? 'Prévia' : 'Integração' ?> · <?php if ($inicioPedidoVenda !== ''): ?><?= $escVenda($inicioPedidoVenda) ?> a <?php endif; ?><?= $escVenda($pedidoVenda['fim']) ?> · <?= $escVenda($pedidoVenda['situacao']) ?>
                <?php if (!$ePreviaVenda && ($confirmadasVenda !== null || $concluidoVenda)): ?>
                    · <?= $confirmadasVenda !== null ? count($confirmadasVenda) : (int)$resultadoVenda['integradas'] ?> confirmadas no auxiliar
                <?php endif; ?>
            </summary>
            <?php if ($resultadoVenda !== null): ?>
                <dl class="row my-2">
                    <dt class="col-sm-5">Selecionadas no principal</dt><dd class="col-sm-7"><?= $escVenda($relatorioVenda['selecionadas'] ?? 'Não informado') ?></dd>
                    <dt class="col-sm-5">Aptas para gravação</dt><dd class="col-sm-7"><?= $escVenda($relatorioVenda['aptas'] ?? 'Não informado') ?></dd>
                    <?php if (!$ePreviaVenda): ?>
                    <dt class="col-sm-5">Confirmadas no Firebird auxiliar</dt><dd class="col-sm-7"><?= $escVenda($confirmadasVenda !== null
                        ? count($confirmadasVenda) : ($concluidoVenda ? $resultadoVenda['integradas'] : 'Sem confirmação')) ?></dd>
                    <?php endif; ?>
                    <?php if (isset($pedidoVenda['aptas_fora_do_envio'])): ?>
                        <dt class="col-sm-5">Aptas deixadas fora deste envio</dt><dd class="col-sm-7"><?= (int)$pedidoVenda['aptas_fora_do_envio'] ?></dd>
                    <?php endif; ?>
                    <dt class="col-sm-5">Pendências identificadas</dt><dd class="col-sm-7"><?= $qtAptasVenda !== null
                        ? (int)$relatorioVenda['selecionadas'] - $qtAptasVenda
                        : ($concluidoVenda && !isset($resultadoVenda['revisar_previa']) ? count($resultadoVenda['pendencias'] ?? []) : 'Não informado') ?></dd>
                </dl>
                <?php if ($confirmadasVenda): ?>
                    <p>Vendas gravadas no auxiliar (IDs do principal): <?= $escVenda(implode(', ', $confirmadasVenda)) ?></p>
                <?php endif; ?>
                <?php if ($conferenciaVenda): ?>
                    <p class="text-danger">
                        Etapa: <?= $escVenda($etapasVenda[$relatorioVenda['etapa'] ?? ''] ?? 'Não registrada neste lote') ?>.
                        Confira os dois bancos antes de reenviar.
                    </p>
                <?php endif; ?>
            <?php else: ?>
                <p class="my-2">Aguardando o relatório do agente.</p>
            <?php endif; ?>
            <?php if (isset($avisosPreviaVenda[$resultadoVenda['revisar_previa'] ?? ''])): ?>
                <p role="status" class="text-danger"><?= $escVenda($avisosPreviaVenda[$resultadoVenda['revisar_previa']]) ?></p>
            <?php endif; ?>
            <?php if ($linhasPreviaVenda): ?>
                <?php if ($podeEnviarPrevia && $qtAptasVenda > 0): ?>
                    <form id="<?= $escVenda($formPreviaVenda) ?>" method="post" action="?secao=vendas" class="mb-2">
                        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                        <input type="hidden" name="inicio" value="<?= $escVenda($inicioPedidoVenda) ?>">
                        <input type="hidden" name="fim" value="<?= $escVenda($pedidoVenda['fim']) ?>">
                        <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                        <input type="hidden" name="modo_vendas" value="gravar">
                        <button class="btn btn-primary btn-sm" name="integrar_vendas_manual"
                                value="<?= bin2hex(random_bytes(16)) ?>">Integrar vendas aptas selecionadas</button>
                    </form>
                <?php endif; ?>
                <div class="table-responsive mb-2">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th>Enviar</th><th>Venda</th><th>Item</th><th>Produto no principal</th><th>Qtd. original</th>
                            <th>Produto no auxiliar</th><th>Qtd. no auxiliar</th><th>Saldo no auxiliar</th><th>Situação</th></tr></thead>
                        <?php foreach ($linhasPreviaVenda as $vendaPrevia):
                            $envioApto = isset($vendaPrevia['hash']);
                            $itensPrevia = $vendaPrevia['itens'] ?: [[]];
                            $primeiroItem = true;
                            $pendentePrevia = $pendenciasPorVenda[$vendaPrevia['origem']] ?? [];
                        ?>
                            <tbody>
                            <?php foreach ($itensPrevia as $itemPrevia): ?>
                                <?php $sugestaoItem = isset($itemPrevia['produto']) && $itemPrevia['produto'] === ($pendentePrevia['produto'] ?? null)
                                    ? ($pendentePrevia['sugestao'] ?? []) : []; ?>
                                <tr>
                                    <?php if ($primeiroItem): ?>
                                        <td rowspan="<?= count($itensPrevia) ?>">
                                            <?php if ($podeEnviarPrevia && $envioApto): ?>
                                                <input class="form-check-input" type="checkbox" form="<?= $escVenda($formPreviaVenda) ?>"
                                                       name="vendas[]" value="<?= (int)$vendaPrevia['origem'] ?>"
                                                       aria-label="Enviar venda <?= (int)$vendaPrevia['origem'] ?>"
                                                       <?= $qtAptasVenda <= 100 ? 'checked' : '' ?>>
                                            <?php else: ?>—<?php endif; ?>
                                        </td>
                                        <th scope="rowgroup" rowspan="<?= count($itensPrevia) ?>"><?= (int)$vendaPrevia['origem'] ?></th>
                                    <?php endif; ?>
                                    <td><?= $escVenda($itemPrevia['item'] ?? '—') ?></td>
                                    <td><?= $escVenda($itemPrevia['produto'] ?? '—') ?></td>
                                    <td><?= $escVenda($itemPrevia['quantidade'] ?? '—') ?></td>
                                    <td class="<?= !empty($itemPrevia['produto_alterado']) ? 'table-warning fw-bold' : '' ?>">
                                        <?= $escVenda($itemPrevia['produto_auxiliar'] ?? '—') ?>
                                        <?php if (!empty($itemPrevia['produto_alterado'])): ?> · Substituído<?php endif; ?>
                                        <?php if (isset($sugestaoItem['codigo'])): ?>
                                            <span class="d-block fw-semibold">Sugestão: <?= $escVenda($sugestaoItem['codigo']) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="<?= !empty($itemPrevia['quantidade_alterada']) ? 'table-warning fw-bold' : '' ?>">
                                        <?= $escVenda($itemPrevia['quantidade_auxiliar'] ?? '—') ?>
                                        <?php if (!empty($itemPrevia['quantidade_alterada'])): ?> · Ajustada<?php endif; ?>
                                    </td>
                                    <td><?= $escVenda($itemPrevia['saldo'] ?? $sugestaoItem['saldo'] ?? '—') ?></td>
                                    <?php if ($primeiroItem): ?>
                                        <td rowspan="<?= count($itensPrevia) ?>"><?= $envioApto ? 'Apta' : 'Pendente' ?></td>
                                    <?php endif; ?>
                                </tr>
                                <?php $primeiroItem = false; ?>
                            <?php endforeach; ?>
                            </tbody>
                        <?php endforeach; ?>
                    </table>
                </div>
            <?php endif; ?>
            <?php if (isset($pedidoVenda['ajuste_solicitado'])): $ajusteVenda = $pedidoVenda['ajuste_solicitado']; ?>
                <div>Ajuste informado:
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
                <?php if ($podeUsarPrevia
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
                                value="<?= bin2hex(random_bytes(16)) ?>">Conferir substituto</button>
                    </form>
                <?php endif; ?>
            <?php endforeach; ?>
        </details>
    <?php endforeach; ?>
</section>
