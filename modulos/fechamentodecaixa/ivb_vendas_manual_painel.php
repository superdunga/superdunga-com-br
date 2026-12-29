<?php
$escVenda = static function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$criterioSugestaoVenda = static function ($sugestao) {
    $criterio = $sugestao['criterio'] ?? null;
    $rotulos = [
        'mesmo_grupo_ncm_faixa_preco' => 'Mesmo grupo, mesmo NCM e faixa de preço',
        'mesmo_ncm_faixa_preco' => 'Mesmo NCM e faixa de preço, qualquer grupo',
        'mesmo_ncm_com_saldo' => 'Mesmo NCM, sem restrição de grupo ou preço',
        'mesmo_grupo_faixa_preco' => 'Mesmo grupo e faixa de preço',
        'qualquer_grupo_faixa_preco' => 'Faixa de preço, sem exigir o mesmo grupo',
        'qualquer_grupo_com_saldo' => 'Saldo suficiente, sem restrição de grupo ou preço',
    ];
    return 'Critério: ' . ($rotulos[is_string($criterio) ? $criterio : ''] ?? 'Não identificado nesta prévia');
};
$motivoIvbVenda = static function ($motivo) {
    return [
        'saldo_insuficiente' => 'Estoque insuficiente',
        'saldo_indisponivel' => 'Saldo não confirmado',
        'produto_ausente' => 'Produto ausente no auxiliar',
        'unidade_incompativel' => 'Unidade incompatível',
        'substituto_ausente' => 'Substituto não encontrado',
        'ajuste_quantidade_invalido' => 'Quantidade inválida',
        'ajuste_quantidade_indisponivel' => 'Ajuste de quantidade indisponível',
        'ja_existe_no_auxiliar' => 'Venda já existe no auxiliar',
    ][$motivo] ?? ucfirst(str_replace('_', ' ', (string)$motivo));
};
$camposTrocaVenda = static function ($pedido, $inicio, $origem, $produto) use ($escVenda) {
    $campos = ['csrf' => $_SESSION['ivb_previa_csrf'], 'inicio' => $inicio, 'fim' => $pedido['fim'],
        'lote' => $pedido['id'], 'origem' => $origem, 'produto' => $produto];
    foreach ($campos as $nome => $valor) {
        echo '<input type="hidden" name="' . $escVenda($nome) . '" value="' . $escVenda($valor) . '">';
    }
};
$avisoVenda = $_SESSION['ivb_empresas'][$empresaId]['aviso_vendas'] ?? '';
unset($_SESSION['ivb_empresas'][$empresaId]['aviso_vendas']);
$fusoVenda = new DateTimeZone('America/Sao_Paulo');
$formatarHoraVenda = static function ($data) use ($fusoVenda) {
    if (ivbVendasMinutoValido($data, $fusoVenda)) {
        return DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $data, $fusoVenda)->format('d/m/Y H:i');
    }
    return ivbVendasDataValida($data, $fusoVenda)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $data, $fusoVenda)->format('d/m/Y') : $data;
};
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
$pedidoRevisaoVenda = [];
try {
    if ($manualVendaAtivo) {
        [$ativoVenda, $ultimosVenda, $ultimoPedidoId, $ativoEmConferenciaVenda, $previaEmAndamentoVenda,
            $pedidoRevisaoVenda] = ivbVendasFila(static function ($estado) use ($usuarioIvb): array {
            $pedidos = array_diff_key($estado['pedidos'] ?? [], $estado['historico_oculto'] ?? []);
            $lista = array_filter(array_reverse($pedidos), static function ($p) use ($usuarioIvb) {
                return $p['operador'] === $usuarioIvb;
            });
            $ultimo = end($pedidos);
            $ativo = $estado['ativo'] ?? null;
            return [$ativo, array_values(array_slice($lista, 0, 10)), $ultimo['id'] ?? null,
                ($pedidos[$ativo]['situacao'] ?? '') === 'conferencia', ($estado['ativo_previa'] ?? null) !== null,
                ivbVendasRevisaoOperador($estado, $usuarioIvb, $_GET['revisao_venda'] ?? null) ?? []];
        }, $empresaId);
    }
} catch (Throwable $erro) {
    $filaVendaOk = false;
}
$revisaoVendaAtual = $pedidoRevisaoVenda['revisao_solicitada'] ?? [];
$revisaoAguardandoVenda = in_array($pedidoRevisaoVenda['situacao'] ?? '', ['pendente', 'executando'], true);
$falhouRevisaoVenda = $pedidoRevisaoVenda && !$revisaoAguardandoVenda
    && !isset($pedidoRevisaoVenda['resultado']['previa_vendas']);
$pedidoVisivelRevisao = ($revisaoAguardandoVenda || $falhouRevisaoVenda)
    ? ($revisaoVendaAtual['previa'] ?? null) : ($pedidoRevisaoVenda['id'] ?? null);
$urlEstadoRevisaoVenda = $revisaoAguardandoVenda ? '?secao=vendas&estado_revisao_venda=' . $pedidoRevisaoVenda['id'] : '';
$destaqueVenda = $ultimosVenda[0]['id'] ?? null;
if (($revisaoAguardandoVenda || $falhouRevisaoVenda) && $destaqueVenda === ($pedidoRevisaoVenda['id'] ?? null)
    && ($indicePreviaBase = array_search($pedidoVisivelRevisao, array_column($ultimosVenda, 'id'), true)) !== false) {
    $destaqueVenda = $pedidoVisivelRevisao;
    $previaBase = array_splice($ultimosVenda, $indicePreviaBase, 1);
    array_unshift($ultimosVenda, $previaBase[0]);
}
$historicoVendaAberto = $pedidoVisivelRevisao !== null && $pedidoVisivelRevisao !== $destaqueVenda;
$urlEstadoPreviaVenda = $urlEstadoRevisaoVenda;
$acompanhadaVenda = $revisaoAguardandoVenda ? $pedidoRevisaoVenda : [];
$pedidoAtualVenda = $ultimosVenda[0] ?? [];
if ($urlEstadoPreviaVenda === '' && in_array($pedidoAtualVenda['modo'] ?? null, ['previa', 'gravar'], true)
    && in_array($pedidoAtualVenda['situacao'] ?? '', ['pendente', 'executando'], true)) {
    $parametroEstado = $pedidoAtualVenda['modo'] === 'gravar' ? 'estado_envio_venda' : 'estado_previa_venda';
    $urlEstadoPreviaVenda = '?secao=vendas&' . $parametroEstado . '=' . rawurlencode($pedidoAtualVenda['id']);
    $acompanhadaVenda = $pedidoAtualVenda;
}
?>
<style>
.ivb-vendas .ivb-linha {display:grid;grid-template-columns:minmax(10rem,1fr) minmax(13rem,1.5fr) minmax(11rem,1fr);align-items:center;gap:.5rem 1rem;padding:.75rem 0}
.ivb-vendas .ivb-linha small {display:block;color:#475569;font-size:.8rem}
.ivb-vendas summary.ivb-linha {cursor:pointer}
.ivb-vendas .ivb-situacao {display:inline-block;border-left:4px solid;padding:.28rem .65rem;font-size:.88rem;font-weight:650;background:#eef1f4;color:#394653}
.ivb-vendas [data-tom="ok"] {background:#e1f3e9;color:#165837}
.ivb-vendas [data-tom="consulta"] {background:#e7effa;color:#214d81}
.ivb-vendas [data-tom="atencao"] {background:#fff1cc;color:#744600}
.ivb-vendas [data-tom="erro"] {background:#fbe6e5;color:#892923}
.ivb-vendas .ivb-mudou {outline:2px solid currentColor;outline-offset:2px}
.ivb-vendas .ivb-num {font-variant-numeric:tabular-nums}
.ivb-vendas summary.ivb-linha strong::before {content:"▸ ";color:#526579}
.ivb-vendas details[open]>summary.ivb-linha strong::before {content:"▾ "}
@media(max-width:700px){.ivb-vendas .ivb-linha {grid-template-columns:1fr auto}.ivb-vendas .ivb-periodo {grid-row:2;grid-column:1/-1}.ivb-vendas .ivb-estado {grid-column:2;grid-row:1}}
</style>
<section class="ivb-vendas" aria-labelledby="ivb-venda-manual"<?= $urlEstadoPreviaVenda !== ''
    ? ' data-ivb-estado-previa="' . $escVenda($urlEstadoPreviaVenda) . '"' : '' ?>>
    <h2 id="ivb-venda-manual" class="h5">Integração de vendas</h2>
    <?php if ($avisoVenda !== ''): ?><p class="text-muted mb-2" role="status"><?= $escVenda($avisoVenda) ?></p><?php endif; ?>
    <?php if (!$manualVendaAtivo): ?><p role="status">Execução manual de vendas desabilitada.</p><?php endif; ?>
    <?php if (!$filaVendaOk): ?><p role="alert">Fila de vendas indisponível.</p><?php endif; ?>
    <?php if (!$configVendaOk): ?><p role="alert">Data inicial da configuração indisponível ou posterior a hoje.</p><?php endif; ?>
    <?php if ($ativoEmConferenciaVenda): ?><p role="alert">Envios bloqueados: há um lote aguardando conferência. Consultas continuam disponíveis.</p><?php endif; ?>
    <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mb-3">
        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
        <div><label for="ivb-inicio-manual">Data e hora inicial</label>
            <input class="form-control" type="datetime-local" step="60" id="ivb-inicio-manual" name="inicio"
                   value="<?= $inicioVenda === '' ? '' : $escVenda($inicioVenda . 'T00:00') ?>"
                   min="<?= $inicioVenda === '' ? '' : $escVenda($inicioVenda . 'T00:00') ?>" max="<?= $hojeVenda ?>T23:59" required></div>
        <div><label for="ivb-fim-manual">Data e hora final</label>
            <input class="form-control" type="datetime-local" step="60" id="ivb-fim-manual" name="fim"
                   value="<?= $hojeVenda ?>T23:59" min="<?= $inicioVenda === '' ? '' : $escVenda($inicioVenda . 'T00:00') ?>"
                   max="<?= $hojeVenda ?>T23:59" required></div>
        <button class="btn btn-primary" name="integrar_vendas_manual" value="<?= bin2hex(random_bytes(16)) ?>"
                <?= !$manualVendaAtivo || !$filaVendaOk || !$configVendaOk || $previaEmAndamentoVenda
                    || ($ativoVenda !== null && !$ativoEmConferenciaVenda) ? 'disabled' : '' ?>>Gerar prévia</button>
    </form>
    <details class="mb-3">
        <summary>Por número da venda</summary>
        <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mt-2">
            <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
            <input type="hidden" name="fim" value="<?= $hojeVenda ?>">
            <div><label for="ivb-numero-venda">Número da venda no principal</label>
                <input id="ivb-numero-venda" class="form-control" name="numero_venda" inputmode="numeric"
                       pattern="[1-9][0-9]{0,9}" maxlength="10" required></div>
            <button class="btn btn-primary" name="integrar_vendas_manual" value="<?= bin2hex(random_bytes(16)) ?>"
                <?= !$manualVendaAtivo || !$filaVendaOk || !$configVendaOk || $previaEmAndamentoVenda
                    || ($ativoVenda !== null && !$ativoEmConferenciaVenda) ? 'disabled' : '' ?>>Gerar prévia da venda</button>
        </form>
    </details>
    <?php if (!$ultimosVenda && $manualVendaAtivo && $filaVendaOk): ?>
        <p class="text-muted border-top pt-3" role="status">Nenhuma prévia ou envio neste histórico.</p>
    <?php endif; ?>
    <?php foreach ($ultimosVenda as $indicePedidoVenda => $pedidoVenda): ?>
        <?php
        $inicioDiaPedidoVenda = $pedidoVenda['config']['DataInicialVendas'] ?? '';
        $inicioPedidoVenda = $inicioDiaPedidoVenda . (isset($pedidoVenda['config']['HoraInicialVendas'])
            ? 'T' . $pedidoVenda['config']['HoraInicialVendas'] : '');
        $resultadoVenda = $pedidoVenda['resultado'] ?? null;
        $relatorioVenda = $resultadoVenda['relatorio'] ?? [];
        $confirmadasVenda = $relatorioVenda['vendas_confirmadas_auxiliar'] ?? null;
        $concluidoVenda = $pedidoVenda['situacao'] === 'concluido';
        $conferenciaVenda = $pedidoVenda['situacao'] === 'conferencia';
        $ePreviaVenda = ($pedidoVenda['modo'] ?? '') === 'previa';
        $linhasPreviaVenda = $resultadoVenda['previa_vendas'] ?? [];
        $acompanhaRevisaoVenda = $pedidoVenda['id'] === $pedidoVisivelRevisao;
        $acompanhaAceiteEmLote = $acompanhaRevisaoVenda && isset($revisaoVendaAtual['total_sugestoes']);
        $podeUsarPrevia = $ePreviaVenda && $concluidoVenda && $configVendaOk && $inicioDiaPedidoVenda >= $inicioVenda
            && !$previaEmAndamentoVenda && ($ativoVenda === null || $ativoEmConferenciaVenda)
            && $pedidoVenda['id'] === $ultimoPedidoId;
        $podeEnviarPrevia = $podeUsarPrevia && $ativoVenda === null;
        $formPreviaVenda = 'ivb-enviar-' . $pedidoVenda['id'];
        $qtAptasVenda = $relatorioVenda['aptas'] ?? null;
        $qtPendenciasVenda = $qtAptasVenda !== null ? (int)$relatorioVenda['selecionadas'] - $qtAptasVenda
            : ($concluidoVenda && !isset($resultadoVenda['revisar_previa']) ? count($resultadoVenda['pendencias'] ?? []) : '—');
        $recebimentosPrevia = $resultadoVenda['previa_recebimentos'] ?? null;
        $centavosPorVenda = [];
        $totalCompleto = $recebimentosPrevia !== null;
        $cmsPorVenda = [];
        $cmsDisponiveis = [];
        $vendasBloqueadasPorCm = [];
        foreach ($recebimentosPrevia ?? [] as $grupoRecebimento) {
            $cmFiltro = (int)$grupoRecebimento['cm'];
            $cmsPorVenda[$grupoRecebimento['origem']][] = $cmFiltro;
            $cmsDisponiveis[$cmFiltro] = $cmFiltro;
            // Nas previas antigas, apenas o grupo validado garante valor igual ao TOTGERAL.
            $valorPrincipal = $grupoRecebimento['total_principal']
                ?? (isset($grupoRecebimento['motivo']) ? null : $grupoRecebimento['valor']);
            if (!is_numeric($valorPrincipal)) {
                $totalCompleto = false;
            } else {
                $centavosPorVenda[$grupoRecebimento['origem']] = (int)round((float)$valorPrincipal * 100);
            }
            if (($grupoRecebimento['motivo'] ?? null) !== null) {
                $vendasBloqueadasPorCm[(int)$grupoRecebimento['origem']] = true;
            }
        }
        $principalVenda = $pedidoVenda['id'] === $destaqueVenda;
        $situacaoVenda = $pedidoVenda['situacao'];
        $seloPreviaVenda = ivbVendasEstadoPrevia($pedidoVenda)['selo'];
        $atributoSeloVenda = $seloPreviaVenda !== null && ($acompanhadaVenda['id'] ?? null) === $pedidoVenda['id']
            ? ' data-ivb-selo-previa' : '';
        $statusVenda = $seloPreviaVenda ?? [
            'pendente' => 'Na fila', 'executando' => 'Em andamento', 'concluido' => 'Concluída',
            'conferencia' => isset($pedidoVenda['retomado_por']) ? 'Retomado' : 'Aguardando conferência', 'encerrado sem envio' => 'Encerrado sem envio',
        ][$situacaoVenda] ?? ucfirst($situacaoVenda);
        $tipoLinha = $ePreviaVenda ? (isset($pedidoVenda['revisao_solicitada']) ? 'Revisão de sugestões' : 'Consulta') : 'Envio';
        $tomLinha = 'neutro';
        if (isset($resultadoVenda['revisar_previa'])) {
            $statusVenda = 'Requer nova consulta'; $tomLinha = 'erro';
        } elseif ($concluidoVenda) {
            $statusVenda = $ePreviaVenda ? 'Prévia concluída' : 'Envio concluído';
            $tomLinha = $ePreviaVenda ? 'consulta' : 'ok';
        } elseif ($situacaoVenda === 'executando') { $tomLinha = 'consulta';
        } elseif (in_array($situacaoVenda, ['conferencia','cancelamento solicitado'], true)) { $tomLinha = 'atencao'; }
        $periodoVenda = ($inicioPedidoVenda === '' ? '' : $formatarHoraVenda($inicioPedidoVenda) . ' a ')
            . $formatarHoraVenda($pedidoVenda['fim']);
        $pendenciasPorVenda = array_column($resultadoVenda['pendencias'] ?? [], null, 'origem');
        $novasSugestoes = $podeUsarPrevia ? ivbVendasSugestoesNovas($resultadoVenda, $pedidoVenda['trocas']) : [];
        $totalSugestoesVenda = count($novasSugestoes);
        $sugestoesPorVenda = array_count_values(array_column($novasSugestoes, 'origem'));
        $porTipo = [];
        if ($novasSugestoes) {
            foreach (IVB_PRIORIDADES_SUGESTAO as $tipo => $rotuloTipo) {
                $opcoesTipo = ivbVendasSugestoesNovas($resultadoVenda, $pedidoVenda['trocas'], '', $tipo);
                $porTipo[$tipo] = array_count_values(array_column($opcoesTipo, 'origem'));
            }
        }
        $excluidasVenda = array_flip($pedidoVenda['excluidas'] ?? []);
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
        <?php if ($principalVenda): ?>
            <article class="border-top pt-3 mb-4" aria-labelledby="ivb-resultado-atual">
                <div class="ivb-linha mb-2">
                    <h3 id="ivb-resultado-atual" class="h5 mb-0"><?= $ePreviaVenda ? 'Prévia atual' : 'Último envio' ?></h3>
        <?php else: ?>
            <?php if ($indicePedidoVenda === 1): ?>
                <details class="border-top pt-3 mb-3" <?= $historicoVendaAberto ? 'open' : '' ?>>
                    <summary class="fw-semibold">Histórico de consultas e envios <span class="small text-muted fw-normal">(<?= count($ultimosVenda) - 1 ?>)</span></summary>
                    <div class="mt-2">
            <?php endif; ?>
            <details class="border-bottom py-2" <?= $acompanhaRevisaoVenda ? 'open' : '' ?>>
            <summary class="ivb-linha"><strong><?= $escVenda($tipoLinha) ?></strong>
        <?php endif; ?>
                <span class="ivb-periodo ivb-num"><?php if (isset($pedidoVenda['config']['VendaPrincipal'])): ?><small>Venda no principal</small><?= (int)$pedidoVenda['config']['VendaPrincipal'] ?><?php else: ?><small>Período das vendas</small><?= $escVenda($periodoVenda) ?><?php endif; ?></span>
                <span class="ivb-estado"><small>Situação</small>
                    <span role="status" aria-live="polite" class="ivb-situacao" data-tom="<?= $tomLinha ?>"
                        data-ivb-situacao="<?= $escVenda($empresaId . ':' . $pedidoVenda['id']) ?>"<?= $atributoSeloVenda ?>><?= $escVenda($statusVenda) ?></span>
                    <?php if ($atributoSeloVenda !== ''): ?><small data-ivb-etapa-previa><?= $escVenda(
                        ivbVendasEstadoPrevia($pedidoVenda)['etapa'] ?? 'Aguardando atualização do agente') ?></small><?php endif; ?>
                    <?php if ($concluidoVenda && $ePreviaVenda && !isset($resultadoVenda['revisar_previa'])): ?><small>Nenhuma venda enviada</small><?php endif; ?>
                    <?php if (!$principalVenda && !$ePreviaVenda && ($confirmadasVenda !== null || $concluidoVenda)): ?>
                        <small><?= $confirmadasVenda !== null ? count($confirmadasVenda) : (int)$resultadoVenda['integradas'] ?> confirmadas no auxiliar</small>
                    <?php endif; ?>
                </span>
            <?php if ($principalVenda): ?></div><?php else: ?></summary><?php endif; ?>
            <?php if ($resultadoVenda !== null): ?>
                <dl class="row g-2 py-2 mb-3 <?= $principalVenda ? 'border-bottom' : 'small' ?>">
                    <div class="col-4 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Encontradas</dt>
                        <dd class="fw-semibold mb-0 <?= $principalVenda ? 'fs-5' : '' ?>"><?= $escVenda(
                            ($recebimentosPrevia !== null ? ($relatorioVenda['vendas_com_recebimento'] ?? null) : null)
                            ?? $relatorioVenda['selecionadas'] ?? '—') ?></dd></div>
                    <div class="col-4 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Aptas para envio</dt>
                        <dd class="fw-semibold mb-0 <?= $principalVenda ? 'fs-5' : '' ?>"><?= $escVenda($qtAptasVenda ?? '—') ?></dd></div>
                    <div class="col-4 col-md-auto pe-md-4"><dt class="small fw-normal text-muted"><?= $recebimentosPrevia !== null ? 'Pendências de estoque' : 'Com pendências' ?></dt>
                        <dd class="fw-semibold mb-0 <?= $principalVenda ? 'fs-5' : '' ?>"><?= $escVenda($qtPendenciasVenda) ?></dd></div>
                    <?php if ($ePreviaVenda && $recebimentosPrevia !== null): ?>
                    <div class="col-6 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Total da prévia</dt>
                        <dd class="fw-semibold mb-0"><?= $totalCompleto ? 'R$ ' . number_format(array_sum($centavosPorVenda) / 100, 2, ',', '.') : 'Total original não informado nesta prévia' ?></dd></div>
                    <?php if ($principalVenda && $concluidoVenda && isset($resultadoVenda['previa_vendas'])): ?>
                    <div class="col-6 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Total filtrado</dt>
                        <dd class="fw-semibold mb-0" data-ivb-total-filtrado><?= $linhasPreviaVenda ? '—' : 'R$ 0,00' ?></dd></div>
                    <div class="col-6 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Total selecionado</dt>
                        <dd class="fw-semibold mb-0" data-ivb-total-selecionado aria-live="polite">R$ 0,00</dd></div>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php if ($vendasBloqueadasPorCm): ?>
                    <div class="col-6 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Bloqueadas por CM ou valor</dt>
                        <dd class="fw-semibold mb-0 <?= $principalVenda ? 'fs-5' : '' ?>"><?= count($vendasBloqueadasPorCm) ?></dd></div>
                    <?php endif; ?>
                    <?php if (!$ePreviaVenda): ?>
                    <div class="col-6 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Gravadas no auxiliar</dt>
                        <dd class="fw-semibold mb-0"><?= $escVenda($confirmadasVenda !== null
                            ? count($confirmadasVenda) : ($concluidoVenda ? $resultadoVenda['integradas'] : 'Sem confirmação')) ?></dd></div>
                    <?php endif; ?>
                    <?php if (isset($pedidoVenda['aptas_fora_do_envio'])): ?>
                        <div class="col-6 col-md-auto pe-md-4"><dt class="small fw-normal text-muted">Aptas fora do envio</dt>
                            <dd class="fw-semibold mb-0"><?= (int)$pedidoVenda['aptas_fora_do_envio'] ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ($recebimentosPrevia !== null): ?>
                    <?php
                    $motivosRecebimento = [
                        'multiplos_cms' => 'Bloqueado: mais de um CM no filtro',
                        'recebimento_diferente_da_venda' => 'Bloqueado: valor diferente do total da venda',
                        'valor_invalido' => 'Bloqueado: valor de parcela inválido',
                    ];
                    ?>
                    <details class="mb-3" <?= $principalVenda && $vendasBloqueadasPorCm ? 'open' : '' ?>>
                        <summary class="fw-semibold">Recebimentos por venda e CM (<?= count($recebimentosPrevia) ?>)</summary>
                        <div class="table-responsive mt-2">
                            <table class="table table-sm mb-0">
                                <thead><tr><th>Venda</th><th>CM original</th><th>CM para filtro</th><th>Origem</th>
                                    <th class="text-end">Valor</th><th>Situação</th></tr></thead>
                                <tbody>
                                <?php foreach ($recebimentosPrevia as $grupoRecebimento): ?>
                                    <tr>
                                        <td><?= (int)$grupoRecebimento['origem'] ?></td>
                                        <td><?= (int)$grupoRecebimento['cm_original'] ?></td>
                                        <td>
                                            <?= (int)$grupoRecebimento['cm'] ?>
                                            <?php if (!empty($grupoRecebimento['cms_somados'])): ?>
                                                <small class="d-block text-muted">Inclui CM <?= $escVenda(implode(', ', $grupoRecebimento['cms_somados'])) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= $grupoRecebimento['parcelas'] ? 'CR001' : 'EST007' ?></td>
                                        <td class="text-end text-nowrap"><?= $grupoRecebimento['valor'] === null ? '—'
                                            : 'R$ ' . number_format((float)$grupoRecebimento['valor'], 2, ',', '.') ?></td>
                                        <td><?= $escVenda($motivosRecebimento[$grupoRecebimento['motivo'] ?? ''] ?? 'Segue para análise de estoque') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                <?php endif; ?>
                <?php if ($confirmadasVenda): ?>
                    <p>Vendas gravadas no auxiliar (IDs do principal): <?= $escVenda(implode(', ', $confirmadasVenda)) ?></p>
                <?php endif; ?>
                <?php if ($conferenciaVenda && !isset($pedidoVenda['retomado_por'])): ?>
                    <?php if ($manualVendaAtivo && $ativoVenda === $pedidoVenda['id'] && $situacaoVenda === 'conferencia'
                        && strtoupper($perfilIvb ?? '') === 'MASTER' && ($resultadoVenda['integradas'] ?? null) === 0
                        && empty($confirmadasVenda)): ?>
                    <form method="post" action="?secao=vendas" class="mb-2" onsubmit="return confirm('Solicitar o cancelamento deste envio? O agente verificará os dois bancos antes de liberar a fila.');">
                        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                        <input type="hidden" name="modo_vendas" value="cancelar">
                        <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                        <button class="btn btn-outline-danger" name="integrar_vendas_manual" value="1">Cancelar envio</button>
                    </form>
                    <?php if (($pedidoVenda['cancelamento']['confirmado'] ?? null) === false): ?>
                        <p class="text-danger">Cancelamento não confirmado pelo agente. A fila permanece bloqueada.</p>
                    <?php endif; endif; ?>
                    <p class="text-danger">
                        Etapa: <?= $escVenda($etapasVenda[$relatorioVenda['etapa'] ?? ''] ?? 'Não registrada neste lote') ?>.
                        Confira os dois bancos antes de reenviar.
                    </p>
                    <?php if ($manualVendaAtivo && $configVendaOk && !$previaEmAndamentoVenda
                        && $ativoVenda === $pedidoVenda['id'] && $ultimoPedidoId === $ativoVenda
                        && (ivbVendasPlanejamentoRetomavel($pedidoVenda, $usuarioIvb, $perfilIvb ?? '')
                            || ivbVendasConferirReserva($pedidoVenda, $usuarioIvb, $perfilIvb ?? '')
                            || ivbVendasRetomavelRole($pedidoVenda, $usuarioIvb, $perfilIvb ?? ''))): ?>
                        <form method="post" action="?secao=vendas" class="mb-3">
                            <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                            <input type="hidden" name="modo_vendas" value="retomar">
                            <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                            <div class="form-check mb-2">
                                <input type="checkbox" required class="form-check-input" name="conferido_sem_gravacao" value="1" id="ivb-conferi-retomada">
                                <label class="form-check-label" for="ivb-conferi-retomada">Conferi os dois bancos: nenhuma venda foi gravada no auxiliar ou marcada no principal.</label>
                            </div>
                            <button class="btn btn-primary" name="integrar_vendas_manual" value="1">Retomar <?= count($pedidoVenda['selecionadas']) ?> vendas com <?= count($pedidoVenda['trocas']) ?> substituições</button>
                        </form>
                    <?php endif; ?>
                <?php endif; ?>
            <?php else: ?>
                <?php if (in_array($situacaoVenda, ['pendente', 'executando'], true)): ?>
                    <p class="my-2" role="status">Aguardando o relatório do agente. <a href="?secao=vendas">Atualizar status</a></p>
                <?php elseif ($situacaoVenda === 'encerrado sem envio'): ?>
                    <p class="my-2 text-muted">Nenhuma venda enviada.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (isset($avisosPreviaVenda[$resultadoVenda['revisar_previa'] ?? ''])): ?>
                <p role="status" class="text-danger"><?= $escVenda($avisosPreviaVenda[$resultadoVenda['revisar_previa']]) ?></p>
                <?php if (($resultadoVenda['revisar_previa'] ?? '') === 'consulta_falhou'): ?>
                    <p class="text-muted">Última etapa registrada: <?= $escVenda(
                        ivbVendasEstadoPrevia($pedidoVenda)['etapa'] ?? 'Não informada pelo agente') ?>.</p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($acompanhaAceiteEmLote): ?>
                <p id="ivb-venda-revisada" role="status" style="scroll-margin-top: 9rem">
                    <?php if ($revisaoAguardandoVenda): ?>
                        Conferindo <?= (int)$revisaoVendaAtual['total_sugestoes'] ?> sugestões…
                        <a href="?secao=vendas&amp;revisao_venda=<?= $escVenda($pedidoRevisaoVenda['id']) ?>#ivb-venda-revisada">Atualizar status</a>
                    <?php elseif ($falhouRevisaoVenda): ?>
                        Não foi possível concluir a revisão das sugestões.
                        Última etapa registrada: <?= $escVenda(
                            ivbVendasEstadoPrevia($pedidoRevisaoVenda)['etapa'] ?? 'Não informada pelo agente') ?>.
                    <?php else: ?>
                        Sugestões revisadas. Nenhuma venda enviada.
                    <?php endif; ?>
                </p>
            <?php elseif ($acompanhaRevisaoVenda && !in_array($revisaoVendaAtual['origem'], array_column($linhasPreviaVenda, 'origem'), true)): ?>
                <p id="ivb-venda-revisada" role="status" style="scroll-margin-top: 9rem">
                    A venda <?= (int)$revisaoVendaAtual['origem'] ?> não está mais nesta prévia.
                </p>
            <?php endif; ?>
            <?php if ($linhasPreviaVenda): ?>
              <?php $aptasNaListaVenda = count(array_filter(array_column($linhasPreviaVenda, 'hash'))); ?>
              <div data-ivb-revisao>
                <?php if ($cmsDisponiveis): sort($cmsDisponiveis, SORT_NUMERIC); ?>
                <label class="small mb-2 me-2">CM de envio
                    <select class="form-select form-select-sm" data-ivb-cm name="cm_sugestoes" form="ivb-aceite-cm">
                        <option value="">Todos os CMs</option>
                        <?php foreach ($cmsDisponiveis as $cmFiltro): ?><option value="<?= $cmFiltro ?>">CM <?= $cmFiltro ?></option><?php endforeach; ?>
                    </select>
                </label>
                <?php endif; ?>
                <label class="small mb-2 me-2">Tipo de sugestão
                    <select class="form-select form-select-sm" data-ivb-tipo name="tipo_sugestao" form="ivb-aceite-cm">
                        <option value="">Todas as sugestões</option>
                        <?php foreach (IVB_PRIORIDADES_SUGESTAO as $tipo => $rotuloTipo): ?>
                            <option value="<?= $tipo ?>"><?= $escVenda($rotuloTipo) ?></option>
                        <?php endforeach; ?>
                        <option value="sem">Sem sugestão</option>
                    </select>
                </label>
                <label class="small mb-2 me-2">Exclusão
                    <select class="form-select form-select-sm" data-ivb-exclusao>
                        <option value="">Todas</option>
                        <option value="0">Não excluídas</option>
                        <option value="1">Excluídas</option>
                    </select>
                </label>
                <div class="btn-group btn-group-sm mb-2" role="group" aria-label="Filtrar vendas da prévia" data-ivb-filtros hidden>
                    <button type="button" class="btn btn-outline-secondary" data-ivb-filtro="pendente" aria-pressed="false">Pendentes (<?= count($linhasPreviaVenda) - $aptasNaListaVenda ?>)</button>
                    <button type="button" class="btn btn-outline-secondary" data-ivb-filtro="apta" aria-pressed="false">Aptas (<?= $aptasNaListaVenda ?>)</button>
                    <button type="button" class="btn btn-outline-secondary" data-ivb-filtro="todas" aria-pressed="false">Todas (<?= count($linhasPreviaVenda) ?>)</button>
                </div>
                <?php if ($podeUsarPrevia): ?>
                    <div class="mb-2" data-ivb-acoes hidden>
                        <label class="me-2"><input type="checkbox" class="form-check-input" data-ivb-todas> Selecionar todas as visíveis</label>
                        <button type="button" class="btn btn-outline-danger btn-sm" data-ivb-excluir-marcadas disabled>Excluir da prévia</button>
                    </div>
                <?php endif; ?>
                <?php if ($totalSugestoesVenda > 0): ?>
                    <form method="post" action="?secao=vendas" class="mb-2" id="ivb-aceite-cm" data-ivb-sugestoes
                          data-por-tipo="<?= $escVenda(json_encode($porTipo)) ?>"
                          data-contagens="<?= $escVenda(json_encode($sugestoesPorVenda)) ?>">
                        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                        <input type="hidden" name="inicio" value="<?= $escVenda($inicioPedidoVenda) ?>">
                        <input type="hidden" name="fim" value="<?= $escVenda($pedidoVenda['fim']) ?>">
                        <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                        <input type="hidden" name="aceitar_todas" value="selecionadas">
                        <input type="hidden" name="vendas_sugestoes" value="[]">
                        <button disabled class="btn btn-outline-primary btn-sm" name="integrar_vendas_manual"
                                value="<?= bin2hex(random_bytes(16)) ?>">Aceitar sugestões das selecionadas</button>
                    </form>
                <?php endif; ?>
                <?php if ($podeEnviarPrevia && $qtAptasVenda > 0): ?>
                    <form id="<?= $escVenda($formPreviaVenda) ?>" method="post" action="?secao=vendas" class="mb-2" data-ivb-envio>
                        <input type="hidden" name="csrf" value="<?= $escVenda($_SESSION['ivb_previa_csrf']) ?>">
                        <input type="hidden" name="inicio" value="<?= $escVenda($inicioPedidoVenda) ?>">
                        <input type="hidden" name="fim" value="<?= $escVenda($pedidoVenda['fim']) ?>">
                        <input type="hidden" name="lote" value="<?= $escVenda($pedidoVenda['id']) ?>">
                        <input type="hidden" name="modo_vendas" value="gravar">
                        <button class="btn btn-primary btn-sm" name="integrar_vendas_manual" data-ivb-enviar
                                value="<?= bin2hex(random_bytes(16)) ?>"><?= isset($pedidoVenda['config']['VendaPrincipal'])
                                    ? 'Integrar somente a venda nº ' . (int)$pedidoVenda['config']['VendaPrincipal']
                                    : 'Integrar vendas aptas selecionadas' ?></button>
                        <span class="small text-muted d-inline-block" data-ivb-marcadas role="status"></span>
                    </form>
                <?php endif; ?>
                <div class="table-responsive mb-2" data-ivb-tabela>
                    <table class="table table-sm align-middle mb-0" style="min-width: 760px">
                        <thead><tr><?php if ($podeUsarPrevia): ?><th>Selecionar</th><?php endif; ?><th>Venda</th><th>Item</th>
                            <th>Produto no principal</th><th>Qtd. original</th><th>Produto e saldo no auxiliar</th>
                            <th>Qtd. no auxiliar</th><th>Situação</th></tr></thead>
                        <?php foreach ($linhasPreviaVenda as $vendaPrevia):
                            $envioApto = isset($vendaPrevia['hash']);
                            $itensPrevia = $vendaPrevia['itens'] ?: [[]];
                            $primeiroItem = true;
                            $pendentePrevia = $pendenciasPorVenda[$vendaPrevia['origem']] ?? [];
                            $problemasPrevia = array_column(array_merge([$pendentePrevia], $pendentePrevia['outros_produtos'] ?? []), null, 'produto');
                            $tiposVenda = [];
                            foreach ($problemasPrevia as $problema) {
                                if (!isset($problema['produto'])) continue;
                                $tiposVenda[] = isset($problema['sugestao']['codigo'])
                                    ? ($problema['sugestao']['criterio'] ?? 'desconhecido') : 'sem';
                            }
                            $revisadosPrevia = [];
                            $vendaEmRevisao = $acompanhaRevisaoVenda && !$acompanhaAceiteEmLote
                                && $vendaPrevia['origem'] === $revisaoVendaAtual['origem'];
                        ?>
                            <tbody data-ivb-venda="<?= $envioApto ? 'apta' : 'pendente' ?>"
                                   data-origem="<?= (int)$vendaPrevia['origem'] ?>"
                                   data-centavos="<?= $centavosPorVenda[$vendaPrevia['origem']] ?? '' ?>"
                                   data-excluida="<?= isset($excluidasVenda[$vendaPrevia['origem']]) ? '1' : '0' ?>"
                                   data-tipos="<?= $escVenda(implode(',', array_unique($tiposVenda))) ?>"
                                   data-cms="<?= implode(',', $cmsPorVenda[$vendaPrevia['origem']] ?? []) ?>"
                                   <?= $vendaEmRevisao ? 'id="ivb-venda-revisada" data-ivb-revisada style="scroll-margin-top: 9rem"' : '' ?>>
                            <?php foreach ($itensPrevia as $itemPrevia): ?>
                                <?php
                                $codigoItemPrevia = $itemPrevia['produto'] ?? '';
                                $problemaItem = $problemasPrevia[$codigoItemPrevia] ?? [];
                                $sugestaoItem = $problemaItem['sugestao'] ?? [];
                                $podeRevisarItem = $podeUsarPrevia && $problemaItem && !isset($revisadosPrevia[$codigoItemPrevia])
                                    && ivbVendasMotivoPermiteSubstituto($problemaItem['motivo'] ?? null);
                                $revisadosPrevia[$codigoItemPrevia] = true;
                                ?>
                                <tr>
                                    <?php if ($primeiroItem): ?>
                                        <?php if ($podeUsarPrevia): ?>
                                        <td rowspan="<?= count($itensPrevia) ?>">
                                            <input class="form-check-input" type="checkbox" data-ivb-selecionar autocomplete="off"
                                                <?php if ($podeEnviarPrevia && $envioApto): ?>
                                                    form="<?= $escVenda($formPreviaVenda) ?>" name="vendas[]"
                                                <?php endif; ?>
                                                value="<?= (int)$vendaPrevia['origem'] ?>"
                                                aria-label="Selecionar venda <?= (int)$vendaPrevia['origem'] ?>">
                                        </td>
                                        <?php endif; ?>
                                        <th scope="rowgroup" rowspan="<?= count($itensPrevia) ?>">
                                            <?= (int)$vendaPrevia['origem'] ?>
                                            <?php if ($podeUsarPrevia): ?>
                                                <button type="button" hidden class="btn btn-link btn-sm text-nowrap p-0" data-ivb-excluir>Excluir da prévia</button>
                                                <small hidden class="text-danger" data-ivb-excluida>Excluída da prévia</small>
                                            <?php endif; ?>
                                            <?php if (ivbVendasMinutoValido($vendaPrevia['data_venda'] ?? null, $fusoVenda)): ?>
                                                <small class="d-block text-nowrap fw-normal"><?= $escVenda($formatarHoraVenda($vendaPrevia['data_venda'])) ?></small>
                                            <?php endif; ?>
                                        </th>
                                    <?php endif; ?>
                                    <td><?= $escVenda($itemPrevia['item'] ?? '—') ?></td>
                                    <td><strong><?= $escVenda($itemPrevia['produto'] ?? '—') ?></strong>
                                        <?php if (!empty($itemPrevia['descricao_original'])): ?>
                                            <small class="d-block" title="Descrição do código original no cadastro auxiliar"><?= $escVenda($itemPrevia['descricao_original']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= $escVenda($itemPrevia['quantidade'] ?? '—') ?></td>
                                    <td class="<?= !empty($itemPrevia['produto_alterado']) ? 'table-warning fw-bold' : '' ?>">
                                        <?php if (isset($itemPrevia['produto_auxiliar'])): ?>
                                            <?= $escVenda($itemPrevia['produto_auxiliar']) ?>
                                            <?php if (!empty($itemPrevia['produto_alterado'])): ?> · Substituição proposta<?php endif; ?>
                                            <?php if (!empty($itemPrevia['descricao_auxiliar'])): ?>
                                                <small class="d-block"><?= $escVenda($itemPrevia['descricao_auxiliar']) ?></small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if (isset($itemPrevia['saldo']) || isset($problemaItem['saldo'])): ?>
                                            <small class="d-block">Saldo para <?= $escVenda($itemPrevia['produto_auxiliar'] ?? $codigoItemPrevia) ?>:
                                                <?= $escVenda($itemPrevia['saldo'] ?? $problemaItem['saldo']) ?></small>
                                        <?php endif; ?>
                                        <?php if (isset($sugestaoItem['codigo'])): ?>
                                            <div class="mt-1"><strong>Sugestão: <?= $escVenda($sugestaoItem['codigo']) ?></strong>
                                                <small class="d-block"><?= $escVenda($sugestaoItem['descricao'] ?? '') ?></small>
                                                <small class="d-block">Saldo consultado: <?= $escVenda($sugestaoItem['saldo']) ?> (não reservado)</small>
                                                <small class="d-block"><?= $escVenda($criterioSugestaoVenda($sugestaoItem)) ?></small></div>
                                        <?php elseif (!isset($itemPrevia['produto_auxiliar'])): ?>
                                            <small><?= $problemaItem ? 'Sem sugestão' : 'Não avaliado' ?></small>
                                        <?php endif; ?>
                                        <?php if ($problemaItem): ?>
                                            <span class="d-block text-danger"><?= $escVenda($motivoIvbVenda($problemaItem['motivo'])) ?></span>
                                        <?php endif; ?>
                                        <?php if ($podeRevisarItem): ?>
                                            <?php if (isset($sugestaoItem['codigo'])): ?>
                                                <form method="post" action="?secao=vendas" class="my-1">
                                                    <?php $camposTrocaVenda($pedidoVenda, $inicioPedidoVenda, $vendaPrevia['origem'], $codigoItemPrevia); ?>
                                                    <input type="hidden" name="substituto" value="<?= $escVenda($sugestaoItem['codigo']) ?>">
                                                    <button class="btn btn-sm btn-outline-primary" name="integrar_vendas_manual"
                                                            data-ivb-aceite-tipo="<?= $escVenda($sugestaoItem['criterio'] ?? '') ?>"
                                                            value="<?= bin2hex(random_bytes(16)) ?>">Aceitar sugestão</button>
                                                </form>
                                            <?php endif; ?>
                                            <details class="my-1">
                                                <summary>Escolher outro</summary>
                                                <form method="post" action="?secao=vendas" class="d-flex flex-wrap align-items-end gap-2 mt-1">
                                                    <?php $camposTrocaVenda($pedidoVenda, $inicioPedidoVenda, $vendaPrevia['origem'], $codigoItemPrevia); ?>
                                                    <?php $listaAlternativas = 'ivb-alt-' . $pedidoVenda['id'] . '-' . (int)$vendaPrevia['origem'] . '-' . $codigoItemPrevia; ?>
                                                    <label>Código no auxiliar
                                                        <input class="form-control form-control-sm" name="substituto" inputmode="numeric"
                                                               <?= empty($sugestaoItem['alternativas']) ? '' : 'list="' . $escVenda($listaAlternativas) . '"' ?>
                                                               pattern="[0-9]{6}" maxlength="6" size="8" required>
                                                    </label>
                                                    <?php if (!empty($sugestaoItem['alternativas'])): ?>
                                                        <datalist id="<?= $escVenda($listaAlternativas) ?>">
                                                            <?php foreach ($sugestaoItem['alternativas'] as $alternativa): ?>
                                                                <option value="<?= $escVenda($alternativa['codigo']) ?>"
                                                                        label="<?= $escVenda($alternativa['descricao'] . ' · saldo ' . $alternativa['saldo'] . ' · ' . $criterioSugestaoVenda($alternativa)) ?>"></option>
                                                            <?php endforeach; ?>
                                                        </datalist>
                                                    <?php endif; ?>
                                                    <?php foreach ($problemaItem['itens_ajustaveis'] ?? [] as $ajusteItem): ?>
                                                        <label>Qtd. proposta (item <?= (int)$ajusteItem['item'] ?>)
                                                            <input class="form-control form-control-sm" name="quantidades_auxiliares[<?= (int)$ajusteItem['item'] ?>]"
                                                                   type="text" inputmode="numeric" pattern="[1-9][0-9]{0,8}" maxlength="9" size="8">
                                                        </label>
                                                    <?php endforeach; ?>
                                                    <button class="btn btn-sm btn-outline-primary" name="integrar_vendas_manual"
                                                            value="<?= bin2hex(random_bytes(16)) ?>">Conferir substituto</button>
                                                </form>
                                            </details>
                                        <?php endif; ?>
                                    </td>
                                    <td class="<?= !empty($itemPrevia['quantidade_alterada']) ? 'table-warning fw-bold' : '' ?>">
                                        <?= $escVenda(isset($sugestaoItem['codigo'])
                                            ? ($itemPrevia['quantidade'] ?? '—') : ($itemPrevia['quantidade_auxiliar'] ?? '—')) ?>
                                        <?php if (isset($sugestaoItem['codigo'])): ?><small class="d-block">Proposta</small><?php endif; ?>
                                        <?php if (!isset($sugestaoItem['codigo']) && !empty($itemPrevia['quantidade_alterada'])): ?> · Ajustada<?php endif; ?>
                                    </td>
                                    <?php if ($primeiroItem): ?>
                                        <td rowspan="<?= count($itensPrevia) ?>"><span class="badge <?= $envioApto ? 'text-bg-success' : 'text-bg-warning' ?>"><?= $envioApto ? 'Apta' : 'Pendente' ?></span>
                                            <?php if ($vendaEmRevisao): ?>
                                                <?php if ($revisaoAguardandoVenda): ?>
                                                    <strong class="d-block" role="status">Conferindo a sugestão…</strong>
                                                    <a href="?secao=vendas&amp;revisao_venda=<?= $escVenda($pedidoRevisaoVenda['id']) ?>#ivb-venda-revisada">Atualizar status</a>
                                                <?php elseif ($falhouRevisaoVenda): ?>
                                                    <strong class="d-block text-danger" role="status">Não foi possível concluir a revisão.</strong>
                                                <?php elseif ($envioApto): ?>
                                                    <strong class="d-block text-success" role="status">Sugestão aceita. Venda movida para Aptas.</strong>
                                                <?php else: ?>
                                                    <strong class="d-block" role="status">Revisão concluída. A venda ainda tem pendências.</strong>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <?php if ($pendentePrevia && (!$problemasPrevia || !array_intersect(
                                                array_keys($problemasPrevia), array_column($itensPrevia, 'produto')))): ?>
                                                <small class="d-block"><?= $escVenda($motivoIvbVenda($pendentePrevia['motivo'])) ?></small>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                </tr>
                                <?php $primeiroItem = false; ?>
                            <?php endforeach; ?>
                            </tbody>
                        <?php endforeach; ?>
                    </table>
                </div>
                <p data-ivb-vazio role="status" class="text-muted border-top py-3 mb-0" hidden></p>
              </div>
            <?php elseif ($principalVenda && $ePreviaVenda && isset($resultadoVenda['previa_vendas'])): ?>
                <p class="text-muted mb-2" role="status"><?= isset($pedidoVenda['config']['VendaPrincipal']) ? 'Venda não selecionada pelas regras desta prévia.' : 'Nenhuma venda encontrada no período.' ?></p>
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
            <?php foreach ($linhasPreviaVenda ? [] : ($pedidoVenda['resultado']['pendencias'] ?? []) as $pendenciaVenda): ?>
                <div>Venda <?= $escVenda($pendenciaVenda['origem'] ?? '') ?> · <?= $escVenda($pendenciaVenda['produto'] ?? '') ?>
                    · <?= $escVenda($motivoIvbVenda($pendenciaVenda['motivo'] ?? '')) ?>
                    <?php if (isset($pendenciaVenda['quantidade'])): ?> · Qtd. original: <?= $escVenda($pendenciaVenda['quantidade']) ?><?php endif; ?>
                    <?php if (isset($pendenciaVenda['motivo_revisao'])): ?> · <?= $escVenda($pendenciaVenda['motivo_revisao']) ?><?php endif; ?>
                    <?php if (isset($pendenciaVenda['sugestao']['codigo'])): ?>
                        · Sugestão: <?= $escVenda($pendenciaVenda['sugestao']['codigo']) ?>
                        · <?= $escVenda($criterioSugestaoVenda($pendenciaVenda['sugestao'])) ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php if ($principalVenda): ?>
            </article>
        <?php else: ?>
            </details>
            <?php if ($indicePedidoVenda === count($ultimosVenda) - 1): ?>
                </div></details>
            <?php endif; ?>
        <?php endif; ?>
    <?php endforeach; ?>
</section>
<script src="ivb_vendas_previa.js?v=<?= (int)filemtime(__DIR__ . '/ivb_vendas_previa.js') ?>" defer></script>
