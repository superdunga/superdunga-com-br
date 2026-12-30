<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function appBaseUrl(): string
{
    $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
    $modulosPos = strpos($scriptDir, '/modulos');
    $base = $modulosPos !== false ? substr($scriptDir, 0, $modulosPos) : $scriptDir;
    return rtrim($base, '/');
}

if (!isset($_SESSION['usuario_id'])) {
    $base = appBaseUrl();
    // Diagnostico temporario do 302 do IVB; nunca registrar a query ou os argumentos.
    $rotaIvb = '/modulos/fechamentodecaixa/ivb_cadastros_executor.php';
    $caminhoIvb = explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0];
    $redirectIvb = explode('?', $_SERVER['REDIRECT_URL'] ?? '', 2)[0];
    if ($caminhoIvb === $rotaIvb || $redirectIvb === $rotaIvb) {
        $logIvb = '/home/etelema/diag_auth302.log';
        if (!is_file($logIvb) || @filesize($logIvb) < 524288) {
            $chamadaIvb = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
            $statusIvb = $_SERVER['REDIRECT_STATUS'] ?? '';
            $linhaIvb = json_encode([
                'utc' => gmdate('Y-m-d\TH:i:s\Z'),
                'script' => $_SERVER['SCRIPT_FILENAME'] ?? null,
                'main' => get_included_files()[0] ?? null,
                'chamador_auth' => $chamadaIvb['file'] ?? null,
                'linha_chamador' => $chamadaIvb['line'] ?? null,
                'path' => substr($caminhoIvb, 0, 512),
                'redirect_url' => substr($redirectIvb, 0, 512),
                'redirect_status' => preg_match('/^[0-9]{3}$/D', $statusIvb) ? $statusIvb : null,
            ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($linhaIvb !== false) {
                @error_log($linhaIvb . "\n", 3, $logIvb);
            }
        }
    }
    header("Location: " . ($base ?: '') . "/login.php");
    exit;
}

function protegerReenvioFormulario(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }

    $token = trim((string)($_POST['_sd_submit_token'] ?? ''));
    if ($token === '' || !preg_match('/^[a-zA-Z0-9-]{20,80}$/', $token)) {
        return;
    }

    $agora = time();
    $tokensUsados = is_array($_SESSION['_sd_submit_tokens'] ?? null)
        ? $_SESSION['_sd_submit_tokens']
        : [];

    foreach ($tokensUsados as $tokenUsado => $momento) {
        if (($agora - (int)$momento) > 1800) {
            unset($tokensUsados[$tokenUsado]);
        }
    }

    if (isset($tokensUsados[$token])) {
        $_SESSION['_sd_submit_tokens'] = $tokensUsados;
        http_response_code(409);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>Envio duplicado</title></head><body style="font-family:Arial,sans-serif;padding:24px">'
            . '<h1 style="font-size:20px">Envio duplicado bloqueado</h1>'
            . '<p>Esta operacao ja foi enviada. Volte para a tela anterior e confira o resultado antes de tentar novamente.</p>'
            . '<button type="button" onclick="history.back()">Voltar</button></body></html>';
        exit;
    }

    $tokensUsados[$token] = $agora;
    $_SESSION['_sd_submit_tokens'] = $tokensUsados;
}

protegerReenvioFormulario();

function caminhoAppAtual(): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $base = appBaseUrl();

    if ($base !== '' && strpos($script, $base . '/') === 0) {
        $script = substr($script, strlen($base) + 1);
    } else {
        $script = ltrim($script, '/');
    }

    return trim($script, '/');
}

function renderizarAcessoNegadoModulo(string $mensagem = 'Seu usuario nao possui permissao para acessar esta rotina.'): void
{
    global $pdo_master;

    http_response_code(403);

    $base = appBaseUrl();
    $painelUrl = ($base ?: '') . '/index.php';

    if (!isset($pdo_master)) {
        require_once __DIR__ . '/conexao.php';
    }

    require __DIR__ . '/../layout/header.php';
    ?>
    <div class="card shadow-sm">
        <div class="card-body text-center py-5">
            <h1 class="h4 fw-bold mb-2">Acesso negado</h1>
            <p class="text-muted mb-4"><?= htmlspecialchars($mensagem) ?></p>
            <a href="<?= htmlspecialchars($painelUrl) ?>" class="btn btn-primary">Voltar ao painel</a>
        </div>
    </div>
    <?php
    require __DIR__ . '/../layout/footer.php';
    exit;
}

function validarPermissaoModuloAtual(): void
{
    global $pdo_master;

    $caminho = caminhoAppAtual();
    if ($caminho === '' || in_array($caminho, ['index.php', 'logout.php'], true)) {
        return;
    }

    if (!isset($pdo_master)) {
        require_once __DIR__ . '/conexao.php';
    }
    require_once __DIR__ . '/modulos.php';
    garantirTabelasModulos($pdo_master);

    $pdo = $pdo_master;
    $empresaId = (int)($_SESSION['empresa_id'] ?? 0);
    $perfil = $_SESSION['nivel'] ?? '';

    $menusPorGrupo = [
        'modulos/tesouraria/menu_tesouraria.php' => 'Tesouraria',
        'modulos/fechamentodecaixa/menu_fechamento.php' => 'Fechamento',
        'modulos/auditoria/menu_auditoria.php' => 'Auditoria',
        'modulos/financeiro/menu_financeiro.php' => 'Financeiro',
        'modulos/estoque/menu_estoque.php' => 'Estoque',
        'modulos/gestao/menu_gestao.php' => 'Gestao',
        'modulos/rotinas_operacionais/menu_rotinas_operacionais.php' => 'Rotinas Operacionais',
        'modulos/colaboradores/menu_colaboradores.php' => 'Colaboradores',
        'modulos/unimed/menu_unimed.php' => 'Unimed',
        'modulos/energia/menu_energia.php' => 'Energia',
        'modulos/desconto_cheques/menu_desconto_cheques.php' => 'Desconto de Cheques',
    ];

    if (isset($menusPorGrupo[$caminho])) {
        if (!grupoPermitido($pdo, $empresaId, $menusPorGrupo[$caminho], $perfil)) {
            renderizarAcessoNegadoModulo();
        }
        return;
    }

    if ($caminho === 'modulos/tesouraria/menu_movimentacao.php') {
        $modulosMovimentacao = [
            'tesouraria_movimentacao',
            'tesouraria_movimentacao_abertura',
            'tesouraria_movimentacao_fechamento',
            'tesouraria_movimentacao_completa',
        ];

        foreach ($modulosMovimentacao as $codigoMovimentacaoMenu) {
            if (moduloPermitido($pdo, $empresaId, $codigoMovimentacaoMenu, $perfil)) {
                return;
            }
        }

        renderizarAcessoNegadoModulo();
    }

    if ($caminho === 'modulos/tesouraria/movimentar.php') {
        $fluxoMovimentacao = $_GET['fluxo'] ?? '';

        if (!empty($_GET['id'])) {
            $codigoMovimentacao = 'tesouraria_movimentacao_completa';
        } elseif ($fluxoMovimentacao === 'abertura') {
            $codigoMovimentacao = 'tesouraria_movimentacao_abertura';
        } elseif ($fluxoMovimentacao === 'fechamento') {
            $codigoMovimentacao = 'tesouraria_movimentacao_fechamento';
        } else {
            $codigoMovimentacao = 'tesouraria_movimentacao_completa';
        }

        if (!moduloPermitido($pdo, $empresaId, $codigoMovimentacao, $perfil)) {
            renderizarAcessoNegadoModulo();
        }
        return;
    }

    $aliases = [
        'modulos/tesouraria/download.php' => 'tesouraria_extrato',
        'modulos/tesouraria/editar_movimentacao.php' => 'tesouraria_extrato',
        'modulos/tesouraria/inventario_resultado.php' => 'tesouraria_inventario',
        'modulos/tesouraria/estoque_minimo.php' => 'tesouraria_inventario',
        'modulos/fechamentodecaixa/importar_recebimentos.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/sincronizar_cielo_comercial.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/sincronizar_cielo_outros.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/sincronizar_alelo_comercial.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/importar_bb_pix.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/importar_pluxee_comercial.php' => 'fechamento_pluxee_comercial',
        'modulos/fechamentodecaixa/importar_vr_comercial.php' => 'fechamento_vr_comercial',
        'modulos/fechamentodecaixa/importar_ticket_comercial.php' => 'fechamento_ticket_comercial',
        'modulos/fechamentodecaixa/extrato_caixa.php' => 'fechamento_caixa',
        'modulos/fechamentodecaixa/detalhar_fechamento.php' => 'fechamento_caixa',
        'modulos/fechamentodecaixa/validar_cm.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/conciliar_recebimentos.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/conciliar_manual.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/conciliar_exec.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/conciliar_auto.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/desvincular_recebimentos.php' => 'fechamento_importar_recebimentos',
        'modulos/fechamentodecaixa/diagnostico_divergencia.php' => 'fechamento_resumo_prazo',
        'modulos/fechamentodecaixa/conciliacao_dinheiro_divergentes.php' => 'fechamento_dinheiro',
        'modulos/financeiro/contas_receber.php' => 'financeiro',
        'modulos/financeiro/contas_receber_clientes.php' => 'financeiro_contas_receber',
        'modulos/financeiro/clientes_fechamento_mensal.php' => 'financeiro_clientes_fechamento_mensal',
        'modulos/financeiro/clientes_cobranca_automatica.php' => 'financeiro_clientes_cobranca_automatica',
        'modulos/financeiro/contas_pagar.php' => 'financeiro',
        'modulos/financeiro/contas.php' => 'financeiro',
        'modulos/financeiro/acerto_pdf.php' => 'financeiro',
        'modulos/financeiro/conciliacao_extratos.php' => 'financeiro_conciliacao_extratos',
        'modulos/estoque/posicao_estoque.php' => 'estoque_posicao',
        'modulos/rotinas_operacionais/recebimento_mercadorias.php' => 'recebimento_mercadorias',
        'modulos/rotinas_operacionais/lista_recebimentos.php' => 'recebimento_mercadorias',
        'modulos/colaboradores/cadastro.php' => 'colaboradores_cadastro',
        'modulos/colaboradores/folha_pagamento.php' => 'colaboradores_folha_pagamento',
        'modulos/desconto_cheques/ler_documento.php' => 'desconto_cheques_operacoes',
        'modulos/desconto_cheques/consultar_emissor.php' => 'desconto_cheques_operacoes',
        'modulos/energia/abrir_pdf.php' => 'energia_contas',
    ];

    $codigoModulo = $aliases[$caminho] ?? null;

    if ($codigoModulo === null) {
        $stmtModulo = $pdo->prepare("
            SELECT codigo
            FROM sistema_modulos
            WHERE url = ?
              AND ativo = 'S'
            LIMIT 1
        ");
        $stmtModulo->execute([$caminho]);
        $codigoModulo = $stmtModulo->fetchColumn() ?: null;
    }

    if ($codigoModulo === null) {
        return;
    }

    if (!moduloPermitido($pdo, $empresaId, $codigoModulo, $perfil)) {
        renderizarAcessoNegadoModulo();
    }
}

validarPermissaoModuloAtual();

/* Hierarquia oficial do sistema */
function hierarquia() {
    return [
        'CONSULTA'   => 1,
        'OPERADOR'   => 2,
        'CONFERENTE' => 2,
        'SUPERVISOR' => 3,
        'GERENTE'    => 4,
        'ADMIN'      => 5,
        'MASTER'     => 6
    ];
}

/* Exige nível mínimo para acessar a página */
function exigirNivel($nivelPermitido) {

    $hierarquia = hierarquia();

    if (
        !isset($_SESSION['nivel']) ||
        !isset($hierarquia[$_SESSION['nivel']]) ||
        !isset($hierarquia[$nivelPermitido]) ||
        $hierarquia[$_SESSION['nivel']] < $hierarquia[$nivelPermitido]
    ) {
        die("Acesso negado.");
    }
}

/* Apenas verifica se possui nível mínimo (não mata a página) */
function temNivel($nivelMinimo) {

    $hierarquia = hierarquia();

    if (
        !isset($_SESSION['nivel']) ||
        !isset($hierarquia[$_SESSION['nivel']]) ||
        !isset($hierarquia[$nivelMinimo])
    ) {
        return false;
    }

    return $hierarquia[$_SESSION['nivel']] >= $hierarquia[$nivelMinimo];
}

/* Impede criação de usuário com nível superior ao seu */
function podeCriarNivel($nivelCriado) {

    $hierarquia = hierarquia();

    if (
        !isset($_SESSION['nivel']) ||
        !isset($hierarquia[$_SESSION['nivel']]) ||
        !isset($hierarquia[$nivelCriado])
    ) {
        return false;
    }

    return $hierarquia[$_SESSION['nivel']] > $hierarquia[$nivelCriado];
}
