<?php
$apiPrevia = isset($_GET['previa']);
if ($apiPrevia) {
    ini_set('display_errors', '0');
}
require_once __DIR__ . '/../../config/auth.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);
if ($empresaId !== 1 || ($_SESSION['nivel'] ?? '') !== 'MASTER') {
    renderizarAcessoNegadoModulo();
}

require_once __DIR__ . '/../../config/conexao.php';
require_once __DIR__ . '/../../config/modulos.php';
if (!grupoPermitido($pdo_master, $empresaId, 'Fechamento')) {
    renderizarAcessoNegadoModulo();
}

if ($apiPrevia) {
    require_once __DIR__ . '/ivb_previa_fila.php';
    $usuario = (int)$_SESSION['usuario_id'];
    $csrf = (string)($_SESSION['ivb_previa_csrf'] ?? '');
    session_write_close();
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if ($csrf === '' || !hash_equals($csrf, (string)($_SERVER['HTTP_X_IVB_CSRF'] ?? ''))) {
                ivbPreviaResponder(403, ['erro' => 'Sessão inválida. Atualize a página.']);
                exit;
            }
            require_once __DIR__ . '/ivb_configuracao.php';
            $definicao = require __DIR__ . '/ivb_parametros_armazem.php';
            [$ignorar, $bloqueio] = ivbConfigPrevia($definicao['ivb'], ivbConfigCarregar($pdo_master, $empresaId));
            if ($bloqueio !== '') {
                ivbPreviaResponder(422, ['erro' => $bloqueio]);
                exit;
            }
            $resposta = ivbPreviaFila(static function (&$estado, $agora, &$alterar) use ($usuario, $ignorar): array {
                return ivbPreviaPedir($estado, $agora, $alterar, $usuario, $ignorar);
            });
        } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
            is_string($_GET['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $_GET['id'])) {
            $resposta = ivbPreviaFila(static function ($estado) use ($usuario): array {
                return ivbPreviaStatus($estado, $usuario, $_GET['id']);
            });
        } else {
            $resposta = [400, ['erro' => 'Pedido de prévia inválido.']];
        }
        ivbPreviaResponder(...$resposta);
    } catch (Throwable $e) {
        error_log('IVB: falha na fila da previa: ' . get_class($e));
        ivbPreviaResponder(503, ['erro' => 'Serviço de prévia indisponível neste ambiente.']);
    }
    exit;
}

if (!isset($_SESSION['ivb_previa_csrf'])) {
    $_SESSION['ivb_previa_csrf'] = bin2hex(random_bytes(32));
}
$parametrosIvb = require __DIR__ . '/ivb_parametros_armazem.php';
require_once __DIR__ . '/ivb_configuracao.php';
if (!isset($_SESSION['ivb_config_csrf'])) {
    $_SESSION['ivb_config_csrf'] = bin2hex(random_bytes(32));
}
$errosIvb = $valoresIvb = [];
$avisoIvb = $_SESSION['ivb_config_aviso'] ?? '';
unset($_SESSION['ivb_config_aviso']);
$falhaConfigIvb = '';
try {
    $valoresIvb = ivbConfigCarregar($pdo_master, $empresaId);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['salvar_config_ivb'])) {
        $tokenIvb = $_POST['csrf_ivb_config'] ?? null;
        if (!is_string($tokenIvb) || !hash_equals($_SESSION['ivb_config_csrf'], $tokenIvb)) {
            http_response_code(403);
            $falhaConfigIvb = 'Sessão inválida. Atualize a página antes de salvar.';
        } else {
            [$valoresIvb, $errosIvb] = ivbConfigValidar($parametrosIvb['ivb'], (array)($_POST['ivb'] ?? []));
            if (!$errosIvb) {
                ivbConfigSalvar($pdo_master, $empresaId, (int)$_SESSION['usuario_id'], $valoresIvb);
                $_SESSION['ivb_config_aviso'] = 'Parâmetros salvos no SuperDunga.';
                header('Location: integracao_vendas.php#configuracao', true, 303);
                exit;
            }
            http_response_code(422);
        }
    }
} catch (Throwable $e) {
    error_log('IVB: falha na configuracao: ' . get_class($e));
    $falhaConfigIvb = 'Não foi possível acessar ou salvar os parâmetros. Nenhuma configuração foi confirmada.';
}
$textoParametroIvb = static function (string $texto): string {
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
require __DIR__ . '/../../layout/header.php';
?>

<section class="mb-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div>
            <h1 class="h3 fw-bold mb-1">Integração de Vendas</h1>
            <p class="text-muted mb-0">IVB do Armazém</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <a href="menu_fechamento.php" class="btn btn-outline-secondary">Voltar ao fechamento</a>
        </div>
    </div>
</section>

<ul id="ivb-abas" class="nav nav-tabs mb-3" role="tablist" aria-label="Integração de Vendas">
    <?php foreach (['configuracao' => 'Configuração', 'cadastros' => 'Cadastros', 'vendas' => 'Vendas'] as $abaIvb => $rotuloAbaIvb): ?>
        <?php $abaInicialIvb = $abaIvb === 'configuracao'; ?>
        <li class="nav-item" role="presentation">
            <button type="button" id="ivb-aba-<?= $abaIvb ?>" class="nav-link<?= $abaInicialIvb ? ' active' : '' ?>"
                    data-bs-toggle="tab" data-bs-target="#ivb-painel-<?= $abaIvb ?>" role="tab"
                    aria-controls="ivb-painel-<?= $abaIvb ?>" aria-selected="<?= $abaInicialIvb ? 'true' : 'false' ?>"<?= $abaInicialIvb ? '' : ' tabindex="-1"' ?>><?= $rotuloAbaIvb ?></button>
        </li>
    <?php endforeach; ?>
</ul>

<div class="tab-content">
<div class="tab-pane" id="ivb-painel-cadastros" role="tabpanel" aria-labelledby="ivb-aba-cadastros" tabindex="0">
<section aria-labelledby="previa-titulo">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 id="previa-titulo" class="h5 mb-0">Prévia dos cadastros pendentes</h2>
        <span class="badge text-bg-secondary">Somente leitura</span>
    </div>
    <div class="mb-3">
        <button type="button" id="previa-gerar" class="btn btn-primary"
                data-csrf="<?= htmlspecialchars($_SESSION['ivb_previa_csrf'], ENT_QUOTES, 'UTF-8') ?>">Gerar prévia</button>
    </div>
    <p id="previa-estado" class="text-muted mb-3" role="status">Nenhuma prévia gerada.</p>
    <div id="previa-resultado" hidden>
        <p id="previa-totais" class="fw-semibold mb-1"></p>
        <p class="small text-muted mb-3">Classificação pela chave do IVB. As descrições identificam os registros; não são uma comparação de todos os campos.</p>
        <div class="row g-3 mb-3">
            <div class="col-md-5 col-lg-4">
                <label class="form-label" for="previa-tabela">Cadastro</label>
                <select id="previa-tabela" class="form-select">
                    <option value="">Todos</option>
                </select>
            </div>
            <div class="col-md-4 col-lg-3">
                <label class="form-label" for="previa-acao">Ação prevista</label>
                <select id="previa-acao" class="form-select">
                    <option value="">Todas</option>
                    <option value="incluir">Incluir</option>
                    <option value="atualizar">Atualizar</option>
                </select>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle mb-2">
                <thead>
                    <tr>
                        <th scope="col">Cadastro</th>
                        <th scope="col">Chave</th>
                        <th scope="col">Principal</th>
                        <th scope="col">Auxiliar atual</th>
                        <th scope="col">Ação prevista</th>
                    </tr>
                </thead>
                <tbody id="previa-registros"></tbody>
            </table>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <button type="button" id="previa-anterior" class="btn btn-sm btn-outline-secondary" aria-label="Página anterior">&lsaquo;</button>
            <button type="button" id="previa-proxima" class="btn btn-sm btn-outline-secondary" aria-label="Próxima página">&rsaquo;</button>
            <span id="previa-paginacao" class="small text-muted" role="status"></span>
        </div>
    </div>
</section>
</div>

<div class="tab-pane" id="ivb-painel-vendas" role="tabpanel" aria-labelledby="ivb-aba-vendas" tabindex="0">
<?php require __DIR__ . '/ivb_divergencias_lote.php'; ?>
</div>

<div class="tab-pane show active" id="ivb-painel-configuracao" role="tabpanel" aria-labelledby="ivb-aba-configuracao" tabindex="0">
<section aria-labelledby="parametros-ivb-titulo">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 id="parametros-ivb-titulo" class="h5 mb-0">Parâmetros do IVB</h2>
        <span class="badge text-bg-secondary">Integração inativa</span>
    </div>
    <?php if ($avisoIvb !== ''): ?>
        <div class="alert alert-success" role="status"><?= $textoParametroIvb($avisoIvb) ?></div>
    <?php endif; ?>
    <?php if ($falhaConfigIvb !== '' || $errosIvb): ?>
        <div class="alert alert-danger" role="alert"><?= $textoParametroIvb($falhaConfigIvb ?: 'Corrija os parâmetros destacados. Nenhuma alteração foi salva.') ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-6">
            <form method="post" action="integracao_vendas.php#configuracao">
            <input type="hidden" name="csrf_ivb_config" value="<?= $textoParametroIvb($_SESSION['ivb_config_csrf']) ?>">
            <h3 class="h6 mb-3">Configuração do Armazém</h3>
            <?php foreach ($parametrosIvb['ivb'] as $grupo => $parametros): ?>
                <?php $abrirGrupo = $grupo === 'Empresas e vendas' || array_intersect(array_column($parametros, 0), array_keys($errosIvb)); ?>
                <details class="border-bottom mb-2 pb-2"<?= $abrirGrupo ? ' open' : '' ?>>
                    <summary class="fw-semibold py-2"><?= $textoParametroIvb($grupo) ?></summary>
                    <table class="table table-sm align-middle mb-1">
                        <caption class="visually-hidden"><?= $textoParametroIvb($grupo) ?></caption>
                        <thead>
                            <tr><th scope="col">Parâmetro</th><th scope="col" class="w-50">Valor</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($parametros as [$chave, $rotulo, $padrao, $tipo]): ?>
                                <?php
                                $valor = $valoresIvb[$chave] ?? $padrao;
                                $regras = ivbConfigRegras($tipo);
                                $campo = 'ivb-config-' . $chave;
                                $erro = $errosIvb[$chave] ?? '';
                                $atributos = 'id="' . $campo . '" name="ivb[' . $chave . ']"';
                                if ($erro !== '') {
                                    $atributos .= ' aria-invalid="true" aria-describedby="' . $campo . '-erro"';
                                }
                                ?>
                                <tr>
                                    <th scope="row" class="fw-normal">
                                        <label for="<?= $campo ?>"><?= $textoParametroIvb($rotulo) ?></label>
                                        <code class="d-block text-muted small text-break"><?= $textoParametroIvb($chave) ?></code>
                                    </th>
                                    <td>
                                        <?php if ($tipo === 'sim_nao'): ?>
                                            <select <?= $atributos ?> class="form-select form-select-sm<?= $erro ? ' is-invalid' : '' ?>">
                                                <option value="S"<?= $valor === 'S' ? ' selected' : '' ?>>Sim (S)</option>
                                                <option value="N"<?= $valor === 'N' ? ' selected' : '' ?>>Não (N)</option>
                                            </select>
                                        <?php else: ?>
                                            <input <?= $atributos ?> type="text" inputmode="<?= $regras['entrada'] ?>"
                                                   maxlength="<?= $regras['maximo'] ?>"<?= $regras['obrigatorio'] ? ' required' : '' ?>
                                                   <?php if ($regras['padrao'] !== null): ?>pattern="<?= $textoParametroIvb($regras['padrao']) ?>"<?php endif; ?>
                                                   class="form-control form-control-sm<?= $erro ? ' is-invalid' : '' ?>"
                                                   value="<?= $textoParametroIvb($valor) ?>">
                                        <?php endif; ?>
                                        <?php if ($erro !== ''): ?>
                                            <div class="invalid-feedback" id="<?= $campo ?>-erro"><?= $textoParametroIvb($erro) ?></div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endforeach; ?>
            <button class="btn btn-primary mt-2" type="submit" name="salvar_config_ivb" value="1">Salvar parâmetros</button>
            </form>
        </div>
        <div class="col-lg-6">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <h3 class="h6 mb-0">Regras combinadas para o SuperDunga</h3>
                <span class="badge text-bg-warning">Não habilitadas</span>
            </div>
            <dl class="mb-0">
                <?php foreach ($parametrosIvb['superdunga'] as [$rotulo, $regra]): ?>
                    <div class="row g-1 border-bottom py-2 mx-0">
                        <dt class="col-sm-4"><?= $textoParametroIvb($rotulo) ?></dt>
                        <dd class="col-sm-8 mb-0"><?= $textoParametroIvb($regra) ?></dd>
                    </div>
                <?php endforeach; ?>
            </dl>
        </div>
    </div>
</section>
</div>
</div>

<script src="integracao_vendas_previa.js?v=3" defer></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const abas = document.getElementById('ivb-abas');
    const enderecos = new Map([
        ['#configuracao', 'configuracao'], ['#cadastros', 'cadastros'],
        ['#vendas', 'vendas'], ['#divergencias-ivb', 'vendas'],
    ]);
    function abrirAbaDaUrl() {
        const aba = enderecos.get(window.location.hash);
        if (aba) bootstrap.Tab.getOrCreateInstance(document.getElementById(`ivb-aba-${aba}`)).show();
    }
    abrirAbaDaUrl();
    abas.addEventListener('shown.bs.tab', (evento) => {
        const aba = evento.target.id.replace('ivb-aba-', '');
        if (enderecos.get(window.location.hash) !== aba) history.replaceState(history.state, '', `#${aba}`);
    });
    window.addEventListener('hashchange', abrirAbaDaUrl);
});
</script>
<?php require __DIR__ . '/../../layout/footer.php'; ?>
