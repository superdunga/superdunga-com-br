<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/importacao_bb_pix.php';
if ((int)($_SESSION['empresa_id'] ?? 0) !== 1 || !moduloPermitido($pdo_master, 1, 'fechamento_importar_recebimentos')) {
    http_response_code(403);
    exit;
}
$chave = $_GET['grupo'] ?? '';
if (!is_string($chave) || !isset(BB_PIX_CONTAS[$chave])) { http_response_code(400); exit; }
$bb = BB_PIX_CONTAS[$chave];
$sessao = 'previa_bb_pix_' . $chave;
$csrf = $_SESSION['csrf_bb_pix'] ?? ($_SESSION['csrf_bb_pix'] = bin2hex(random_bytes(32)));
$usuario = (int)$_SESSION['usuario_id'];
$previa = null;
$erro = $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) throw new DomainException('Sessão inválida.');
        $salvo = $_SESSION[$sessao] ?? null;
        unset($_SESSION[$sessao]);
        if (isset($_POST['confirmar'])) {
            if (!isset($salvo['dados']['devolucoes']) || $salvo['usuario'] !== $usuario || $salvo['expira'] < time()
                || !hash_equals($salvo['token'], (string)$_POST['confirmar'])) {
                throw new DomainException('Prévia expirada. Selecione o arquivo novamente.');
            }
            $n = bbPixConfirmar($pdo_master, $salvo['dados'], $salvo['novos']);
            $bloqueados = count($salvo['novos']) - $n;
            $msg = "Importados: $n. Bloqueados na reconferência: $bloqueados.";
        } else {
            $f = $_FILES['arquivo'] ?? [];
            if (($f['error'] ?? -1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])
                || $f['size'] > 5242880 || strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'ofx') {
                throw new DomainException('Escolha um arquivo OFX de até 5 MB.');
            }
            $dados = bbPixLer(file_get_contents($f['tmp_name']), $chave);
            $dados['arquivo'] = basename($f['name']);
            $previa = bbPixPrevia($pdo_master, $dados);
            if ($previa['novos']) {
                $token = bin2hex(random_bytes(32));
                $_SESSION[$sessao] = ['dados'=>$dados, 'novos'=>array_fill_keys(array_keys($previa['novos']), true),
                    'usuario'=>$usuario, 'token'=>$token, 'expira'=>time()+900];
            }
        }
    } catch (Throwable $e) {
        $previa = null;
        $erro = $e instanceof DomainException ? $e->getMessage() : 'Não foi possível processar o extrato. Confira os recebíveis antes de tentar novamente.';
    }
}
require '../../layout/header.php';
?>
<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="h4">BB PIX · <?= $bb['grupo'] ?></h1>
    <a href="importar_recebimentos.php" class="btn btn-outline-secondary">Voltar</a>
</div>
<p>Banco do Brasil · Agência 372-7 · Conta <?= $bb['conta'] ?> · CM <?= $bb['cm'] ?></p>
<?php if ($erro || $msg): ?>
    <p role="status" class="alert alert-<?= $erro ? 'danger' : 'success' ?>"><?= htmlspecialchars($erro ?: $msg) ?></p>
<?php endif; ?>
<form method="post" enctype="multipart/form-data" class="input-group mb-4">
    <input type="hidden" name="csrf" value="<?= $csrf ?>">
    <input class="form-control" type="file" name="arquivo" aria-label="Extrato BB <?= $bb['grupo'] ?> OFX" accept=".ofx" required>
    <button class="btn btn-primary">Gerar prévia</button>
</form>
<?php if ($previa !== null): ?>
<h2 class="h5">Prévia · <?= htmlspecialchars($previa['arquivo']) ?></h2>
<p>Novos: <strong><?= count($previa['novos']) ?></strong> · Duplicados: <?= $previa['duplicados'] ?>
    · Devolvidos: <?= $previa['devolvidos'] ?> · Conferir (não serão importados): <?= $previa['conferir'] ?> · Outros lançamentos ignorados: <?= $previa['ignorados'] ?></p>
<?php foreach ($previa['devolucoes'] as $debito): ?>
    <p class="alert alert-warning">Devolução Pix · <?= date('d/m/Y H:i', strtotime($debito['data'])) ?>
        · R$ <?= number_format($debito['valor'], 2, ',', '.') ?> · <?= $debito['status'] ?></p>
<?php endforeach; ?>
<div class="table-responsive">
    <table class="table table-sm align-middle">
        <thead><tr><th>Data e hora do Pix</th><th>Lançamento BB</th><th>Documento BB</th><th class="text-end">Valor</th><th>Situação</th></tr></thead>
        <tbody>
        <?php foreach ($previa['itens'] as $item): ?>
            <tr><td><?= date('d/m/Y H:i', strtotime($item['data'])) ?></td>
                <td><?= date('d/m/Y', strtotime($item['credito'])) ?></td><td><?= $item['doc'] ?></td>
                <td class="text-end">R$ <?= number_format($item['valor'], 2, ',', '.') ?></td><td><?= $item['status'] ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($previa['novos']): ?>
<form method="post">
    <input type="hidden" name="csrf" value="<?= $csrf ?>">
    <button class="btn btn-success" name="confirmar" value="<?= $token ?>">Importar novos · R$ <?= number_format($previa['total']/100, 2, ',', '.') ?></button>
</form>
<?php endif; endif; ?>
<?php require '../../layout/footer.php'; ?>
