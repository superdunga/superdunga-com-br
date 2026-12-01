<?php
if (($empresaId ?? null) !== 1 || ($_SESSION['nivel'] ?? '') !== 'MASTER') {
    return;
}

$loteIvb = null;
// The first review uses the local audit snapshot; it is not a live integration.
if (PHP_SAPI === 'cli-server' && getenv('USERPROFILE')) {
    $arquivoLoteIvb = getenv('USERPROFILE') . '/Downloads/ivb_validacao_primeiro_lote.json';
    if (is_readable($arquivoLoteIvb)) {
        $conteudoLoteIvb = file_get_contents($arquivoLoteIvb, false, null, 0, 2 * 1024 * 1024);
        if (is_string($conteudoLoteIvb)) {
            $loteIvb = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $conteudoLoteIvb), true, 32);
        }
    }
    $arquivoSubstitutosIvb = dirname($arquivoLoteIvb) . '/ivb_validacao_com_substitutos.json';
    if (is_readable($arquivoSubstitutosIvb)) {
        $conteudoSubstitutosIvb = file_get_contents($arquivoSubstitutosIvb, false, null, 0, 2 * 1024 * 1024);
        $loteComSubstitutosIvb = is_string($conteudoSubstitutosIvb)
            ? json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $conteudoSubstitutosIvb), true, 32) : null;
        if (!empty($loteIvb['gerado_em']) && ($loteComSubstitutosIvb['gerado_em'] ?? null) === $loteIvb['gerado_em']
            && !empty($loteComSubstitutosIvb['substitutos_consultados_em'])) {
            $loteIvb = $loteComSubstitutosIvb;
        }
    }
}

$vendasLoteIvb = $loteIvb['vendas'] ?? null;
if (($loteIvb['empresa'] ?? null) !== 1 || ($loteIvb['somente_leitura'] ?? null) !== true
    || !is_array($vendasLoteIvb) || !is_array($loteIvb['notas'] ?? null)) {
    $vendasLoteIvb = null;
}
$rotulosDivergenciaIvb = [
    'saldo_insuficiente' => 'Saldo insuficiente',
    'produto_ausente' => 'Produto ausente no auxiliar',
    'saldo_indisponivel' => 'Saldo indisponível',
    'item_sem_codigo_ou_quantidade_valida' => 'Código ou quantidade inválida',
    'venda_sem_itens_ativos' => 'Venda sem itens ativos',
    'venda_auxiliar_sem_vinculo' => 'Possível venda direta no auxiliar',
];
$rotulosCorrespondenciaIvb = [
    'chave_nfce_igual' => 'Mesma chave NFC-e',
    'mesmo_dia_total_e_itens' => 'Mesmo dia, total e itens',
];
$parametrosSugestaoIvb = [];
foreach ($parametrosIvb['ivb']['Estoque e produtos'] ?? [] as [$chaveIvb, $rotuloIvb, $valorIvb]) {
    $parametrosSugestaoIvb[$chaveIvb] = $valorIvb;
}
$buscarSubstitutoIvb = ($parametrosSugestaoIvb['VerificarEstoque'] ?? null) === 'S'
    ? 'Buscar no auxiliar um substituto com saldo suficiente para a quantidade vendida.'
    : 'Revisar a substituição conforme a configuração do IVB.';
$sugestoesDivergenciaIvb = [
    'saldo_insuficiente' => $buscarSubstitutoIvb,
    'produto_ausente' => $buscarSubstitutoIvb,
    'saldo_indisponivel' => 'Reconsultar o estoque do auxiliar antes de sugerir um substituto.',
    'item_sem_codigo_ou_quantidade_valida' => 'Conferir o código e a quantidade no item original.',
    'venda_sem_itens_ativos' => 'Conferir os itens da venda original.',
];
$criteriosSubstitutoIvb = [
    'mesmo_grupo_faixa_preco' => 'Mesmo grupo e faixa de preço',
    'qualquer_grupo_faixa_preco' => 'Qualquer grupo na faixa de preço',
    'qualquer_grupo_com_saldo' => 'Qualquer grupo com saldo',
];
$catalogoCompletoIvb = is_array($loteIvb['catalogo_substitutos'] ?? null);
$auxiliarConferidoIvb = ($loteIvb['vendas_auxiliares_conferidas'] ?? false) === true;
$podeValidarIvb = $catalogoCompletoIvb && ($loteIvb['itens_lote_consultados'] ?? false) === true && $auxiliarConferidoIvb;
$catalogoSubstitutosIvb = $catalogoCompletoIvb ? $loteIvb['catalogo_substitutos'] : [];
$pendenciasIvb = [];
$cmsDivergenciaIvb = [];
$motivosDivergenciaIvb = [];
$linhasDivergenciaIvb = 0;
$vendasPossivelmenteDiretasIvb = 0;
foreach ($vendasLoteIvb ?? [] as $vendaIvb) {
    $suspeitasIvb = $vendaIvb['vendas_auxiliares_sem_vinculo'] ?? [];
    $temDivergenciaIvb = ($vendaIvb['situacao'] ?? '') === 'pendente_revisao' && !empty($vendaIvb['divergencias']);
    if (!$temDivergenciaIvb && !$suspeitasIvb) {
        continue;
    }
    $buscaIvb = [(string)$vendaIvb['venda']];
    $motivosVendaIvb = [];
    if ($suspeitasIvb) {
        $vendasPossivelmenteDiretasIvb++;
        $motivosVendaIvb['venda_auxiliar_sem_vinculo'] = true;
        $motivosDivergenciaIvb['venda_auxiliar_sem_vinculo'] = true;
        foreach ($suspeitasIvb as $suspeitaIvb) {
            $buscaIvb[] = (string)$suspeitaIvb['venda_auxiliar'];
        }
    }
    foreach ($vendaIvb['divergencias'] ?? [] as $itemIvb) {
        $candidatoIvb = $itemIvb['substituto_ivb'] ?? [];
        if (!$catalogoCompletoIvb && ($candidatoIvb['situacao'] ?? '') === 'encontrado'
            && !empty($candidatoIvb['codigo']) && (float)($candidatoIvb['saldo'] ?? 0) > 0) {
            $catalogoSubstitutosIvb[$candidatoIvb['codigo']] = [
                $candidatoIvb['codigo'], $candidatoIvb['descricao'] ?? '', $candidatoIvb['saldo'],
            ];
        }
        $buscaIvb[] = (string)($itemIvb['produto'] ?? '');
        $buscaIvb[] = (string)($itemIvb['descricao_auxiliar'] ?? '');
        $motivoIvb = array_key_exists($itemIvb['motivo'] ?? '', $rotulosDivergenciaIvb) ? $itemIvb['motivo'] : 'outro';
        $motivosVendaIvb[$motivoIvb] = true;
        $motivosDivergenciaIvb[$motivoIvb] = true;
        $linhasDivergenciaIvb++;
    }
    $vendaIvb['busca'] = implode(' ', $buscaIvb);
    $vendaIvb['motivos_filtro'] = implode(' ', array_keys($motivosVendaIvb));
    $pendenciasIvb[] = $vendaIvb;
    $cmsDivergenciaIvb[(string)$vendaIvb['cm']] = true;
}
ksort($cmsDivergenciaIvb, SORT_NATURAL);

$formatarNumeroIvb = static function ($valor): string {
    return is_numeric($valor) ? rtrim(rtrim(number_format((float)$valor, 8, ',', '.'), '0'), ',') : '—';
};
$formatarDataLoteIvb = static function ($valor, bool $comHora = false): string {
    if (!is_string($valor) || $valor === '') {
        return '—';
    }
    try {
        $fuso = new DateTimeZone('America/Sao_Paulo');
        $data = new DateTimeImmutable($valor, $fuso);
        return $data->setTimezone($fuso)->format($comHora ? 'd/m/Y H:i' : 'd/m/Y');
    } catch (Exception $e) {
        return '—';
    }
};
?>

<section id="divergencias-ivb" aria-labelledby="divergencias-ivb-titulo" style="scroll-margin-top: 8rem">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 id="divergencias-ivb-titulo" class="h5 mb-0">Divergências de produtos</h2>
        <span class="badge text-bg-secondary">Somente conferência</span>
    </div>
    <?php if ($vendasLoteIvb === null): ?>
        <p class="text-muted mb-0">Nenhum relatório de divergências disponível neste ambiente.</p>
    <?php else: ?>
        <p class="small text-muted mb-3">
            Estoque do auxiliar na validação de <?= $formatarDataLoteIvb($loteIvb['gerado_em'] ?? null, true) ?>.
            Período: <?= $formatarDataLoteIvb($loteIvb['inicio'] ?? null) ?> a <?= $formatarDataLoteIvb($loteIvb['fim'] ?? null) ?>.
        </p>
        <div class="d-flex flex-wrap gap-3 border-bottom pb-3 mb-3">
            <span><strong><?= count($pendenciasIvb) ?></strong> vendas para revisão</span>
            <span><strong><?= $linhasDivergenciaIvb ?></strong> ocorrências em itens</span>
            <?php if ($auxiliarConferidoIvb): ?>
                <span><strong><?= $vendasPossivelmenteDiretasIvb ?></strong> possíveis vendas diretas no auxiliar</span>
            <?php endif; ?>
            <span><strong><?= count($vendasLoteIvb) ?></strong> vendas no lote</span>
        </div>
        <div class="mb-3 pb-3 border-bottom">
            <div class="d-flex flex-wrap gap-2">
                <button type="button" id="div-ivb-validar" class="btn btn-primary" aria-controls="div-ivb-validacao"
                        <?= $podeValidarIvb ? '' : 'disabled' ?>>Validar lote</button>
                <button type="button" id="div-ivb-integrar" class="btn btn-outline-primary"
                        aria-haspopup="dialog" aria-controls="div-ivb-confirmar-integracao" disabled>Integrar vendas aptas</button>
            </div>
            <?php if (!$podeValidarIvb): ?>
                <p class="small text-muted mt-2 mb-0">A validação requer os itens do lote, o estoque do auxiliar e a conferência de vendas sem vínculo.</p>
            <?php endif; ?>
            <p id="div-ivb-validacao-aviso" class="small mt-2 mb-0" role="status"></p>
            <section id="div-ivb-validacao" class="mt-2" aria-labelledby="div-ivb-validacao-titulo" hidden>
                <h3 id="div-ivb-validacao-titulo" class="h6 mb-1">Resultado da simulação</h3>
                <p class="small text-muted mb-2">Saldo do auxiliar consultado em <?= $formatarDataLoteIvb($loteIvb['substitutos_consultados_em'] ?? null, true) ?>. Nenhum estoque reservado.</p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead><tr><th scope="col">Venda</th><th scope="col">Situação</th><th scope="col">Conferência</th></tr></thead>
                        <tbody id="div-ivb-validacao-linhas"></tbody>
                    </table>
                </div>
            </section>
            <dialog id="div-ivb-confirmar-integracao" class="border rounded p-3" style="width: min(42rem, 94vw); max-height: 85vh"
                    aria-labelledby="div-ivb-confirmar-titulo" aria-describedby="div-ivb-confirmar-bloqueio">
                <h3 id="div-ivb-confirmar-titulo" class="h6">Confirmar integração das vendas aptas</h3>
                <p id="div-ivb-confirmar-total" class="small mb-2"></p>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead><tr><th scope="col">Venda</th><th scope="col">Substituições</th></tr></thead>
                        <tbody id="div-ivb-confirmar-linhas"></tbody>
                    </table>
                </div>
                <p id="div-ivb-confirmar-bloqueio" class="alert alert-warning py-2">Gravação indisponível: a integração das vendas no Firebird auxiliar ainda não está habilitada.</p>
                <form method="dialog" class="d-flex flex-wrap justify-content-end gap-2">
                    <button class="btn btn-outline-secondary" autofocus>Cancelar</button>
                    <button type="button" class="btn btn-primary" disabled>Confirmar e gravar no Firebird</button>
                </form>
            </dialog>
        </div>
        <?php if (!$pendenciasIvb): ?>
            <p class="text-muted mb-0">Nenhuma venda para revisão neste lote.</p>
        <?php else: ?>
            <div class="mb-3 pb-3 border-bottom">
                <h3 class="h6 mb-2">Parâmetros do IVB para as sugestões</h3>
                <ul class="list-inline small mb-2">
                    <?php foreach (['VerificarEstoque', 'ManterNome', 'LevarCustoProduto'] as $chaveIvb): ?>
                        <?php if (isset($parametrosSugestaoIvb[$chaveIvb])): ?>
                            <li class="list-inline-item me-3"><code><?= $textoParametroIvb($chaveIvb . '=' . $parametrosSugestaoIvb[$chaveIvb]) ?></code></li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </ul>
                <p class="small text-muted mb-0">
                    <?php if (!empty($loteIvb['substitutos_consultados_em'])): ?>
                        Saldos dos candidatos consultados em <?= $formatarDataLoteIvb($loteIvb['substitutos_consultados_em'], true) ?>. Não houve reserva de estoque.
                    <?php else: ?>
                        Substitutos ainda não consultados neste lote.
                    <?php endif; ?>
                </p>
            </div>
            <div class="row g-3 mb-3" aria-label="Filtros de divergências">
                <div class="col-md-5">
                    <label for="div-ivb-busca" class="form-label">Venda ou produto</label>
                    <input id="div-ivb-busca" type="search" class="form-control" autocomplete="off">
                </div>
                <div class="col-sm-4 col-md-2">
                    <label for="div-ivb-cm" class="form-label">CM</label>
                    <select id="div-ivb-cm" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach (array_keys($cmsDivergenciaIvb) as $cmIvb): ?>
                            <option value="<?= $textoParametroIvb((string)$cmIvb) ?>"><?= $textoParametroIvb((string)$cmIvb) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-sm-8 col-md-5">
                    <label for="div-ivb-motivo" class="form-label">Motivo</label>
                    <select id="div-ivb-motivo" class="form-select">
                        <option value="">Todos</option>
                        <?php foreach (array_keys($motivosDivergenciaIvb) as $motivoIvb): ?>
                            <option value="<?= $textoParametroIvb($motivoIvb) ?>"><?= $textoParametroIvb($rotulosDivergenciaIvb[$motivoIvb] ?? 'Outro') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <p id="div-ivb-total" class="small text-muted mb-2" role="status"><?= count($pendenciasIvb) ?> vendas exibidas</p>
            <p class="small text-muted mb-2">Escolhas em rascunho nesta aba. Nenhuma venda será gravada ou integrada.</p>
            <div id="div-ivb-vendas">
                <?php foreach ($pendenciasIvb as $indiceIvb => $vendaIvb): ?>
                    <details class="border-bottom py-2"
                             data-busca="<?= $textoParametroIvb($vendaIvb['busca']) ?>"
                             data-cm="<?= $textoParametroIvb((string)$vendaIvb['cm']) ?>"
                             data-motivos="<?= $textoParametroIvb($vendaIvb['motivos_filtro']) ?>"<?= $indiceIvb === 0 ? ' open' : '' ?>>
                        <summary class="py-1">
                            <span class="d-inline-flex flex-wrap align-items-center column-gap-3 row-gap-1">
                                <strong>Venda <?= $textoParametroIvb((string)$vendaIvb['venda']) ?></strong>
                                <span class="text-muted small"><?= $formatarDataLoteIvb($vendaIvb['data'] ?? null) ?> · CM <?= $textoParametroIvb((string)$vendaIvb['cm']) ?></span>
                                <?php if (!empty($vendaIvb['divergencias'])): ?>
                                    <span class="badge text-bg-warning"><?= count($vendaIvb['divergencias']) ?> <?= count($vendaIvb['divergencias']) === 1 ? 'divergência' : 'divergências' ?></span>
                                <?php endif; ?>
                                <?php if (!empty($vendaIvb['vendas_auxiliares_sem_vinculo'])): ?>
                                    <span class="badge text-bg-warning">Possível venda direta no auxiliar</span>
                                <?php endif; ?>
                            </span>
                        </summary>
                        <?php if (!empty($vendaIvb['vendas_auxiliares_sem_vinculo'])): ?>
                            <div class="alert alert-warning my-2 py-2">
                                <strong>Vendas no auxiliar sem vínculo com esta venda:</strong>
                                <ul class="mb-0">
                                    <?php foreach ($vendaIvb['vendas_auxiliares_sem_vinculo'] as $suspeitaIvb): ?>
                                        <li>#<?= $textoParametroIvb((string)$suspeitaIvb['venda_auxiliar']) ?>: <?= $textoParametroIvb($rotulosCorrespondenciaIvb[$suspeitaIvb['motivo']] ?? 'Correspondência a conferir') ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($vendaIvb['divergencias'])): ?>
                        <div class="table-responsive mt-2">
                            <table class="table table-sm align-middle mb-2">
                                <caption class="visually-hidden">Divergências da venda <?= $textoParametroIvb((string)$vendaIvb['venda']) ?></caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Produto</th>
                                        <th scope="col" class="text-end">Qtd. da venda</th>
                                        <th scope="col" class="text-end">Saldo auxiliar</th>
                                        <th scope="col" class="text-end">Saldo no lote</th>
                                        <th scope="col">Motivo</th>
                                        <th scope="col">Sugestão para revisão</th>
                                        <th scope="col">Escolha do substituto</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($vendaIvb['divergencias'] as $indiceItemIvb => $itemIvb): ?>
                                        <?php
                                        $substitutoIvb = $itemIvb['substituto_ivb'] ?? [];
                                        $codigoOriginalIvb = (string)($itemIvb['produto'] ?? '');
                                        $quantidadeItemIvb = (string)($itemIvb['quantidade_venda'] ?? '');
                                        $podeEscolherIvb = $codigoOriginalIvb !== '' && is_numeric($quantidadeItemIvb) && (float)$quantidadeItemIvb > 0;
                                        ?>
                                        <tr>
                                            <th scope="row" class="fw-normal text-break">
                                                <?= $textoParametroIvb((string)($itemIvb['descricao_auxiliar'] ?? '—')) ?>
                                                <?php if (!empty($itemIvb['produto'])): ?>
                                                    <code class="d-block text-muted"><?= $textoParametroIvb((string)$itemIvb['produto']) ?></code>
                                                <?php endif; ?>
                                            </th>
                                            <td class="text-end"><?= $formatarNumeroIvb($itemIvb['quantidade_venda'] ?? null) ?></td>
                                            <td class="text-end"><?= $formatarNumeroIvb($itemIvb['saldo_atual'] ?? null) ?></td>
                                            <td class="text-end"><?= $formatarNumeroIvb($itemIvb['saldo_apos_vendas_anteriores_do_lote'] ?? null) ?></td>
                                            <td><?= $textoParametroIvb($rotulosDivergenciaIvb[$itemIvb['motivo']] ?? 'Outro') ?></td>
                                            <td>
                                                <?php if (($substitutoIvb['situacao'] ?? '') === 'encontrado'): ?>
                                                    <code><?= $textoParametroIvb((string)($substitutoIvb['codigo'] ?? '')) ?></code>
                                                    <?= $textoParametroIvb((string)($substitutoIvb['descricao'] ?? '')) ?>
                                                    <span class="d-block">Saldo auxiliar: <?= $formatarNumeroIvb($substitutoIvb['saldo'] ?? null) ?></span>
                                                    <small class="text-muted"><?= $textoParametroIvb($criteriosSubstitutoIvb[$substitutoIvb['criterio']] ?? '') ?></small>
                                                <?php elseif (($substitutoIvb['situacao'] ?? '') === 'original_ausente'): ?>
                                                    Cadastro original ausente no auxiliar; não foi possível verificar grupo e preço.
                                                <?php elseif (($substitutoIvb['situacao'] ?? '') === 'sem_candidato'): ?>
                                                    Nenhum substituto com saldo suficiente.
                                                <?php else: ?>
                                                    <?= $textoParametroIvb($sugestoesDivergenciaIvb[$itemIvb['motivo']] ?? 'Conferir o item antes de integrar.') ?>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ($podeEscolherIvb): ?>
                                                    <div data-ivb-escolha="<?= $textoParametroIvb($vendaIvb['venda'] . ':' . $indiceItemIvb . ':' . $codigoOriginalIvb) ?>"
                                                         data-produto="<?= $textoParametroIvb($codigoOriginalIvb) ?>"
                                                         data-quantidade="<?= $textoParametroIvb($quantidadeItemIvb) ?>"
                                                         data-ivb-codigo="<?= $textoParametroIvb((string)($substitutoIvb['codigo'] ?? '')) ?>"
                                                         data-ivb-descricao="<?= $textoParametroIvb((string)($substitutoIvb['descricao'] ?? '')) ?>"
                                                         data-ivb-saldo="<?= $textoParametroIvb((string)($substitutoIvb['saldo'] ?? '')) ?>">
                                                        <div class="d-flex flex-wrap gap-1">
                                                            <?php if (($substitutoIvb['situacao'] ?? '') === 'encontrado'): ?>
                                                                <button type="button" class="btn btn-sm btn-outline-primary" data-ivb-aceitar>Aceitar sugestão do IVB</button>
                                                            <?php endif; ?>
                                                            <?php if ($catalogoSubstitutosIvb): ?>
                                                                <button type="button" class="btn btn-sm btn-outline-secondary" data-ivb-outro>Escolher outro produto</button>
                                                            <?php else: ?>
                                                                <span class="small text-muted">Catálogo para escolha manual não consultado.</span>
                                                            <?php endif; ?>
                                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-ivb-limpar hidden>Desfazer escolha</button>
                                                        </div>
                                                        <p class="small mb-0 mt-1" data-ivb-rascunho role="status"></p>
                                                    </div>
                                                <?php else: ?>
                                                    <span class="text-muted">—</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </details>
                <?php endforeach; ?>
            </div>
            <p id="div-ivb-vazio" class="text-muted mb-0" hidden>Nenhuma venda atende aos filtros.</p>
            <?php if ($catalogoSubstitutosIvb): ?>
                <dialog id="div-ivb-escolher" class="border rounded p-3" style="width: min(42rem, 94vw); max-height: 85vh" aria-labelledby="div-ivb-escolher-titulo">
                    <form method="dialog" class="d-flex justify-content-between align-items-center gap-2 mb-2">
                        <h3 id="div-ivb-escolher-titulo" class="h6 mb-0">Escolher produto do auxiliar</h3>
                        <button class="btn btn-sm btn-outline-secondary">Cancelar</button>
                    </form>
                    <p id="div-ivb-escolher-item" class="small text-muted"></p>
                    <?php if (!$catalogoCompletoIvb): ?>
                        <p class="small text-muted">Lista parcial: somente produtos com saldo registrado entre as sugestões do lote.</p>
                    <?php endif; ?>
                    <label for="div-ivb-escolher-busca" class="form-label">Código ou descrição</label>
                    <input id="div-ivb-escolher-busca" type="search" class="form-control" autocomplete="off" autofocus>
                    <p id="div-ivb-escolher-total" class="small text-muted my-2" role="status"></p>
                    <div id="div-ivb-escolher-resultados" class="list-group"></div>
                </dialog>
            <?php endif; ?>
        <?php endif; ?>
        <script type="application/json" id="div-ivb-catalogo" data-lote="<?= $textoParametroIvb((string)$loteIvb['gerado_em']) ?>">
            <?= json_encode(array_values($catalogoSubstitutosIvb), JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>
        </script>
        <script type="application/json" id="div-ivb-itens-lote">
            <?= json_encode(array_map(static function (array $venda): array {
                return array_intersect_key($venda, array_flip(['venda', 'venda_auxiliar', 'itens_lote', 'divergencias', 'vendas_auxiliares_sem_vinculo']));
            }, $vendasLoteIvb), JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>
        </script>
        <script src="ivb_divergencias_lote.js" defer></script>
    <?php endif; ?>
</section>
