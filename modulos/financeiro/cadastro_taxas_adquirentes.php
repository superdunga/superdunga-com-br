<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once '../../config/importacao_recebimentos.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);
$ehMaster = strtoupper((string)($_SESSION['nivel'] ?? '')) === 'MASTER';

if (!$ehMaster) {
    renderizarAcessoNegadoModulo('Somente usuario master pode acessar o cadastro de taxas das adquirentes.');
    exit;
}

garantirTabelaTaxasAdquirentes($pdo_master);
garantirTabelaAgendaAdquirentes($pdo_master);

$mensagensGet = [
    'taxa_salva' => 'Taxa salva com sucesso.',
    'taxa_desativada' => 'Taxa desativada.',
];

$mensagem = $mensagensGet[$_GET['msg'] ?? ''] ?? null;
$erro = null;
$filtros = array_intersect_key($_GET, array_flip(['busca', 'operadora', 'grupo', 'tipo', 'bandeira', 'parcelas', 'situacao']));
$retorno = 'cadastro_taxas_adquirentes.php?' . http_build_query(array_filter($filtros, 'is_string'));

function taxaAdquirentePostDecimal(string $campo): float
{
    $valor = str_replace(',', '.', trim((string)($_POST[$campo] ?? '0')));
    return (float)$valor;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';

    try {
        if ($acao === 'salvar_taxa') {
            $id = (int)($_POST['id'] ?? 0);
            $parcelasDe = max(1, (int)($_POST['parcelas_de'] ?? 1));
            $parcelasAte = max($parcelasDe, (int)($_POST['parcelas_ate'] ?? $parcelasDe));
            $dados = [
                'adquirente' => strtoupper(trim((string)($_POST['adquirente'] ?? ''))),
                'grupo' => strtoupper(trim((string)($_POST['grupo'] ?? ''))),
                'tipo_operacao' => strtoupper(trim((string)($_POST['tipo_operacao'] ?? ''))),
                'bandeira' => strtoupper(trim((string)($_POST['bandeira'] ?? 'TODAS'))) ?: 'TODAS',
                'parcelas_de' => $parcelasDe,
                'parcelas_ate' => $parcelasAte,
                'taxa_percentual' => taxaAdquirentePostDecimal('taxa_percentual'),
                'tolerancia_percentual' => taxaAdquirentePostDecimal('tolerancia_percentual'),
                'ativo' => ($_POST['ativo'] ?? 'S') === 'S' ? 'S' : 'N',
            ];

            if ($dados['adquirente'] === '' || $dados['grupo'] === '' || $dados['tipo_operacao'] === '') {
                throw new RuntimeException('Informe adquirente, grupo e tipo.');
            }

            if ($id > 0) {
                $stmt = $pdo_master->prepare("
                    UPDATE fechamento_adquirente_taxas
                    SET adquirente = ?, grupo = ?, tipo_operacao = ?, bandeira = ?,
                        parcelas_de = ?, parcelas_ate = ?, taxa_percentual = ?,
                        tolerancia_percentual = ?, ativo = ?
                    WHERE id = ? AND empresa_id = ?
                ");
                $stmt->execute([
                    $dados['adquirente'],
                    $dados['grupo'],
                    $dados['tipo_operacao'],
                    $dados['bandeira'],
                    $dados['parcelas_de'],
                    $dados['parcelas_ate'],
                    $dados['taxa_percentual'],
                    $dados['tolerancia_percentual'],
                    $dados['ativo'],
                    $id,
                    $empresaId,
                ]);
            } else {
                $stmt = $pdo_master->prepare("
                    INSERT INTO fechamento_adquirente_taxas (
                        empresa_id, adquirente, grupo, tipo_operacao, bandeira,
                        parcelas_de, parcelas_ate, taxa_percentual, tolerancia_percentual, ativo
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([
                    $empresaId,
                    $dados['adquirente'],
                    $dados['grupo'],
                    $dados['tipo_operacao'],
                    $dados['bandeira'],
                    $dados['parcelas_de'],
                    $dados['parcelas_ate'],
                    $dados['taxa_percentual'],
                    $dados['tolerancia_percentual'],
                    $dados['ativo'],
                ]);
            }

            header('Location: ' . $retorno . '&msg=taxa_salva');
            exit;
        }

        if ($acao === 'desativar_taxa') {
            $id = (int)($_POST['id'] ?? 0);
            $stmt = $pdo_master->prepare("UPDATE fechamento_adquirente_taxas SET ativo = 'N' WHERE id = ? AND empresa_id = ?");
            $stmt->execute([$id, $empresaId]);
            header('Location: ' . $retorno . '&msg=taxa_desativada');
            exit;
        }
    } catch (Throwable $e) {
        $erro = $e->getMessage();
    }
}

$taxaEditar = null;
if (isset($_GET['editar'])) {
    $stmtEditar = $pdo_master->prepare("SELECT * FROM fechamento_adquirente_taxas WHERE id = ? AND empresa_id = ?");
    $stmtEditar->execute([(int)$_GET['editar'], $empresaId]);
    $taxaEditar = $stmtEditar->fetch(PDO::FETCH_ASSOC) ?: null;
}

$stmtTaxas = $pdo_master->prepare("
    SELECT *
    FROM fechamento_adquirente_taxas
    WHERE empresa_id = ?
    ORDER BY ativo DESC, adquirente, grupo, tipo_operacao, bandeira, parcelas_de
");
$stmtTaxas->execute([$empresaId]);
$taxas = $stmtTaxas->fetchAll(PDO::FETCH_ASSOC);

$adquirentes = listarAdquirentesRecebimentos($pdo_master, $empresaId);
$grupos = ['COMERCIAL', 'OUTROS', 'GERAL'];
$tipos = ['DEBITO', 'CREDITO', 'PIX'];
$listasTaxas = [
    'operadora' => ['Adquirente', 'adquirente', 'Todas'],
    'grupo' => ['Grupo', 'grupo', 'Todos'],
    'tipo' => ['Operação', 'tipo_operacao', 'Todas'],
    'bandeira' => ['Bandeira', 'bandeira', 'Todas as bandeiras'],
];
$nomesTipos = ['DEBITO' => 'Débito', 'CREDITO' => 'Crédito', 'PIX' => 'Pix'];
$abrirCadastro = $taxaEditar || ($erro && $acao === 'salvar_taxa');

require '../../layout/header.php';
?>

<section class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h1 class="h3 fw-bold mb-1">Taxas de adquirentes</h1>
        <span class="text-muted"><?= htmlspecialchars($empresaNome) ?></span>
    </div>
    <div class="d-flex gap-2">
        <a href="menu_financeiro.php" class="btn btn-outline-secondary">Voltar</a>
        <?php if (!$taxaEditar): ?>
            <button type="button" class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#cadastro-taxa"
                aria-controls="cadastro-taxa" aria-expanded="<?= $abrirCadastro ? 'true' : 'false' ?>">+ Nova taxa</button>
        <?php endif; ?>
    </div>
</section>

<?php if ($mensagem): ?>
    <div class="alert alert-success"><?= htmlspecialchars($mensagem) ?></div>
<?php endif; ?>

<?php if ($erro): ?>
    <div class="alert alert-danger"><?= htmlspecialchars($erro) ?></div>
<?php endif; ?>

<section id="cadastro-taxa" class="collapse<?= $abrirCadastro ? ' show' : '' ?>">
    <div class="card shadow-sm mb-3">
        <div class="card-header">
            <h2 class="h5 mb-0"><?= $taxaEditar ? 'Editar taxa' : 'Cadastrar taxa' ?></h2>
        </div>
        <div class="card-body">
            <form method="post" class="row g-3">
                <input type="hidden" name="acao" value="salvar_taxa">
                <input type="hidden" name="id" value="<?= (int)($taxaEditar['id'] ?? 0) ?>">

                <div class="col-md-3">
                    <label class="form-label">Adquirente</label>
                    <select name="adquirente" class="form-select" required>
                        <?php if (!$adquirentes): ?>
                            <option value="" selected disabled>Nenhuma adquirente identificada</option>
                        <?php endif; ?>
                        <?php foreach ($adquirentes as $adquirente): ?>
                            <option value="<?= htmlspecialchars($adquirente, ENT_QUOTES, 'UTF-8') ?>" <?= (($taxaEditar['adquirente'] ?? '') === $adquirente) ? 'selected' : '' ?>><?= htmlspecialchars($adquirente, ENT_QUOTES, 'UTF-8') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Grupo</label>
                    <select name="grupo" class="form-select" required>
                        <?php foreach ($grupos as $grupo): ?>
                            <option value="<?= $grupo ?>" <?= (($taxaEditar['grupo'] ?? '') === $grupo) ? 'selected' : '' ?>><?= $grupo ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Tipo</label>
                    <select name="tipo_operacao" class="form-select" required>
                        <?php foreach ($tipos as $tipo): ?>
                            <option value="<?= $tipo ?>" <?= (($taxaEditar['tipo_operacao'] ?? '') === $tipo) ? 'selected' : '' ?>><?= $tipo ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label">Bandeira</label>
                    <input type="text" name="bandeira" class="form-control" value="<?= htmlspecialchars((string)($taxaEditar['bandeira'] ?? 'TODAS')) ?>" placeholder="TODAS, VISA, MASTERCARD">
                </div>

                <div class="col-md-2">
                    <label class="form-label">Parcelas de</label>
                    <input type="number" name="parcelas_de" min="1" class="form-control" value="<?= (int)($taxaEditar['parcelas_de'] ?? 1) ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label">Parcelas até</label>
                    <input type="number" name="parcelas_ate" min="1" class="form-control" value="<?= (int)($taxaEditar['parcelas_ate'] ?? 1) ?>">
                </div>

                <div class="col-md-3">
                    <label class="form-label">Taxa acordada %</label>
                    <input type="number" step="0.0001" name="taxa_percentual" min="0" class="form-control" value="<?= htmlspecialchars((string)($taxaEditar['taxa_percentual'] ?? '0.0000')) ?>">
                </div>

                <div class="col-md-3">
                    <label class="form-label">Tolerância %</label>
                    <input type="number" step="0.0001" name="tolerancia_percentual" min="0" class="form-control" value="<?= htmlspecialchars((string)($taxaEditar['tolerancia_percentual'] ?? '0.0500')) ?>">
                </div>

                <div class="col-md-2">
                    <label class="form-label">Ativo</label>
                    <select name="ativo" class="form-select">
                        <option value="S" <?= (($taxaEditar['ativo'] ?? 'S') === 'S') ? 'selected' : '' ?>>Sim</option>
                        <option value="N" <?= (($taxaEditar['ativo'] ?? 'S') === 'N') ? 'selected' : '' ?>>Não</option>
                    </select>
                </div>

                <div class="col-12 d-flex gap-2">
                    <button class="btn btn-primary"><?= $taxaEditar ? 'Salvar alterações' : 'Cadastrar taxa' ?></button>
                    <a href="<?= htmlspecialchars($retorno) ?>" class="btn btn-outline-secondary" id="cancelar-taxa">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
</section>

<section aria-label="Filtros de taxas" class="mb-3">
    <form id="filtros-taxas" class="row g-2 align-items-end" role="search">
        <div class="col-12 col-lg-6">
            <label class="form-label" for="taxa-busca">Buscar taxas</label>
            <input type="search" class="form-control" name="busca" id="taxa-busca" placeholder="Adquirente, grupo, operação ou bandeira">
        </div>
        <div class="col-8 col-lg-4">
            <label class="form-label" for="taxa-situacao">Situação</label>
            <select name="situacao" id="taxa-situacao" class="form-select">
                <option value="">Todas</option><option value="S">Ativas</option><option value="N">Inativas</option>
            </select>
        </div>
        <div class="col-4 col-lg-2">
            <button type="reset" class="btn btn-outline-secondary w-100">Limpar</button>
        </div>
        <?php foreach ($listasTaxas as $nome => [$rotulo, $campo, $todos]):
            $opcoes = array_unique(array_column($taxas, $campo));
            natcasesort($opcoes);
        ?>
            <div class="col-6 <?= in_array($nome, ['operadora', 'bandeira']) ? 'col-lg-3' : 'col-lg-2' ?>">
                <label class="form-label" for="taxa-<?= $nome ?>"><?= $rotulo ?></label>
                <select class="form-select" name="<?= $nome ?>" id="taxa-<?= $nome ?>">
                    <option value=""><?= $todos ?></option>
                    <?php foreach ($opcoes as $opcao): ?>
                        <option value="<?= htmlspecialchars($opcao) ?>"><?= htmlspecialchars($nome === 'tipo' ? ($nomesTipos[$opcao] ?? $opcao) : ($nome === 'bandeira' && $opcao === 'TODAS' ? 'Regra geral (TODAS)' : $opcao)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endforeach; ?>
        <div class="col-6 col-lg-2">
            <label class="form-label" for="taxa-parcelas">Nº de parcelas</label>
            <input type="number" class="form-control" id="taxa-parcelas" name="parcelas" min="1" placeholder="Qualquer">
        </div>
    </form>
</section>
<section>
    <div class="card shadow-sm">
        <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
            <h2 class="h5 mb-0">Taxas cadastradas</h2>
            <span id="resumo-taxas" role="status" class="small"></span>
        </div>
        <div class="table-responsive">
            <table id="tabela-taxas" class="table table-sm table-hover align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>Adquirente</th>
                        <th>Grupo</th>
                        <th>Operação</th>
                        <th>Bandeira</th>
                        <th>Parcelas</th>
                        <th class="text-end">Taxa %</th>
                        <th class="text-end">Tolerância %</th>
                        <th>Situação</th>
                        <th class="text-end">Ações</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($taxas as $taxa): ?>
                        <tr data-situacao="<?= $taxa['ativo'] === 'S' ? 'S' : 'N' ?>"
                            data-de="<?= (int)$taxa['parcelas_de'] ?>" data-ate="<?= (int)$taxa['parcelas_ate'] ?>"
                            <?php foreach ($listasTaxas as $nome => [, $campo]): ?>
                                data-<?= $nome ?>="<?= htmlspecialchars($taxa[$campo]) ?>"
                            <?php endforeach; ?>>
                            <td><?= htmlspecialchars($taxa['adquirente']) ?></td>
                            <td><?= htmlspecialchars($taxa['grupo']) ?></td>
                            <td><?= htmlspecialchars($nomesTipos[$taxa['tipo_operacao']] ?? $taxa['tipo_operacao']) ?></td>
                            <td><?= htmlspecialchars($taxa['bandeira']) ?></td>
                            <td><?= (int)$taxa['parcelas_de'] ?> a <?= (int)$taxa['parcelas_ate'] ?></td>
                            <td class="text-end"><?= number_format((float)$taxa['taxa_percentual'], 4, ',', '.') ?></td>
                            <td class="text-end"><?= number_format((float)$taxa['tolerancia_percentual'], 4, ',', '.') ?></td>
                            <td><span class="badge text-bg-<?= $taxa['ativo'] === 'S' ? 'success' : 'secondary' ?>"><?= $taxa['ativo'] === 'S' ? 'Ativa' : 'Inativa' ?></span></td>
                            <td class="text-end">
                                <a href="?editar=<?= (int)$taxa['id'] ?>" class="btn btn-sm btn-outline-primary">Editar</a>
                                <?php if ($taxa['ativo'] === 'S'): ?>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Desativar esta taxa?')">
                                        <input type="hidden" name="acao" value="desativar_taxa">
                                        <input type="hidden" name="id" value="<?= (int)$taxa['id'] ?>">
                                        <button class="btn btn-sm btn-outline-danger">Desativar</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <tr id="taxas-vazias" <?= $taxas ? 'hidden' : '' ?>><td colspan="9" class="text-center text-muted py-4">
                        <?= $taxas ? 'Nenhuma taxa corresponde aos filtros.' : 'Nenhuma taxa cadastrada.' ?>
                    </td></tr>
                </tbody>
            </table>
        </div>
    </div>
</section>

<script>
(() => {
    const form = document.getElementById('filtros-taxas');
    const selects = [...form.querySelectorAll('select')];
    const normalizar = texto => texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    const linhas = [...document.querySelectorAll('#tabela-taxas tbody tr[data-situacao]')].map(tr => ({
        tr, dados: tr.dataset, editar: tr.querySelector('a'),
        texto: normalizar([tr.dataset.operadora, tr.dataset.grupo, tr.dataset.tipo, tr.dataset.bandeira].join(' '))
    }));
    const params = new URLSearchParams(location.search);
    for (const campo of form.elements) {
        if (!campo.name || !params.has(campo.name)) continue;
        campo.value = params.get(campo.name);
        if (campo.selectedIndex === -1) campo.selectedIndex = 0;
    }
    function filtrar() {
        const termos = normalizar(form.elements.busca.value).trim().split(/\s+/);
        const parcelas = form.elements.parcelas.valueAsNumber;
        const url = new URL(location.href);
        for (const [chave, valor] of new FormData(form)) {
            if (valor) url.searchParams.set(chave, valor);
            else url.searchParams.delete(chave);
        }
        history.replaceState(null, '', url);
        url.searchParams.delete('msg');
        url.searchParams.delete('editar');
        document.getElementById('cancelar-taxa').href = url.href;
        let total = 0, ativas = 0;
        for (const {tr, dados, editar, texto} of linhas) {
            tr.hidden = !termos.every(termo => texto.includes(termo))
                || selects.some(s => s.value && dados[s.name] !== s.value)
                || (!Number.isNaN(parcelas) && (parcelas < dados.de || parcelas > dados.ate || !Number.isInteger(parcelas)));
            if (tr.hidden) continue;
            total++;
            if (dados.situacao === 'S') ativas++;
            url.searchParams.set('editar', new URL(editar.href).searchParams.get('editar'));
            editar.href = url.href;
        }
        document.getElementById('taxas-vazias').hidden = total !== 0;
        document.getElementById('resumo-taxas').textContent =
            total + ' de ' + linhas.length + ' | Ativas: ' + ativas + ' | Inativas: ' + (total - ativas);
    }
    form.addEventListener('input', filtrar);
    form.addEventListener('reset', () => requestAnimationFrame(filtrar));
    form.addEventListener('submit', evento => evento.preventDefault());
    filtrar();
})();
</script>
<?php require '../../layout/footer.php'; ?>
