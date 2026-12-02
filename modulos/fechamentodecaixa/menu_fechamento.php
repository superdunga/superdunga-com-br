<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/modulos.php';
require_once __DIR__ . '/ivb_acesso.php';
require '../../layout/header.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);

$opcoes = [
    [
        'titulo' => 'Fechamento de Caixa',
        'descricao' => 'Lance e confira fechamentos diarios de caixa.',
        'href' => 'fechamento_caixa.php',
        'modulo' => 'fechamento_caixa',
        'icone' => 'FC',
        'botao' => 'btn-primary',
    ],
    [
        'titulo' => 'Conciliacao de Dinheiro',
        'descricao' => 'Concilie valores em dinheiro e acompanhe divergencias.',
        'href' => 'conciliacao_dinheiro.php',
        'modulo' => 'fechamento_dinheiro',
        'icone' => '$',
        'botao' => 'btn-success',
    ],
    [
        'titulo' => 'Recebimentos',
        'descricao' => 'Importe arquivos, concilie recebiveis e valide clientes.',
        'href' => 'menu_recebimentos.php',
        'modulo' => 'fechamento_importar_recebimentos',
        'icone' => 'RC',
        'botao' => 'btn-warning',
    ],
    [
        'titulo' => 'Resumo Vendas a Prazo',
        'descricao' => 'Visualize o resumo consolidado das vendas a prazo.',
        'href' => 'resumo_prazo.php',
        'modulo' => 'fechamento_resumo_prazo',
        'icone' => 'RP',
        'botao' => 'btn-info',
    ],
    [
        'titulo' => 'Metas de Vendas',
        'descricao' => 'Acompanhe meta mensal, evolucao e previsao de fechamento.',
        'href' => 'metas_vendas.php',
        'modulo' => 'fechamento_metas_vendas',
        'icone' => 'MV',
        'botao' => 'btn-dark',
    ],
    [
        'titulo' => 'Cupons fiscais',
        'descricao' => 'Compare cupons, notas fiscais e recebiveis por dia.',
        'href' => 'cupons_fiscais.php',
        'modulo' => 'fechamento_cupons_fiscais',
        'icone' => 'CF',
        'botao' => 'btn-primary',
    ],
];

$opcoes = filtrarOpcoesPorModulo($pdo_master, $empresaId, $opcoes);

if (ivbSecoesPermitidas($pdo_master, $empresaId, (string)($_SESSION['nivel'] ?? ''), (int)($_SESSION['usuario_id'] ?? 0))) {
    $opcoes[] = [
        'titulo' => 'Integração de Vendas',
        'descricao' => 'IVB',
        'href' => 'integracao_vendas.php',
        'icone' => 'IVB',
        'botao' => 'btn-primary',
    ];
}
?>

<section class="mb-4">
    <div class="p-4 p-lg-5 bg-white border rounded-2 shadow-sm">
        <div class="row align-items-center g-3">
            <div class="col-lg-8">
                <span class="badge text-bg-warning mb-3">Modulo</span>
                <h1 class="h3 fw-bold mb-2">Fechamento e Conciliacao de Caixa</h1>
                <p class="text-muted mb-0">Central de fechamento, importacao e conferencia das rotinas de caixa.</p>
            </div>
            <div class="col-lg-4 text-lg-end">
                <a href="../../index.php" class="btn btn-outline-secondary">Voltar ao painel</a>
            </div>
        </div>
    </div>
</section>

<section>
    <div class="row g-3">
        <?php foreach ($opcoes as $opcao): ?>
            <div class="col-md-6 col-xl-3">
                <div class="card module-card h-100 shadow-sm">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex align-items-start gap-3 mb-3">
                            <div class="module-icon"><?= htmlspecialchars($opcao['icone']) ?></div>
                            <div>
                                <h2 class="h6 fw-bold mb-1"><?= htmlspecialchars($opcao['titulo']) ?></h2>
                                <p class="text-muted small mb-0"><?= htmlspecialchars($opcao['descricao']) ?></p>
                            </div>
                        </div>
                        <a href="<?= htmlspecialchars($opcao['href']) ?>" class="btn <?= htmlspecialchars($opcao['botao']) ?> mt-auto w-100">Acessar</a>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if (empty($opcoes)): ?>
            <div class="col-12">
                <div class="alert alert-info mb-0">Nenhum modulo de fechamento liberado para esta empresa.</div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require '../../layout/footer.php'; ?>
