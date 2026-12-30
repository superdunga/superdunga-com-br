<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/importacao_pluxee.php';
if ((int)($_SESSION['empresa_id'] ?? 0) !== 1 || !moduloPermitido($pdo_master, 1, 'fechamento_pluxee_comercial')) {
    http_response_code(403);
    exit;
}
$csrf = $_SESSION['csrf_pluxee'] ?? ($_SESSION['csrf_pluxee'] = bin2hex(random_bytes(32)));
$erro = null;
$mensagem = null;
$vendas = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Sessão inválida. Atualize a página.');
        }
        if (isset($_POST['confirmar'])) {
            $previa = $_SESSION['pluxee_comercial_previa'] ?? null;
            if (!$previa || !hash_equals($previa['token'], (string)$_POST['confirmar'])
                || $previa['expira'] < time()) {
                throw new RuntimeException('Prévia expirada ou já utilizada. Selecione o arquivo novamente.');
            }
            if (($previa['tipo'] ?? '') !== 'vendas') {
                throw new RuntimeException('Gere uma nova prévia com o extrato de vendas Pluxee.');
            }
            [$novos, $duplicados] = pluxeeImportarComercial($pdo_master, $previa['vendas'], $previa['arquivo']);
            $mensagem = "Importados: $novos. Duplicados ignorados: $duplicados.";
            unset($_SESSION['pluxee_comercial_previa']);
        } else {
            unset($_SESSION['pluxee_comercial_previa']);
            $arquivo = $_FILES['arquivo'] ?? [];
            if (($arquivo['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($arquivo['tmp_name'])) {
                throw new RuntimeException('Selecione o extrato da Pluxee e tente novamente.');
            }
            if (strtolower(pathinfo($arquivo['name'], PATHINFO_EXTENSION)) !== 'xlsx' || $arquivo['size'] > 4194304) {
                throw new RuntimeException('Selecione o XLSX de vendas da Pluxee de até 4 MB.');
            }
            $vendas = pluxeeVendas(pluxeeLerXlsx($arquivo['tmp_name']));
            if ($vendas) {
                $_SESSION['pluxee_comercial_previa'] = ['token' => bin2hex(random_bytes(32)), 'expira' => time() + 900,
                    'arquivo' => basename($arquivo['name']), 'tipo' => 'vendas', 'vendas' => $vendas];
            }
        }
    } catch (PDOException $e) {
        $erro = 'Não foi possível gravar os recebíveis Pluxee. Confira o cadastro e os campos financeiros.';
    } catch (Throwable $e) {
        $erro = $e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível ler o extrato Pluxee.';
    }
}
require '../../layout/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 fw-bold mb-1">Pluxee Alimentação · Comercial</h1>
        <span class="text-muted">COMERCIAL VRS LTDA · 58.742.902/0001-83</span>
    </div>
    <a href="importar_recebimentos.php" class="btn btn-outline-secondary">Voltar</a>
</div>
<p>CM 15 · Taxa de 3,6% · Pagamento conforme o extrato</p>
<?php if ($mensagem): ?>
    <div class="alert alert-success" role="status"><?= htmlspecialchars($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro): ?>
    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($erro) ?></div>
<?php endif; ?>
<form method="post" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
    <div class="col-md-8">
        <label class="form-label" for="arquivo">Extrato de vendas Pluxee (XLSX)</label>
        <input class="form-control" type="file" id="arquivo" name="arquivo" accept=".xlsx" required>
    </div>
    <div class="col-md-auto"><button class="btn btn-primary">Gerar prévia</button></div>
</form>
<?php if ($vendas !== null): ?>
    <h2 class="h5">Prévia de vendas · <?= count($vendas) ?> registro(s)</h2>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle">
            <thead class="table-dark"><tr>
                <th>Data</th><th>Autorização</th>
                <th>Previsão</th><th class="text-end">Bruto</th><th class="text-end">Taxa</th><th class="text-end">Líquido</th>
            </tr></thead>
            <tbody>
            <?php foreach ($vendas as $venda): ?>
                <tr><td><?= (new DateTimeImmutable($venda['data']))->format('d/m/Y') ?></td>
                    <td><?= $venda['autorizacao'] ?></td>
                    <td><?= (new DateTimeImmutable($venda['prevista']))->format('d/m/Y') ?></td>
                    <?php foreach ([$venda['centavos'], $venda['taxa'], $venda['centavos'] - $venda['taxa']] as $valor): ?>
                        <td class="text-end">R$ <?= number_format($valor / 100, 2, ',', '.') ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php $bruto = array_sum(array_column($vendas, 'centavos')); $taxa = array_sum(array_column($vendas, 'taxa')); ?>
            <tfoot><tr><th colspan="3">Total</th>
                <?php foreach ([$bruto, $taxa, $bruto - $taxa] as $valor): ?>
                    <th class="text-end">R$ <?= number_format($valor / 100, 2, ',', '.') ?></th>
                <?php endforeach; ?>
            </tr></tfoot>
        </table>
    </div>
    <?php if ($vendas): ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="confirmar" value="<?= $_SESSION['pluxee_comercial_previa']['token'] ?>">
            <button class="btn btn-primary">Confirmar importação · CM 15</button>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php require '../../layout/footer.php'; ?>
