<?php
if (PHP_SAPI !== 'cli-server' || ($empresaId ?? null) !== 1
    || ($_SESSION['nivel'] ?? null) !== 'MASTER' || !getenv('USERPROFILE')) {
    return;
}

$arquivoHomologacaoIvb = getenv('USERPROFILE') . '/Downloads/ivb_relatorio_homologacao_empresa1.json';
$conteudoHomologacaoIvb = is_readable($arquivoHomologacaoIvb)
    ? file_get_contents($arquivoHomologacaoIvb, false, null, 0, 1048577) : false;
$homologacaoIvb = is_string($conteudoHomologacaoIvb) && strlen($conteudoHomologacaoIvb) <= 1048576
    ? json_decode($conteudoHomologacaoIvb, true, 16) : null;
if (($homologacaoIvb['formato'] ?? null) !== 'superdunga-ivb-relatorio-homologacao-vendas-v1'
    || ($homologacaoIvb['empresa'] ?? null) !== 1 || ($homologacaoIvb['dados_ficticios'] ?? null) !== true
    || ($homologacaoIvb['situacao'] ?? null) !== 'concluido_em_homologacao'
    || !is_string($homologacaoIvb['lote_id'] ?? null) || !preg_match('/^[a-f0-9]{32}$/D', $homologacaoIvb['lote_id'])
    || !is_array($homologacaoIvb['vendas'] ?? null) || !is_array($homologacaoIvb['estoques'] ?? null)) {
    return;
}

$estadoHomologacaoIvb = [
    'apta' => 'Apta', 'integrada' => 'Integrada', 'ja_integrada' => 'Já integrada', 'pendente_revisao' => 'Pendente',
];
$motivoHomologacaoIvb = [
    'produto_ausente' => 'Produto ausente no auxiliar',
    'descricao_original_indisponivel' => 'Descrição do produto original indisponível no auxiliar',
    'saldo_insuficiente' => 'Saldo insuficiente',
    'saldo_indisponivel' => 'Saldo indisponível',
    'substituicao_nao_aprovada' => 'Substituição não aprovada',
    'substituicao_desativada' => 'Substituição desativada pela configuração de estoque',
    'venda_alterada_apos_previa' => 'Venda alterada depois da prévia',
    'venda_ausente_na_origem' => 'Venda não localizada na origem',
    'venda_fora_da_data_inicial' => 'Venda sem data ou anterior à data inicial configurada',
    'referencia_ambigua' => 'Referência ambígua no auxiliar',
    'origem_marcada_sem_destino' => 'Venda marcada sem vínculo no auxiliar',
    'itens_divergentes' => 'Itens divergentes no auxiliar',
    'marcacao_origem_inconsistente' => 'Marcação inconsistente na origem',
];
$quantidadeHomologacaoIvb = static function ($valor): string {
    if (!is_string($valor) || !preg_match('/^-?[0-9]{1,18}(?:\.[0-9]{1,8})?$/D', $valor)) {
        return '—';
    }
    if (strpos($valor, '.') === false) {
        return $valor;
    }
    return str_replace('.', ',', rtrim(rtrim($valor, '0'), '.'));
};
$totaisHomologacaoIvb = ['integrada' => 0, 'ja_integrada' => 0, 'pendente_revisao' => 0];
foreach ($homologacaoIvb['vendas'] as $vendaHomologacaoIvb) {
    $status = $vendaHomologacaoIvb['situacao'] ?? null;
    if (!is_array($vendaHomologacaoIvb) || !is_int($vendaHomologacaoIvb['venda_origem'] ?? null)
        || !is_string($status) || !isset($totaisHomologacaoIvb[$status])
        || !is_string($vendaHomologacaoIvb['situacao_na_previa'] ?? null)
        || !isset($estadoHomologacaoIvb[$vendaHomologacaoIvb['situacao_na_previa']])) {
        return;
    }
    $totaisHomologacaoIvb[$status]++;
}
?>
<section id="homologacao-vendas-ivb" class="pb-3 mb-4 border-bottom" aria-labelledby="homologacao-vendas-ivb-titulo">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 id="homologacao-vendas-ivb-titulo" class="h5 mb-0">Resultado da homologação</h2>
        <span class="badge text-bg-warning">Dados fictícios</span>
    </div>
    <div class="d-flex flex-wrap gap-3 mb-3">
        <span><strong><?= $totaisHomologacaoIvb['integrada'] ?></strong> integradas na cópia</span>
        <span><strong><?= $totaisHomologacaoIvb['ja_integrada'] ?></strong> já integradas</span>
        <span><strong><?= $totaisHomologacaoIvb['pendente_revisao'] ?></strong> pendentes</span>
        <small class="text-muted align-self-center" title="<?= $homologacaoIvb['lote_id'] ?>">Lote <code><?= substr($homologacaoIvb['lote_id'], 0, 8) ?></code></small>
    </div>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-2">
            <caption class="visually-hidden">Vendas do lote de homologação</caption>
            <thead><tr><th scope="col">Venda</th><th scope="col">Prévia</th><th scope="col">Resultado</th><th scope="col">Auxiliar</th><th scope="col">Motivo</th></tr></thead>
            <tbody>
                <?php foreach ($homologacaoIvb['vendas'] as $vendaHomologacaoIvb): ?>
                    <?php
                    $motivo = $vendaHomologacaoIvb['motivo'] ?? null;
                    $rotuloMotivo = is_string($motivo) ? ($motivoHomologacaoIvb[$motivo] ?? 'Revisar venda') : '—';
                    ?>
                    <tr>
                        <th scope="row"><?= $vendaHomologacaoIvb['venda_origem'] ?></th>
                        <td><?= $estadoHomologacaoIvb[$vendaHomologacaoIvb['situacao_na_previa']] ?></td>
                        <td><?= $estadoHomologacaoIvb[$vendaHomologacaoIvb['situacao']] ?></td>
                        <td><?= is_int($vendaHomologacaoIvb['venda_auxiliar'] ?? null) ? $vendaHomologacaoIvb['venda_auxiliar'] : '—' ?></td>
                        <td><?= $rotuloMotivo ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <details class="mt-2">
        <summary class="fw-semibold">Estoque medido no auxiliar de teste</summary>
        <div class="table-responsive mt-2">
            <table class="table table-sm align-middle mb-1">
                <thead><tr><th scope="col">Produto</th><th scope="col">Antes</th><th scope="col">Depois</th></tr></thead>
                <tbody>
                    <?php foreach ($homologacaoIvb['estoques'] as $estoqueHomologacaoIvb): ?>
                        <?php if (is_string($estoqueHomologacaoIvb['produto'] ?? null)): ?>
                            <tr>
                                <th scope="row"><?= $textoParametroIvb($estoqueHomologacaoIvb['produto']) ?></th>
                                <td><?= $quantidadeHomologacaoIvb($estoqueHomologacaoIvb['antes'] ?? null) ?></td>
                                <td><?= $quantidadeHomologacaoIvb($estoqueHomologacaoIvb['depois'] ?? null) ?></td>
                            </tr>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </details>
</section>
