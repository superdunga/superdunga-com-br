<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/modulos.php';
require_once '../../config/contas_recebiveis.php';
require_once '../../config/regras_creditos_recebiveis.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);
if ($empresaId <= 0 || !moduloPermitido($pdo_master, $empresaId, 'financeiro_config_recebiveis')) {
    renderizarAcessoNegadoModulo();
    exit;
}
$instalado = (int)$pdo_master->query("SELECT COUNT(*) FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name IN
    ('armazem_conciliacao_config_contas','armazem_conciliacao_config_historico')")->fetchColumn() === 2;
$token = hash_hmac('sha256', (string)$empresaId, $_SESSION['recebiveis_chave'] ??
    ($_SESSION['recebiveis_chave'] = bin2hex(random_bytes(32))));
$temRegras = $instalado && (bool)$pdo_master->query("SELECT 1 FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name='armazem_conciliacao_config_regras'")->fetchColumn();
$erro = null;
$aviso = $_SESSION['contas_aviso'][$empresaId] ?? null;
unset($_SESSION['contas_aviso'][$empresaId]);
if ($instalado && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['token'] ?? null) || !hash_equals($token, $_POST['token'])) {
        http_response_code(403);
        exit('Sessão ou empresa alterada. Reabra a configuração.');
    }
    try {
        $acao = $_POST['acao'] ?? 'contas';
        if ($acao === 'regras' && $temRegras) {
            regrasCreditosSalvar($pdo_master, $empresaId, (int)$_SESSION['usuario_id'], $_POST);
            $_SESSION['contas_aviso'][$empresaId] = 'Regras de identificação salvas.';
        } elseif ($acao === 'contas') {
            $total = contasRecebiveisSalvar($pdo_master, $empresaId, (int)$_SESSION['usuario_id'], $_POST);
            $_SESSION['contas_aviso'][$empresaId] = 'Configuração salva. ' . ($_POST['escopo']==='novos'
                ? 'Válida para novos recebimentos.' : "Recebimentos em aberto atualizados: $total.");
        } else {
            throw new DomainException('Ação indisponível.');
        }
        header('Location: config_recebiveis.php', true, 303);
        exit;
    } catch (DomainException $e) {
        $erro = $e->getMessage();
    } catch (Throwable $e) {
        error_log('Configuração de recebíveis: ' . $e->getCode());
        $erro = 'Falha ao salvar. Confira o histórico antes de tentar novamente.';
    }
}
$contas = contasRecebiveisDisponiveis($pdo_master, $empresaId);
if ($instalado) {
    $linhas = contasRecebiveisListar($pdo_master, $empresaId);
    $regras = $temRegras ? regrasCreditosListar($pdo_master, $empresaId) : [];
    $stmt = $pdo_master->prepare("SELECT * FROM armazem_conciliacao_config_historico WHERE empresa_id=? ORDER BY id DESC LIMIT 100");
    $stmt->execute([$empresaId]);
    $historico = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo_master->prepare("SELECT origem, CMCONTADOR, containterm, contabaixa, COUNT(*) AS quantidade
        FROM armazem_conciliacao_recebimentos WHERE empresa_id=? AND CMCONTADOR>0 AND TRIM(origem)<>''
        GROUP BY origem, CMCONTADOR, containterm, contabaixa ORDER BY origem, CMCONTADOR");
    $stmt->execute([$empresaId]);
    $linhas = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
$h = static function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$nomeConta = static function ($id) use ($contas) {
    return $id === null ? 'Direta' : $id . ' · ' . ($contas[$id] ?? 'Indisponível');
};
$cms = array_unique(array_column($linhas, 'CMCONTADOR'));
sort($cms, SORT_NUMERIC);
require '../../layout/header.php';
?>
<div class="d-flex justify-content-between align-items-center gap-2 mb-3">
    <h1 class="h4 fw-bold mb-0">Configuração das contas dos recebíveis</h1>
    <a class="btn btn-outline-secondary btn-sm" href="contas_receber.php">Voltar</a>
</div>
<?php if (!$instalado): ?>
<div class="alert alert-warning" role="status"><strong>Somente consulta.</strong> As contas abaixo são as registradas nos recebimentos. A edição depende da instalação das tabelas de configuração.</div>
<?php elseif ($erro || $aviso): ?>
<div role="alert" class="alert <?= $erro ? 'alert-danger' : 'alert-success' ?>"><?= $h($erro ?: $aviso) ?></div>
<?php endif; ?>
<form id="filtrosContas" class="row g-2 align-items-end mb-3">
    <label class="col-md-5">Origem, conta ou histórico
        <input type="search" id="buscaConta" class="form-control" placeholder="Pesquisar">
    </label>
    <label class="col-4 col-md-2">CM
        <select id="cmFiltro" class="form-select"><option value="">Todos</option>
        <?php foreach ($cms as $cm): ?><option><?= (int)$cm ?></option><?php endforeach; ?>
        </select>
    </label>
    <label class="col-8 col-md-3">Modalidade
        <select id="modoFiltro" class="form-select">
            <option value="">Todas</option><option>Intermediária</option><option>Direta</option><option>Pendente</option>
        </select>
    </label>
    <div class="col-md-2"><button type="reset" class="btn btn-outline-secondary w-100">Limpar filtros</button></div>
</form>
<div class="table-responsive">
<table class="table table-hover align-middle bg-white">
    <thead class="table-dark"><tr><th>Origem</th><th>CM</th><th>Conta intermediária</th><th>Conta de baixa</th>
        <?php if ($temRegras): ?><th>Identificação / Agrupamento</th><?php endif; ?>
        <th class="text-end"><?= $instalado ? 'Ações' : 'Recebimentos' ?></th></tr></thead>
    <tbody id="mapaContas">
    <?php foreach ($linhas as $l):
        $pendente = $l['contabaixa'] === null;
        $modo = $pendente ? 'Pendente' : ($l['containterm'] === null ? 'Direta' : 'Intermediária'); ?>
        <tr data-modo="<?= $modo ?>" data-cm="<?= (int)$l['CMCONTADOR'] ?>">
            <td class="fw-semibold"><?= $h($l['origem']) ?></td><td><?= (int)$l['CMCONTADOR'] ?></td>
            <td><?= $pendente ? '-' : $h($nomeConta($l['containterm'])) ?></td>
            <td><?= $pendente ? '<span class="badge text-bg-warning">Pendente</span>' : $h($nomeConta($l['contabaixa'])) ?></td>
            <?php if ($temRegras):
                $regra = $regras[$l['origem']][$l['CMCONTADOR']] ?? [];
                $revisar = $regra && (int)$regra['contabaixa'] !== (int)$l['contabaixa'];
                $ativa = !$revisar && !empty($regra['ativa']);
                $situacao = $revisar ? 'Revisar conta' : ($ativa ? 'Ativa' :
                    (empty($regra['padroes']) && ($regra['criterio'] ?? '') !== 'documento' ? 'Pendente' : 'Inativa')); ?>
            <td data-padroes="<?= $h($regra['padroes'] ?? '') ?>">
                <span class="badge <?= $ativa ? 'text-bg-success' : 'text-bg-secondary' ?>"><?= $situacao ?></span>
                <small><?= $h(RECEBIVEIS_CRITERIOS[$regra['criterio'] ?? ''] ?? '') ?></small>
                <small class="d-block text-muted"><?= $h(RECEBIVEIS_GRUPOS[$regra['agrupamento'] ?? ''] ?? '') ?></small>
            </td>
            <?php endif; ?>
            <?php if (!$instalado): ?>
            <td class="text-end"><?= number_format($l['quantidade'], 0, ',', '.') ?></td>
            <?php else: ?>
            <td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary"
                data-bs-toggle="modal" data-bs-target="#editarConta" data-registro="<?= $h(json_encode($l)) ?>">
                <?= $pendente ? 'Configurar' : 'Editar' ?></button>
                <?php if ($temRegras && !$pendente): ?>
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editarRegra"
                    data-registro="<?= $h(json_encode($l)) ?>" data-regra="<?= $h(json_encode($regra)) ?>">Regras</button>
                <?php endif; ?>
            </td>
            <?php endif; ?>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<p id="quantidadeContas" class="small text-muted" aria-live="polite"></p>
<?php if ($temRegras) require __DIR__.'/config_recebiveis_regras.php'; ?>
<?php if ($instalado): ?>
<details class="border-top py-3">
    <summary class="fw-semibold">Histórico de alterações (últimas 100)</summary>
    <?php if (!$historico): ?><p class="mt-3">Nenhuma alteração registrada.</p><?php else: ?>
    <div class="table-responsive mt-2"><table class="table table-sm bg-white">
        <thead><tr><th>Data e hora</th><th>Usuário</th><th>Origem / CM</th><th>Intermediária</th><th>Baixa</th><th>Aplicação</th></tr></thead>
        <tbody><?php foreach ($historico as $m): ?>
        <tr><td><?= date('d/m/Y H:i:s', strtotime($m['alterado_em'])) ?></td><td>#<?= (int)$m['usuario_id'] ?></td>
        <td><?= $h($m['origem']) ?> / <?= (int)$m['CMCONTADOR'] ?></td>
        <td><?= !$m['baixa_anterior'] ? '-' : ($m['inter_anterior'] ?? 'Direta') ?> → <?= $m['containterm'] ?? 'Direta' ?></td>
        <td><?= $m['baixa_anterior'] ?? '-' ?> → <?= (int)$m['contabaixa'] ?></td>
        <td><?= $m['aplicar_abertos'] ? 'Novos e abertos ('.(int)$m['atualizados'].' atualizados)' : 'Somente novos' ?></td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</details>
<div class="modal fade" id="editarConta" tabindex="-1" aria-labelledby="tituloConta" aria-hidden="true">
<div class="modal-dialog modal-dialog-centered">
<form method="post" class="modal-content" id="formConta">
    <div class="modal-header"><h2 class="modal-title fs-5" id="tituloConta"></h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button></div>
    <div class="modal-body">
        <input type="hidden" name="token" value="<?= $h($token) ?>">
        <input type="hidden" name="origem"><input type="hidden" name="cm"><input type="hidden" name="versao">
        <?php foreach (['containterm'=>'Conta intermediária','contabaixa'=>'Conta de baixa'] as $campo=>$rotulo): ?>
        <label class="d-block mb-3"><?= $rotulo ?>
            <select name="<?= $campo ?>" class="form-select" <?= $campo==='contabaixa' ? 'required' : '' ?>>
                <option value=""><?= $campo==='containterm' ? 'Sem intermediária (baixa direta)' : 'Selecione a conta' ?></option>
                <?php foreach ($contas as $id=>$nome): ?><option value="<?= (int)$id ?>"><?= $h($nomeConta($id)) ?></option><?php endforeach; ?>
            </select>
        </label>
        <?php endforeach; ?>
        <label class="d-block">Aplicar a
            <select name="escopo" class="form-select">
                <option value="novos">Somente novos recebimentos</option>
                <option value="abertos">Novos e também os em aberto sem baixa</option>
            </select>
        </label>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="submit" class="btn btn-primary">Salvar configuração</button></div>
</form>
</div>
</div>
<?php endif; ?>
<script>
(function () {
    const filtros = document.getElementById('filtrosContas');
    function filtrar() {
        const busca = document.getElementById('buscaConta').value.trim().toLowerCase().split(/\s+/);
        const cm = document.getElementById('cmFiltro').value;
        const modo = document.getElementById('modoFiltro').value;
        let n = 0;
        document.querySelectorAll('#mapaContas tr').forEach(function (linha) {
            const texto = (linha.textContent + ' ' + (linha.querySelector('[data-padroes]')?.dataset.padroes || '')).toLowerCase();
            linha.hidden = !!((cm && linha.dataset.cm !== cm) || (modo && linha.dataset.modo !== modo)
                || !busca.every(function (parte) { return texto.includes(parte); }));
            if (!linha.hidden) n++;
        });
        document.getElementById('quantidadeContas').textContent = n ? 'Combinações: ' + n : 'Nenhuma combinação encontrada.';
    }
    filtros.addEventListener('input', filtrar);
    filtros.addEventListener('reset', function () { requestAnimationFrame(filtrar); });
    filtros.addEventListener('submit', function (e) { e.preventDefault(); });
    filtrar();
    const form = document.getElementById('formConta');
    if (!form) return;
    document.getElementById('editarConta').addEventListener('show.bs.modal', function (evento) {
        const l = JSON.parse(evento.relatedTarget.dataset.registro);
        form.reset();
        document.getElementById('tituloConta').textContent = l.origem + ' · CM ' + l.CMCONTADOR;
        form.elements.origem.value = l.origem;
        form.elements.cm.value = l.CMCONTADOR;
        form.elements.versao.value = l.versao;
        ['containterm','contabaixa'].forEach(function (campo) {
            const select = form.elements[campo];
            select.value = l[campo] || '';
            select.setCustomValidity(select.selectedIndex < 0 ? 'Conta indisponível. Selecione outra opção.' : '');
            select.onchange = function () { select.setCustomValidity(''); };
        });
    });
})();
</script>
<?php require '../../layout/footer.php'; ?>
