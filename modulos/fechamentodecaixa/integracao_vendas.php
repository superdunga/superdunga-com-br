<?php
$apiPrevia = isset($_GET['previa']);
if ($apiPrevia) {
    ini_set('display_errors', '0');
}
require_once __DIR__ . '/../../config/auth.php';
require_once __DIR__ . '/../../config/conexao.php';
require_once __DIR__ . '/../../config/modulos.php';
require_once __DIR__ . '/ivb_acesso.php';

$empresaId = (int)($_SESSION['empresa_id'] ?? 0);
$perfilIvb = (string)($_SESSION['nivel'] ?? '');
$usuarioIvb = (int)($_SESSION['usuario_id'] ?? 0);
$secoesIvb = ivbSecoesPermitidas($pdo_master, $empresaId, $perfilIvb, $usuarioIvb);
$postIvb = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$secaoIvb = ivbSecaoRequisitada($secoesIvb, $_GET, $postIvb ? $_POST : []);
if ($secaoIvb === null) {
    renderizarAcessoNegadoModulo();
}
foreach (['ivb_previa_csrf', 'ivb_config_csrf', 'ivb_producao_aviso', 'ivb_config_aviso',
          'ivb_cadastros_https_aviso', 'ivb_lote_homologacao', 'ivb_relatorio_homologacao'] as $chaveSessaoIvb) {
    // Keep existing component APIs, but bind each form and flash message to its tenant.
    $_SESSION[$chaveSessaoIvb] =& $_SESSION['ivb_empresas'][$empresaId][$chaveSessaoIvb];
}
require_once __DIR__ . '/ivb_homologacao_web.php';
if (isset($_GET['homologacao'])) {
    if ($empresaId !== 1) {
        http_response_code(404);
        exit;
    }
    ivbHomologacaoWebResponder();
    exit;
}
if (isset($_GET['execucao_ivb'])) {
    ini_set('display_errors', '0');
    require_once __DIR__ . '/ivb_execucao_operador.php';
    $usuario = (int)($_SESSION['usuario_id'] ?? 0);
    $csrf = (string)($_SESSION['ivb_previa_csrf'] ?? '');
    session_write_close();
    ivbExecucaoOperador($empresaId, $secoesIvb, $usuario, $csrf);
    exit;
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
            $definicao = ivbConfigDefinicao($empresaId);
            [$ignorar, $bloqueio] = ivbConfigPrevia($definicao['ivb'], ivbConfigCarregar($pdo_master, $empresaId), $empresaId);
            if ($bloqueio !== '') {
                ivbPreviaResponder(422, ['erro' => $bloqueio]);
                exit;
            }
            $resposta = ivbPreviaFila(static function (&$estado, $agora, &$alterar) use ($usuario, $ignorar, $empresaId): array {
                return ivbPreviaPedir($estado, $agora, $alterar, $usuario, $ignorar, $empresaId);
            }, $empresaId);
        } elseif (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' &&
            is_string($_GET['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $_GET['id'])) {
            $resposta = ivbPreviaFila(static function ($estado) use ($usuario): array {
                return ivbPreviaStatus($estado, $usuario, $_GET['id']);
            }, $empresaId);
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
require_once __DIR__.'/ivb_cadastros_execucoes.php';
if ($postIvb && isset($_POST['executar_apenas_cadastros'])) {
    if ($secaoIvb !== 'cadastros' || !isset($secoesIvb['cadastros']) || !ivbCadExecAtivo($empresaId)
        || !hash_equals($_SESSION['ivb_previa_csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit;
    }
    try {
        $ok = ivbCadExecAbrir($pdo_master, $empresaId, (string)$_POST['executar_apenas_cadastros'], $usuarioIvb);
        $_SESSION['ivb_empresas'][$empresaId]['aviso_cad'] = $ok ? 'Lote de cadastros solicitado.' : 'Lote já solicitado ou outra execução em andamento.';
    } catch (Throwable $e) {
        $_SESSION['ivb_empresas'][$empresaId]['aviso_cad'] = 'Não foi possível executar. Confira a configuração e gere uma nova prévia.';
    }
    header('Location: integracao_vendas.php?secao=cadastros',true,303); exit;
}
if ($postIvb && isset($_POST['disparar_ivb_producao'])) {
    require_once __DIR__ . '/ivb_producao_canal.php';
    $csrf = $_POST['csrf_ivb_producao'] ?? null;
    if (!in_array($secaoIvb, ['cadastros', 'vendas'], true)
        || !ivbProducaoCanalDisparoHabilitado($empresaId) || !is_string($csrf)
        || !hash_equals($_SESSION['ivb_previa_csrf'], $csrf)) {
        http_response_code(403);
        exit;
    }
    try {
        require_once __DIR__ . '/ivb_configuracao.php';
        $configIvbProducao = ivbConfigCarregar($pdo_master, $empresaId);
        if (($configIvbProducao['IntegraAuto'] ?? null) !== 'N') {
            throw new RuntimeException('O disparo manual exige o automatico desligado.');
        }
        $padroes = ivbConfigPadroes(ivbConfigDefinicao($empresaId)['ivb']);
        if (!ivbConfigConexoesConferem($empresaId, array_replace($padroes, $configIvbProducao), $padroes)) {
            throw new RuntimeException('Os conectores nao correspondem a configuracao da empresa.');
        }
        $operadorIvbProducao = (int)($_SESSION['usuario_id'] ?? 0);
        $fasesDaSecao = $secaoIvb === 'cadastros' ? ['cadastros', 'compras_cte'] : ['vendas_aptas'];
        [, $respostaIvbProducao] = ivbProducaoCanalTransacao(static function (&$estado, string $dir) use ($operadorIvbProducao, $fasesDaSecao, $empresaId) {
            $arquivo = $dir . '/lote-manual-aprovado.json';
            $raw = is_file($arquivo) ? file_get_contents($arquivo, false, null, 0, IVB_PRODUCAO_CANAL_LIMITE + 1) : false;
            $aprovacao = is_string($raw) && strlen($raw) <= IVB_PRODUCAO_CANAL_LIMITE ? json_decode($raw, true) : null;
            return is_array($aprovacao) ? ivbProducaoCanalDisparar($estado, $aprovacao, $operadorIvbProducao, time(), $fasesDaSecao, $empresaId)
                : [422, ['erro' => 'Nenhum lote manual aprovado.']];
        }, $empresaId);
        $_SESSION['ivb_producao_aviso'] = $respostaIvbProducao['erro'] ?? 'Etapa enviada ao auxiliar.';
    } catch (Throwable $erroIvbProducao) {
        error_log('IVB disparo producao: ' . get_class($erroIvbProducao));
        $_SESSION['ivb_producao_aviso'] = 'O disparo foi bloqueado. Confira a configuração e a aprovação.';
    }
    header('Location: integracao_vendas.php?secao=' . $secaoIvb, true, 303);
    exit;
}
require_once __DIR__ . '/ivb_cadastros_https.php';
require_once __DIR__ . '/ivb_conector_prontidao.php';
if ($secaoIvb === 'cadastros' && ivbCadastrosHabilitado($empresaId)) {
    $avisoCadastrosHttps = $_SESSION['ivb_cadastros_https_aviso'] ?? '';
    $_SESSION['ivb_cadastros_https_aviso'] = null;
    try {
        $configCadastrosHttps = ivbCadastrosConfiguracao($empresaId);
        if ($configCadastrosHttps === null) {
            throw new RuntimeException('Credenciais dos conectores indisponiveis.');
        }
        $dirCadastrosHttps = $configCadastrosHttps[0];
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['abrir_previa_cadastros_https'])) {
            $csrf = $_POST['csrf_cadastros_https'] ?? null;
            if (!is_string($csrf) || !hash_equals($_SESSION['ivb_previa_csrf'], $csrf)) {
                http_response_code(403);
                exit;
            }
            require_once __DIR__ . '/ivb_configuracao.php';
            $definicao = ivbConfigDefinicao($empresaId);
            [$ignorar, $bloqueio] = ivbConfigPrevia($definicao['ivb'], ivbConfigCarregar($pdo_master, $empresaId), $empresaId);
            if ($bloqueio === '') {
                $identidades = $configCadastrosHttps[3];
                [, $resposta] = ivbCadastrosFila($dirCadastrosHttps, static function (&$estado, $agora) use ($ignorar, $identidades, $empresaId) {
                    return ivbCadastrosAbrir($estado, $agora, $ignorar, $identidades, $empresaId);
                }, $empresaId);
                $bloqueio = $resposta['erro'] ?? '';
            }
            $_SESSION['ivb_cadastros_https_aviso'] = $bloqueio ?: 'Prévia aberta. Aguardando os dois conectores.';
            header('Location: integracao_vendas.php?secao=cadastros', true, 303);
            exit;
        }
        $painelCadastrosHttps = ivbCadastrosFila($dirCadastrosHttps, 'ivbCadastrosResumo', $empresaId);
    } catch (Throwable $e) {
        error_log('IVB: previa de cadastros HTTPS: ' . get_class($e));
        $painelCadastrosHttps = ['situacao' => 'indisponivel'];
    }
}
require_once __DIR__ . '/ivb_configuracao.php';
$parametrosIvb = ivbConfigDefinicao($empresaId);
if ($secaoIvb === 'configuracao') {
if (!isset($_SESSION['ivb_config_csrf'])) {
    $_SESSION['ivb_config_csrf'] = bin2hex(random_bytes(32));
}
$errosIvb = $valoresIvb = [];
$avisoIvb = $_SESSION['ivb_config_aviso'] ?? '';
$_SESSION['ivb_config_aviso'] = null;
$falhaConfigIvb = '';
try {
    $valoresIvb = ivbConfigCarregar($pdo_master, $empresaId);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['salvar_config_ivb'])) {
        $tokenIvb = $_POST['csrf_ivb_config'] ?? null;
        if (!is_string($tokenIvb) || !hash_equals($_SESSION['ivb_config_csrf'], $tokenIvb)) {
            http_response_code(403);
            $falhaConfigIvb = 'Sessão inválida. Atualize a página antes de salvar.';
        } else {
            [$valoresIvb, $errosIvb] = ivbConfigValidarFormulario(
                $empresaId, $parametrosIvb['ivb'], (array)($_POST['ivb'] ?? []), $valoresIvb
            );
            if (!$errosIvb) {
                ivbConfigSalvar($pdo_master, $empresaId, (int)$_SESSION['usuario_id'], $valoresIvb);
                $_SESSION['ivb_config_aviso'] = 'Parâmetros salvos no SuperDunga.';
                header('Location: integracao_vendas.php?secao=configuracao', true, 303);
                exit;
            }
            http_response_code(422);
        }
    }
} catch (Throwable $e) {
    error_log('IVB: falha na configuracao: ' . get_class($e));
    $falhaConfigIvb = 'Não foi possível acessar ou salvar os parâmetros. Nenhuma configuração foi confirmada.';
}
}
$textoParametroIvb = static function (string $texto): string {
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};
require __DIR__ . '/../../layout/header.php';
?>

<section class="mb-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
        <div>
            <h1 class="h3 fw-bold mb-1"><?= $textoParametroIvb($secoesIvb[$secaoIvb] ?? 'Integração de Vendas') ?></h1>
            <p class="text-muted mb-0"><?= $textoParametroIvb($empresaNome ?: 'Empresa ' . $empresaId) ?></p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($secaoIvb !== ''): ?>
                <a href="integracao_vendas.php" class="btn btn-outline-secondary">Voltar à integração</a>
            <?php else: ?>
                <a href="menu_fechamento.php" class="btn btn-outline-secondary">Voltar ao fechamento</a>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php if ($secaoIvb === ''): ?>
<div class="row g-3">
    <?php foreach ($secoesIvb as $chaveSecao => $rotuloSecao): ?>
        <div class="col-sm-6 col-lg-4">
            <div class="card module-card h-100 shadow-sm">
                <div class="card-body d-flex flex-column gap-3">
                    <h2 class="h6 fw-bold mb-0"><?= $textoParametroIvb($rotuloSecao) ?></h2>
                    <a class="btn btn-outline-primary mt-auto" id="ivb-secao-<?= $chaveSecao ?>"
                       href="integracao_vendas.php?secao=<?= $chaveSecao ?>"
                       aria-label="Acessar <?= $textoParametroIvb($rotuloSecao) ?>">Acessar</a>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<script>
(() => {
    const secao = window.location.hash === '#divergencias-ivb' ? 'vendas' : window.location.hash.slice(1);
    const link = document.getElementById('ivb-secao-' + secao);
    if (link) window.location.replace(link.href);
})();
</script>
<?php endif; ?>

<?php if ($secaoIvb === 'cadastros'): ?>
<?php ob_start(); ?>
<?php require_once __DIR__ . '/ivb_execucao_fila.php'; ?>
<?php if (ivbExecucaoDisponivel($empresaId)): ?>
    <?php require __DIR__ . '/ivb_producao_painel.php'; ?>
<?php endif; ?>
<?php if (isset($painelCadastrosHttps)): ?>
    <section class="mb-4" aria-labelledby="ivb-cadastros-https-titulo">
        <h2 class="h5" id="ivb-cadastros-https-titulo">Prévia pelos dois conectores</h2>
        <?php $situacaoCadastrosHttps = $painelCadastrosHttps['situacao']; ?>
        <?php if ($situacaoCadastrosHttps === 'indisponivel'): ?>
            <p class="text-muted">Prévia indisponível neste ambiente.</p>
        <?php else: ?>
            <?php if ($avisoCadastrosHttps !== ''): ?>
                <p role="status"><?= $textoParametroIvb($avisoCadastrosHttps) ?></p>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <?php if ($situacaoCadastrosHttps !== 'aguardando'): ?>
                    <form method="post" action="integracao_vendas.php?secao=cadastros">
                        <input type="hidden" name="csrf_cadastros_https" value="<?= $textoParametroIvb($_SESSION['ivb_previa_csrf']) ?>">
                        <button type="submit" name="abrir_previa_cadastros_https" value="1" class="btn btn-outline-primary">Abrir prévia somente leitura</button>
                    </form>
                <?php else: ?>
                    <a class="btn btn-outline-secondary" href="integracao_vendas.php?secao=cadastros">Atualizar resultado</a>
                <?php endif; ?>
            </div>
            <?php if ($situacaoCadastrosHttps === 'aguardando'): ?>
                <ul class="list-unstyled text-muted mb-0">
                    <?php foreach (['principal' => 'Principal', 'auxiliar' => 'Auxiliar'] as $ladoCadastros => $nomeCadastros): ?>
                        <li><?= $textoParametroIvb($nomeCadastros) ?>:
                            <?= in_array($ladoCadastros, $painelCadastrosHttps['recebidos'], true) ? 'Recebido' : 'Aguardando' ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php elseif ($situacaoCadastrosHttps === 'concluido'): ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr><th scope="col">Cadastro</th><th scope="col">Incluir</th><th scope="col">Candidatos a atualizar</th><th scope="col">Manter no auxiliar</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($painelCadastrosHttps['tabelas'] as $tabelaCadastros => $linhaCadastros): ?>
                                <tr>
                                    <th scope="row">
                                        <?= $textoParametroIvb($tabelaCadastros) ?>
                                        <?php if ($linhaCadastros['amostra']): ?>
                                            <details class="small fw-normal">
                                                <summary>Amostra de chaves pendentes</summary>
                                                <ul class="mb-0">
                                                    <?php foreach ($linhaCadastros['amostra'] as $chaveCadastros): ?>
                                                        <li><?= $textoParametroIvb($chaveCadastros['chave'] . ': ' . $chaveCadastros['acao']) ?></li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            </details>
                                        <?php endif; ?>
                                    </th>
                                    <td><?= (int)$linhaCadastros['incluir'] ?></td>
                                    <td><?= (int)$linhaCadastros['atualizar'] ?></td>
                                    <td><?= (int)$linhaCadastros['sem_acao'] ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
    <?php if (ivbCadExecAtivo($empresaId)): ?>
        <?php require __DIR__.'/ivb_cadastros_historico_execucao.php'; ?>
    <?php endif; ?>
<?php $consultasIvb = trim(ob_get_clean()); ?>
<section aria-labelledby="previa-titulo" data-empresa="<?= $empresaId ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 id="previa-titulo" class="h5 mb-0">Próximo envio de cadastros</h2>
        <span class="badge text-bg-secondary">Somente leitura</span>
    </div>
    <div class="mb-3">
        <button type="button" id="previa-gerar" class="btn btn-primary"
                data-csrf="<?= htmlspecialchars($_SESSION['ivb_previa_csrf'], ENT_QUOTES, 'UTF-8') ?>">Gerar prévia</button>
    </div>
    <p id="previa-estado" class="text-muted mb-3" role="status">Nenhuma prévia carregada nesta tela.</p>
    <div id="previa-resultado" hidden>
        <?php if (ivbCadExecAtivo($empresaId)): ?>
        <form method="post" action="?secao=cadastros" class="mb-2">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ivb_previa_csrf'],ENT_QUOTES,'UTF-8') ?>">
            <button id="previa-executar" name="executar_apenas_cadastros" disabled class="btn btn-success">Executar cadastros</button>
        </form>
        <?php else: ?>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <button type="button" disabled class="btn btn-success" aria-describedby="previa-execucao-indisponivel">Executar cadastros</button>
            <span id="previa-execucao-indisponivel" class="small text-muted">Execução indisponível neste ambiente.</span>
        </div>
        <?php endif; ?>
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
                <label class="form-label" for="previa-acao">Situação no auxiliar</label>
                <select id="previa-acao" class="form-select">
                    <option value="">Todas</option>
                    <option value="incluir">Novos no auxiliar</option>
                    <option value="atualizar">Já existentes no auxiliar</option>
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
                        <th scope="col">Situação no auxiliar</th>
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
<?php if ($consultasIvb !== ''): ?>
<details class="mt-3"><summary>Outras consultas e controles</summary><?= $consultasIvb ?></details>
<?php endif; ?>
<?php require __DIR__ . '/ivb_cadastros_ultima_previa.php'; ?>
<script src="integracao_vendas_previa.js?v=5" defer></script>
<?php endif; ?>

<?php if ($secaoIvb === 'vendas'): ?>
<?php require __DIR__ . '/ivb_relatorio_homologacao.php'; ?>
<?php require_once __DIR__ . '/ivb_execucao_fila.php'; ?>
<?php if (ivbExecucaoDisponivel($empresaId)): ?>
    <?php require __DIR__ . '/ivb_producao_painel.php'; ?>
    <?php require __DIR__ . '/ivb_execucao_painel.php'; ?>
<?php else: ?>
    <?php require __DIR__ . '/ivb_divergencias_lote.php'; ?>
<?php endif; ?>
<?php endif; ?>

<?php if ($secaoIvb === 'configuracao'): ?>
<?php
require_once __DIR__ . '/ivb_conector_prontidao.php';
$falhaRecibosIvb = false;
try {
    $recibosIvb = ivbConectorRecibosDoPainel($empresaId);
} catch (Throwable $e) {
    error_log('IVB: falha na leitura dos recibos: ' . get_class($e));
    $falhaRecibosIvb = true;
}
$fusoRecibosIvb = new DateTimeZone('America/Sao_Paulo');
require_once __DIR__ . '/ivb_monitor_lib.php';
$estadosMonitorIvb = [];
try {
    $estadosMonitorIvb = ivbMonitorEstados($pdo_master, $empresaId, time());
} catch (PDOException $e) {
    // The per-company monitor can be provisioned after the configuration screen.
}
$rotulosMonitorIvb = [
    'ok' => 'Leitura confirmada', 'falha' => 'Falha na leitura',
    'sem_comunicacao' => 'Sem resposta recente', 'aguardando' => 'Aguardando primeiro sinal',
    'nao_configurado' => 'Não configurado', 'indisponivel' => 'Monitor indisponível',
];
?>
<section class="mb-4" aria-labelledby="ivb-conectores-titulo" id="ivb-monitor" data-empresa="<?= (int)$empresaId ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 id="ivb-conectores-titulo" class="h5 mb-0">Conexões</h2>
        <span class="badge text-bg-secondary">Somente leitura</span>
    </div>
    <?php if ($falhaRecibosIvb): ?>
        <p class="text-muted mb-2" role="status">Recibos dos conectores indisponíveis.</p>
    <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr><th scope="col">Servidor</th><th scope="col">Estado do monitor</th><th scope="col">Último sinal (Brasília)</th><th scope="col">Último caminho confirmado</th><th scope="col">Último teste manual (Brasília)</th></tr>
                </thead>
                <tbody>
                    <?php foreach (['principal' => 'Firebird principal', 'auxiliar' => 'Firebird auxiliar'] as $ladoIvb => $nomeIvb): ?>
                        <?php
                        $horaIvb = $recibosIvb[$ladoIvb]['hora'] ?? null;
                        $monitorIvb = $estadosMonitorIvb[$ladoIvb] ?? [];
                        $caminhoIvb = $monitorIvb['caminho'] ?? $recibosIvb[$ladoIvb]['caminho'] ?? null;
                        ?>
                        <tr data-monitor-lado="<?= $ladoIvb ?>">
                            <th scope="row"><?= $textoParametroIvb($nomeIvb) ?></th>
                            <td data-estado><?= $textoParametroIvb($rotulosMonitorIvb[$monitorIvb['estado'] ?? 'indisponivel']) ?></td>
                            <td data-sinal><?= $textoParametroIvb($monitorIvb['recebido'] ?? 'Nenhum sinal') ?></td>
                            <td data-caminho>
                                <?php if ($caminhoIvb !== null): ?>
                                    <code class="text-break"><?= $textoParametroIvb($caminhoIvb) ?></code>
                                <?php else: ?>
                                    <span class="text-muted">Não verificado</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($horaIvb !== null): ?>
                                    <time datetime="<?= $textoParametroIvb($horaIvb->format(DATE_ATOM)) ?>"><?= $textoParametroIvb($horaIvb->setTimezone($fusoRecibosIvb)->format('d/m/Y H:i:s')) ?></time>
                                <?php else: ?>
                                    <span class="text-muted">Nenhum teste confirmado</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
</section>
<script src="ivb_monitor_painel.js" defer></script>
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

    <div class="row gy-4">
        <div class="col-12">
            <form method="post" action="integracao_vendas.php?secao=configuracao">
            <input type="hidden" name="csrf_ivb_config" value="<?= $textoParametroIvb($_SESSION['ivb_config_csrf']) ?>">
            <h3 class="h6 mb-3">Parâmetros da empresa</h3>
            <?php foreach ($parametrosIvb['ivb'] as $grupo => $parametros): ?>
                <?php if ($grupo === 'Conexões') { continue; } ?>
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
                                $ajuda = $parametrosIvb['ajuda'][$chave] ?? '';
                                $descricoes = [];
                                $atributos = 'id="' . $campo . '" name="ivb[' . $chave . ']"';
                                if ($erro !== '') {
                                    $atributos .= ' aria-invalid="true"';
                                    $descricoes[] = $campo . '-erro';
                                }
                                if ($ajuda !== '') {
                                    $descricoes[] = $campo . '-ajuda';
                                }
                                if ($descricoes) {
                                    $atributos .= ' aria-describedby="' . implode(' ', $descricoes) . '"';
                                }
                                ?>
                                <tr>
                                    <th scope="row" class="fw-normal">
                                        <label for="<?= $campo ?>"><?= $textoParametroIvb($rotulo) ?></label>
                                        <code class="d-block text-muted small text-break"><?= $textoParametroIvb($chave) ?></code>
                                    </th>
                                    <td>
                                        <?php if ($tipo === 'sim_nao'): ?>
                                            <select <?= $atributos ?> class="form-select form-select-sm<?= $erro ? ' is-invalid' : ' border-secondary' ?>">
                                                <option value="S"<?= $valor === 'S' ? ' selected' : '' ?>>Sim (S)</option>
                                                <option value="N"<?= $valor === 'N' ? ' selected' : '' ?>>Não (N)</option>
                                            </select>
                                        <?php elseif ($tipo === 'data'): ?>
                                            <input <?= $atributos ?> type="date" required
                                                   class="form-control form-control-sm<?= $erro ? ' is-invalid' : ' border-secondary' ?>"
                                                   value="<?= $textoParametroIvb($valor) ?>">
                                        <?php else: ?>
                                            <input <?= $atributos ?> type="text" inputmode="<?= $regras['entrada'] ?>"
                                                   maxlength="<?= $regras['maximo'] ?>"<?= $regras['obrigatorio'] ? ' required' : '' ?>
                                                   <?php if ($regras['padrao'] !== null): ?>pattern="<?= $textoParametroIvb($regras['padrao']) ?>"<?php endif; ?>
                                                   class="form-control form-control-sm<?= $erro ? ' is-invalid' : ' border-secondary' ?>"
                                                   value="<?= $textoParametroIvb($valor) ?>">
                                        <?php endif; ?>
                                        <?php if ($erro !== ''): ?>
                                            <div class="invalid-feedback" id="<?= $campo ?>-erro"><?= $textoParametroIvb($erro) ?></div>
                                        <?php endif; ?>
                                        <?php if ($ajuda !== ''): ?>
                                            <div class="form-text text-danger"
                                                 id="<?= $campo ?>-ajuda"><?= $textoParametroIvb($ajuda) ?></div>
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
        <section class="col-12" aria-labelledby="ivb-regras-gerais-titulo">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <h3 class="h6 mb-0" id="ivb-regras-gerais-titulo">Regras gerais da integração</h3>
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
        </section>
    </div>
</section>
<?php endif; ?>
<?php require __DIR__ . '/../../layout/footer.php'; ?>
