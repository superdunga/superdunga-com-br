<?php
// Only rendered by the authorized catalog and sales sections of the IVB.
if (!isset($secaoIvb, $secoesIvb[$secaoIvb]) || !in_array($secaoIvb, ['cadastros', 'vendas'], true)
    || ivbEmpresaEnv($empresaId, 'IVB_PRODUCAO_CANAL') !== 'S'
    || !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
    return;
}
require_once __DIR__ . '/ivb_producao_canal.php';
$disparoIvbProducao = ivbProducaoCanalDisparoHabilitado($empresaId);

$rotulosIvbProducao = [
    'sem_lote' => 'Nenhum lote manual aberto.',
    'aplicar_auxiliar' => 'Aguardando confirmação do auxiliar.',
    'marcar_principal' => 'Auxiliar confirmado. Aguardando marcação no principal.',
    'concluido' => 'Etapa confirmada nos dois servidores.',
    'conferencia_manual' => 'Execução bloqueada. Conferência manual necessária.',
    'indisponivel' => 'Não foi possível consultar a fila de produção.',
];
try {
    $estadoIvbProducao = ivbProducaoCanalTransacao(static function (array $estado) use ($empresaId, $secaoIvb): array {
        $historico = array_filter($estado['historico'] ?? [], static function (array $evento) use ($empresaId, $secaoIvb): bool {
            return $evento['empresa'] === $empresaId && (($evento['fase'] === 'vendas_aptas') === ($secaoIvb === 'vendas'));
        });
        return ['passo' => $estado['passo'] ?? 'sem_lote', 'fase' => $estado['pedido']['fase'] ?? '',
            'historico' => array_reverse($historico)];
    }, $empresaId);
} catch (Throwable $erroIvbProducao) {
    error_log('IVB painel producao: ' . get_class($erroIvbProducao));
    $estadoIvbProducao = ['passo' => 'indisponivel', 'fase' => ''];
}
$rotuloIvbProducao = $rotulosIvbProducao[$estadoIvbProducao['passo']] ?? $rotulosIvbProducao['indisponivel'];
$fasesIvbProducao = ['cadastros' => 'Cadastros', 'compras_cte' => 'Compras e CT-e', 'vendas_aptas' => 'Vendas aptas'];
$faseIvbProducao = $fasesIvbProducao[$estadoIvbProducao['fase']] ?? '';
?>
<section class="border rounded p-3 mb-3" aria-labelledby="ivb-producao-titulo">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <h2 id="ivb-producao-titulo" class="h6 mb-0">Execução em produção</h2>
        <span class="badge bg-secondary">Manual</span>
    </div>
    <p class="mb-0"><?= htmlspecialchars($rotuloIvbProducao, ENT_QUOTES, 'UTF-8') ?></p>
    <?php if ($faseIvbProducao !== ''): ?>
        <div class="small text-muted"><?= htmlspecialchars($faseIvbProducao, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($disparoIvbProducao && $estadoIvbProducao['passo'] !== 'conferencia_manual'): ?>
        <form method="post" action="integracao_vendas.php?secao=<?= $secaoIvb ?>" class="mt-2">
            <input type="hidden" name="csrf_ivb_producao" value="<?= htmlspecialchars($_SESSION['ivb_previa_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <button type="submit" class="btn btn-outline-primary btn-sm" name="disparar_ivb_producao" value="1">
                <?= $secaoIvb === 'cadastros' ? 'Executar cadastros e entradas' : 'Integrar vendas aptas' ?>
            </button>
        </form>
    <?php endif; ?>
    <?php if (!empty($_SESSION['ivb_producao_aviso'])): ?>
        <p class="small mt-2 mb-0"><?= htmlspecialchars($_SESSION['ivb_producao_aviso'], ENT_QUOTES, 'UTF-8') ?></p>
        <?php $_SESSION['ivb_producao_aviso'] = null; ?>
    <?php endif; ?>
</section>
<?php if (!empty($estadoIvbProducao['historico'])): ?>
<section class="mb-4" aria-labelledby="ivb-historico-titulo">
    <h2 class="h6" id="ivb-historico-titulo">Histórico de execução</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr><th scope="col">Data e hora</th><th scope="col">Etapa</th><th scope="col">Situação</th><th scope="col">Operador</th></tr></thead>
            <tbody>
            <?php foreach ($estadoIvbProducao['historico'] as $evento): ?>
                <?php $hora = (new DateTimeImmutable($evento['em_utc']))->setTimezone(new DateTimeZone('America/Sao_Paulo')); ?>
                <tr>
                    <td><?= $hora->format('d/m/Y H:i:s') ?></td>
                    <td><?= htmlspecialchars($fasesIvbProducao[$evento['fase']] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= htmlspecialchars($rotulosIvbProducao[$evento['situacao']] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                    <td><?= $evento['operador'] === null ? '—' : (int)$evento['operador'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
