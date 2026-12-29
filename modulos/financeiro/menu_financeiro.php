<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/modulos.php';
require '../../layout/header.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);

$opcoes = [
    [
        'titulo' => 'Contas a Receber',
        'descricao' => 'Acompanhe carteiras e titulos em aberto por tipo de recebimento.',
        'href' => 'contas_receber.php',
        'modulo' => 'financeiro',
        'icone' => 'CR',
        'botao' => 'btn-primary',
    ],
    [
        'titulo' => 'Contas a Pagar',
        'descricao' => 'Acompanhe compras e parcelas em aberto por fornecedor, documento e vencimento.',
        'href' => 'contas_pagar.php',
        'modulo' => 'financeiro',
        'icone' => 'CP',
        'botao' => 'btn-success',
    ],
    [
        'titulo' => 'Contas',
        'descricao' => 'Extrato financeiro por conta, com saldos, creditos, debitos e base para conciliacao bancaria.',
        'href' => 'contas.php',
        'modulo' => 'financeiro',
        'icone' => 'BC',
        'botao' => 'btn-info',
    ],
    [
        'titulo' => 'Configuração de Recebíveis',
        'descricao' => 'Defina as contas intermediárias e de baixa por origem e CM.',
        'href' => 'config_recebiveis.php',
        'modulo' => 'financeiro_config_recebiveis',
        'icone' => 'RC',
        'botao' => 'btn-primary',
    ],
    [
        'titulo' => 'Conciliacao de Extratos',
        'descricao' => 'Importe extratos bancarios e compare com os lancamentos das contas do sistema.',
        'href' => 'conciliacao_extratos.php',
        'modulo' => 'financeiro_conciliacao_extratos',
        'icone' => 'EX',
        'botao' => 'btn-warning',
    ],
    [
        'titulo' => 'Conciliacao de Cartao de Credito',
        'descricao' => 'Importe faturas, vincule despesas existentes e crie somente os lancamentos que estiverem faltando.',
        'href' => 'conciliacao_cartao_credito.php',
        'modulo' => 'financeiro_conciliacao_cartao',
        'icone' => 'NC',
        'botao' => 'btn-primary',
    ],
    [
        'titulo' => 'Cartao de Credito',
        'descricao' => 'Controle de faturas, lancamentos e conferencias de cartoes de credito.',
        'href' => 'cartao_credito.php',
        'modulo' => 'financeiro_cartao_credito',
        'icone' => 'CC',
        'botao' => 'btn-secondary',
    ],
];

if (strtoupper((string)($_SESSION['nivel'] ?? '')) === 'MASTER') {
    $opcoes[] = [
        'titulo' => 'Cadastro de Taxas de Adquirentes',
        'descricao' => 'Configure taxas por adquirente, grupo, operacao, bandeira e parcelas.',
        'href' => 'cadastro_taxas_adquirentes.php',
        'modulo' => 'financeiro',
        'icone' => 'TX',
        'botao' => 'btn-dark',
    ];
    $opcoes[] = [
        'titulo' => 'Relatorio dos Recebimentos',
        'descricao' => 'Consulte as transacoes importadas e confira taxas aplicadas pelas adquirentes.',
        'href' => 'importacao_recebimentos.php',
        'modulo' => 'financeiro',
        'icone' => 'IR',
        'botao' => 'btn-dark',
    ];
}

$opcoes = filtrarOpcoesPorModulo($pdo_master, $empresaId, $opcoes);
?>

<section class="mb-4">
    <div class="p-4 p-lg-5 bg-white border rounded-2 shadow-sm">
        <div class="row align-items-center g-3">
            <div class="col-lg-8">
                <span class="badge text-bg-primary mb-3">Modulo</span>
                <h1 class="h3 fw-bold mb-2">Financeiro</h1>
                <p class="text-muted mb-0">Central para organizar contas, pagamentos, recebimentos e controles financeiros.</p>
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
            <div class="col-md-6 col-xl-4">
                <div class="card module-card h-100 shadow-sm">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex align-items-start gap-3 mb-3">
                            <div class="module-icon"><?= htmlspecialchars($opcao['icone']) ?></div>
                            <div>
                                <h2 class="h6 fw-bold mb-1"><?= htmlspecialchars($opcao['titulo']) ?></h2>
                                <p class="text-muted small mb-0"><?= htmlspecialchars($opcao['descricao']) ?></p>
                            </div>
                        </div>
                        <?php if (!empty($opcao['desabilitado'])): ?>
                            <button type="button" class="btn btn-outline-secondary mt-auto w-100" disabled>Em preparacao</button>
                        <?php else: ?>
                            <a href="<?= htmlspecialchars($opcao['href']) ?>" class="btn <?= htmlspecialchars($opcao['botao']) ?> mt-auto w-100">Acessar</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        <?php if (empty($opcoes)): ?>
            <div class="col-12">
                <div class="alert alert-info mb-0">Nenhum modulo financeiro liberado para esta empresa.</div>
            </div>
        <?php endif; ?>
    </div>
</section>

<?php require '../../layout/footer.php'; ?>
