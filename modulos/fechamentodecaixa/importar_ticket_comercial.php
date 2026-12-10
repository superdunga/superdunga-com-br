<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/importacao_ticket.php';
if ((int)($_SESSION['empresa_id'] ?? 0) !== 1) { http_response_code(403); exit; }
$csrf = $_SESSION['csrf_ticket'] ?? ($_SESSION['csrf_ticket'] = bin2hex(random_bytes(32)));
$msg = '';
$erro = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $f = $_FILES['arquivo'] ?? [];
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? '')) || ($f['error'] ?? -1) !== UPLOAD_ERR_OK
            || !is_uploaded_file($f['tmp_name']) || strtolower(pathinfo($f['name'], PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new RuntimeException('Selecione o relatório XLSX da Ticket e tente novamente.');
        }
        $linhas = ticketRegistrosComercial($f['tmp_name']);
        $ins = $pdo_master->prepare("INSERT INTO armazem_conciliacao_recebimentos
            (empresa_id, origem, CMCONTADOR, data_venda, data_prevista, valor_bruto, valor_desconto, valor_liquido,
             identificador, autorizacao, numero_estabelecimento, id_transacao, arquivo_origem, descricao, pagador,
             parcela, total_parcelas, status, tipo_operacao, bandeira)
             VALUES (1,'TICKET_COMERCIAL',15,?,?,?,?,?,?,?,?,?,?,'Ticket Alimentacao','TICKET',1,1,'APROVADA','D','TICKET')");
        $check = $pdo_master->prepare('SELECT id FROM armazem_conciliacao_recebimentos WHERE empresa_id=1 AND identificador=?');
        $pdo_master->beginTransaction();
        $novos = $dup = 0;
        foreach ($linhas as $linha) {
            $check->execute([$linha[5]]);
            if ($check->fetchColumn()) { $dup++; continue; }
            $ins->execute(array_merge($linha, [$linha[6], basename($f['name'])]));
            $novos++;
        }
        $pdo_master->commit();
        $msg = "Importados: $novos. Duplicados ignorados: $dup.";
    } catch (Throwable $e) {
        if ($pdo_master->inTransaction()) $pdo_master->rollBack();
        $erro = true;
        $msg = $e instanceof PDOException ? 'Falha ao gravar os recebíveis. Importação desfeita.' : $e->getMessage();
    }
}
require '../../layout/header.php';
?>
<div class="card shadow-sm">
    <div class="card-header d-flex justify-content-between align-items-center"><h1 class="h5">Ticket Alimentação · Comercial</h1>
        <a href="importar_recebimentos.php" class="btn btn-outline-secondary btn-sm">Voltar</a></div>
    <div class="card-body">
        <?php if ($msg !== ''): ?><p role="status" class="alert alert-<?= $erro ? 'danger' : 'success' ?>"><?= htmlspecialchars($msg) ?></p><?php endif; ?>
        <p>CM 15 · Administração: 3,6% · Previsão: 15 dias corridos da venda, sem antecipação.</p>
        <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($csrf) ?>">
            <label for="arquivo">Extrato de transações por período (.xlsx)</label>
            <input class="form-control mb-3" type="file" id="arquivo" name="arquivo" accept=".xlsx" required>
            <button class="btn btn-primary">Importar arquivo</button>
        </form>
    </div>
</div>
<?php require '../../layout/footer.php'; ?>
