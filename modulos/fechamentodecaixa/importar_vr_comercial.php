<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/importacao_vr.php';
if ((int)($_SESSION['empresa_id'] ?? 0) !== 1 || !moduloPermitido($pdo_master, 1, 'fechamento_vr_comercial')) {
    http_response_code(403);
    exit;
}
$csrf = $_SESSION['csrf_vr'] ?? ($_SESSION['csrf_vr'] = bin2hex(random_bytes(32)));
$reembolso = false;
$podeConfirmar = true;
$erro = null;
$mensagem = null;
$vendas = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new RuntimeException('Sessão inválida. Atualize a página.');
        }
        if (isset($_POST['confirmar'])) {
            $previa = $_SESSION['vr_comercial_previa'] ?? null;
            if (!$previa || !hash_equals($previa['token'], (string)$_POST['confirmar'])
                || $previa['expira'] < time()) {
                throw new RuntimeException('Prévia expirada ou já utilizada. Selecione o arquivo novamente.');
            }
            if (($previa['tipo'] ?? '') === 'reembolsos') {
                [$novos, $total] = vrAplicarGuias($pdo_master, $previa['vendas'], $previa['arquivo']);
                $mensagem = "Recebíveis criados: $novos. Atualizados: $total.";
            } elseif (($previa['tipo'] ?? '') === 'vendas') {
                [$novos, $duplicados] = vrImportarComercial($pdo_master, $previa['vendas'], $previa['arquivo']);
                $mensagem = "Importados: $novos. Duplicados ignorados: $duplicados.";
            } else {
                throw new RuntimeException('Gere uma nova prévia.');
            }
            unset($_SESSION['vr_comercial_previa']);
        } else {
            unset($_SESSION['vr_comercial_previa']);
            $arquivo = $_FILES['arquivo'] ?? [];
            if (($arquivo['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($arquivo['tmp_name'])) {
                throw new RuntimeException('Selecione o extrato da VR e tente novamente.');
            }
            $extrato = vrExtratoComercial($arquivo['tmp_name'], strtolower(pathinfo($arquivo['name'], PATHINFO_EXTENSION)));
            $reembolso = $extrato['tipo'] === 'reembolsos';
            $vendas = $reembolso ? vrConferirGuias($pdo_master, $extrato['linhas']) : $extrato['linhas'];
            if ($reembolso) {
                $podeConfirmar = !array_filter(array_column($vendas, 'motivo'))
                    && (array_filter(array_column($vendas, 'criar')) || array_filter(array_column($vendas, 'alteracoes')));
            }
            if ($podeConfirmar && $vendas) {
                $_SESSION['vr_comercial_previa'] = ['token' => bin2hex(random_bytes(32)), 'expira' => time() + 900,
                    'arquivo' => basename($arquivo['name']), 'tipo' => $extrato['tipo'], 'vendas' => $vendas];
            }
        }
    } catch (PDOException $e) {
        $erro = 'Não foi possível gravar os recebíveis VR. Confira o cadastro e os campos financeiros.';
    } catch (Throwable $e) {
        $erro = $e instanceof RuntimeException ? $e->getMessage() : 'Não foi possível ler o extrato VR.';
    }
}
require '../../layout/header.php';
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div>
        <h1 class="h3 fw-bold mb-1">VR Alimentação PAT · Comercial</h1>
        <span class="text-muted">COMERCIAL VRS LTDA · 58.742.902/0001-83</span>
    </div>
    <a href="importar_recebimentos.php" class="btn btn-outline-secondary">Voltar</a>
</div>
<p>CM 15 · Previsão: 3,6% e D+15 · Reembolso conforme guia da VR</p>
<?php if ($mensagem): ?>
    <div class="alert alert-success" role="status"><?= htmlspecialchars($mensagem) ?></div>
<?php endif; ?>
<?php if ($erro): ?>
    <div class="alert alert-danger" role="alert"><?= htmlspecialchars($erro) ?></div>
<?php endif; ?>
<form method="post" enctype="multipart/form-data" class="row g-2 align-items-end mb-4">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
    <div class="col-md-8">
        <label class="form-label" for="arquivo">Extrato de vendas ou reembolsos VR (ZIP ou TXT)</label>
        <input class="form-control" type="file" id="arquivo" name="arquivo" accept=".zip,.txt" required>
    </div>
    <div class="col-md-auto"><button class="btn btn-primary">Gerar prévia</button></div>
</form>
<?php if ($vendas !== null): ?>
    <h2 class="h5">Prévia de <?= $reembolso ? 'reembolsos' : 'vendas' ?> · <?= count($vendas) ?> registro(s)</h2>
    <?php if ($reembolso && array_filter(array_column($vendas, 'motivo'))): ?>
        <p class="alert alert-warning">Há guias pendentes. Nenhuma atualização foi aplicada.</p>
    <?php endif; ?>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle">
            <thead class="table-dark"><tr>
                <?= $reembolso ? '<th>Corte</th><th>Guia</th><th>Situação VR</th><th>Conferência</th>' : '<th>Data</th><th>Hora</th><th>Autorização</th>' ?>
                <th>Previsão</th><th class="text-end">Bruto</th><th class="text-end">Taxa</th><th class="text-end">Líquido</th>
            </tr></thead>
            <tbody>
            <?php foreach ($vendas as $venda): ?>
                <tr><td><?= (new DateTimeImmutable($venda['data']))->format('d/m/Y') ?></td>
                    <?php if ($reembolso): ?>
                        <td><?= $venda['numero'] ?></td><td><?= htmlspecialchars($venda['status']) ?></td>
                        <td><?= htmlspecialchars($venda['criar'] ? 'Criar recebível consolidado na data do corte' :
                            ($venda['motivo'] ?: ($venda['alteracoes'] ? count($venda['alteracoes']).' a atualizar' : 'Já conferida'))) ?></td>
                    <?php else: ?>
                        <td><?= $venda['hora'] ?></td><td><?= $venda['autorizacao'] ?></td>
                    <?php endif; ?>
                    <td><?= (new DateTimeImmutable($venda['prevista']))->format('d/m/Y') ?></td>
                    <?php foreach ([$venda['centavos'], $venda['taxa'], $venda['centavos'] - $venda['taxa']] as $valor): ?>
                        <td class="text-end">R$ <?= number_format($valor / 100, 2, ',', '.') ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
            <?php $bruto = array_sum(array_column($vendas, 'centavos')); $taxa = array_sum(array_column($vendas, 'taxa')); ?>
            <tfoot><tr><th colspan="<?= $reembolso ? 5 : 4 ?>">Total</th>
                <?php foreach ([$bruto, $taxa, $bruto - $taxa] as $valor): ?>
                    <th class="text-end">R$ <?= number_format($valor / 100, 2, ',', '.') ?></th>
                <?php endforeach; ?>
            </tr></tfoot>
        </table>
    </div>
    <?php if ($vendas && $podeConfirmar): ?>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
            <input type="hidden" name="confirmar" value="<?= $_SESSION['vr_comercial_previa']['token'] ?>">
            <button class="btn btn-primary">Confirmar importação · CM 15</button>
        </form>
    <?php endif; ?>
<?php endif; ?>
<?php require '../../layout/footer.php'; ?>
