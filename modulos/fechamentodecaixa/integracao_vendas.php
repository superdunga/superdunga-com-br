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
require_once __DIR__.'/ivb_vendas_fila.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['estado_cadastros'])) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if ($secaoIvb !== 'cadastros' || $usuarioIvb < 1 || !ivbCadExecAtivo($empresaId)) {
        http_response_code(403); echo '{}'; exit;
    }
    session_write_close();
    try {
        $ultimoCad = ivbCadExecHistorico($pdo_master, $empresaId, true)[0] ?? [];
        echo json_encode(ivbCadExecEstadoHistorico($ultimoCad));
    } catch (Throwable $erro) {
        http_response_code(503); echo '{}';
    }
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && (isset($_GET['estado_previa_venda']) || isset($_GET['estado_revisao_venda']) || isset($_GET['estado_envio_venda']))) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if ($secaoIvb !== 'vendas' || $usuarioIvb < 1 || !ivbVendasAtivo($empresaId)) {
        http_response_code(403); echo '{}'; exit;
    }
    session_write_close();
    try {
        $pedidoAtual = ivbVendasFila(static function ($estado) use ($usuarioIvb): array {
            if (isset($_GET['estado_envio_venda'])) {
                return ivbVendasPedidoStatusOperador($estado, $usuarioIvb, $_GET['estado_envio_venda'], 'gravar') ?? [];
            }
            if (isset($_GET['estado_previa_venda'])) {
                return ivbVendasPreviaOperador($estado, $usuarioIvb, $_GET['estado_previa_venda']) ?? [];
            }
            return ivbVendasRevisaoOperador($estado, $usuarioIvb, $_GET['estado_revisao_venda']) ?? [];
        }, $empresaId);
        if (!$pedidoAtual) { http_response_code(404); echo '{}'; exit; }
        echo json_encode(ivbVendasEstadoPrevia($pedidoAtual));
    } catch (Throwable $erro) {
        http_response_code(503); echo '{}';
    }
    exit;
}
if ($postIvb && isset($_POST['integrar_vendas_manual'])) {
    if ($secaoIvb !== 'vendas' || !isset($secoesIvb['vendas']) || !ivbVendasAtivo($empresaId)
        || !is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['ivb_previa_csrf'], $_POST['csrf'])) {
        http_response_code(403); exit;
    }
    $destinoVendas = 'integracao_vendas.php?secao=vendas';
    try {
        require_once __DIR__.'/ivb_configuracao.php';
        $grupos = ivbConfigDefinicao($empresaId)['ivb'];
        $padroes = ivbConfigPadroes($grupos);
        [$config, $erros] = ivbConfigValidar($grupos, array_replace($padroes, ivbConfigCarregar($pdo_master, $empresaId)));
        $inicio = $_POST['inicio'] ?? ($config['DataInicialVendas'] ?? null);
        $modoVendas = $_POST['modo_vendas'] ?? 'previa';
        if ($erros || !ivbConfigConexoesConferem($empresaId, $config, $padroes)
            || !is_string($_POST['integrar_vendas_manual']) || !is_string($inicio)
            || !is_string($modoVendas) || (!in_array($modoVendas,['retomar','cancelar'],true) && !is_string($_POST['fim'] ?? null))) {
            throw new RuntimeException('Pedido ou configuração inválida.');
        }
        $parametros = array_intersect_key($config, array_flip(['TipoVenda', 'FiltroReceb', 'TiposReceb',
            'SometeFinanceiroGerado', 'DataInicialVendas', 'DadosClienteNFCE', 'ManterNome', 'VerificarEstoque',
            'SimplesNacional', 'ImportarVBStatusCancelado', 'IntegraAuto', 'EmpOrigem', 'EmpDestino']));
        $resposta = ivbVendasFila(static function (&$estado) use ($usuarioIvb, $perfilIvb, $parametros, $inicio, $modoVendas): array {
            if ($modoVendas === 'cancelar') {
                return ivbVendasCancelar($estado, (string)($_POST['lote'] ?? ''), $usuarioIvb, $perfilIvb);
            }
            if ($modoVendas === 'retomar') {
                if (($_POST['conferido_sem_gravacao'] ?? null) !== '1') {
                    return [422, ['erro' => 'Confirme a conferência nos dois bancos antes de retomar.']];
                }
                return ivbVendasRetomar($estado, $usuarioIvb, $perfilIvb, $_POST['lote'] ?? null,
                    bin2hex(random_bytes(16)), $parametros);
            }
            $revisao = isset($_POST['lote']) ? ['lote' => $_POST['lote'], 'origem' => $_POST['origem'] ?? null,
                'aceitar_todas' => $_POST['aceitar_todas'] ?? null,
                'vendas_sugestoes' => $_POST['vendas_sugestoes'] ?? null,
                'cm_sugestoes' => $_POST['cm_sugestoes'] ?? '',
                'tipo_sugestao' => $_POST['tipo_sugestao'] ?? '',
                'excluidas' => $_POST['excluidas'] ?? null,
                'produto' => $_POST['produto'] ?? null,
                'substituto' => $_POST['substituto'] ?? null, 'quantidades_auxiliares' => $_POST['quantidades_auxiliares'] ?? []] : [];
            return ivbVendasPedir($estado, $usuarioIvb, $_POST['integrar_vendas_manual'], $inicio,
                $_POST['fim'], $parametros, $revisao, $modoVendas, $_POST['vendas'] ?? [], $_POST['numero_venda'] ?? null);
        }, $empresaId);
        if ($resposta[0] === 202 && $modoVendas === 'previa' && isset($_POST['lote'])) {
            $destinoVendas .= '&revisao_venda=' . rawurlencode($resposta[1]['id']) . '#ivb-venda-revisada';
        }
        $_SESSION['ivb_empresas'][$empresaId]['aviso_vendas'] = $resposta[0] === 202
            ? ($modoVendas === 'retomar' ? 'Retomada solicitada com a seleção e as substituições originais.'
                : ($modoVendas === 'cancelar' ? 'Cancelamento solicitado. Aguardando conferência do agente.' :
                   ($modoVendas === 'gravar' ? 'Integração das vendas selecionadas solicitada.' : 'Consulta de vendas solicitada.')))
            : $resposta[1]['erro'];
    } catch (Throwable $erro) {
        $_SESSION['ivb_empresas'][$empresaId]['aviso_vendas'] = 'Não foi possível solicitar a integração de vendas.';
    }
    header('Location: ' . $destinoVendas, true, 303);
    exit;
}
if ($postIvb && isset($_POST['executar_apenas_cadastros'])) {
    if ($secaoIvb !== 'cadastros' || !isset($secoesIvb['cadastros']) || !ivbCadExecAtivo($empresaId)
        || !hash_equals($_SESSION['ivb_previa_csrf'], (string)($_POST['csrf'] ?? ''))) {
        http_response_code(403); exit;
    }
    try {
        $pedidoCad = $_POST['executar_apenas_cadastros'];
        $ok = is_string($pedidoCad) && ivbCadExecAbrir($pdo_master, $empresaId, $pedidoCad, $usuarioIvb);
        $_SESSION['ivb_empresas'][$empresaId]['aviso_cad'] = $ok ? 'Lote de cadastros solicitado.' : 'Lote já solicitado ou outra execução em andamento.';
    } catch (Throwable $e) {
        $_SESSION['ivb_empresas'][$empresaId]['aviso_cad'] = 'Não foi possível executar. Confira a configuração do IVB.';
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
<section aria-labelledby="executar-cad-titulo">
    <h2 id="executar-cad-titulo" class="h5 mb-3">Integração de cadastros</h2>
    <?php if (ivbCadExecAtivo($empresaId)): ?>
        <form method="post" action="?secao=cadastros" class="mb-3">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($_SESSION['ivb_previa_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <button name="executar_apenas_cadastros" value="<?= bin2hex(random_bytes(16)) ?>" class="btn btn-success">Executar cadastros</button>
        </form>
        <?php require __DIR__ . '/ivb_cadastros_historico_execucao.php'; ?>
    <?php else: ?>
        <button type="button" disabled class="btn btn-success" aria-describedby="execucao-cad-indisponivel">Executar cadastros</button>
        <span id="execucao-cad-indisponivel" class="small text-muted">Execução indisponível neste ambiente.</span>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($secaoIvb === 'vendas'): ?>
<?php if ($empresaId === 1 || ivbProducaoPastaVendas($empresaId) !== false): ?>
    <?php require __DIR__ . '/ivb_vendas_manual_painel.php'; ?>
<?php else: ?>
<?php require __DIR__ . '/ivb_relatorio_homologacao.php'; ?>
<?php require_once __DIR__ . '/ivb_execucao_fila.php'; ?>
<?php if (ivbExecucaoDisponivel($empresaId)): ?>
    <?php require __DIR__ . '/ivb_producao_painel.php'; ?>
    <?php require __DIR__ . '/ivb_execucao_painel.php'; ?>
<?php else: ?>
    <?php require __DIR__ . '/ivb_divergencias_lote.php'; ?>
<?php endif; ?>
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
