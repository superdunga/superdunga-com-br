<?php

function ivbHomologacaoWebLocal(): bool
{
    return PHP_SAPI === 'cli-server'
        && ($_SERVER['SERVER_ADDR'] ?? $_SERVER['SERVER_NAME'] ?? '') === '127.0.0.1'
        && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1';
}

function ivbHomologacaoWebDisponivel(): bool
{
    return ivbHomologacaoWebLocal()
        && is_file((string)getenv('IVB_HOMOLOGACAO_WEB_CONFIG'))
        && is_file((string)getenv('IVB_HOMOLOGACAO_WEB_PYTHON'));
}

function ivbHomologacaoWebLerJson(string $arquivo, int $limite): ?array
{
    if (!is_readable($arquivo) || !is_file($arquivo)) {
        return null;
    }
    $texto = @file_get_contents($arquivo, false, null, 0, $limite + 1);
    if (!is_string($texto) || strlen($texto) > $limite) {
        return null;
    }
    $dados = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $texto), true, 32);
    return is_array($dados) ? $dados : null;
}

function ivbHomologacaoWebLerDivergencias(): ?array
{
    $arquivo = getenv('IVB_HOMOLOGACAO_WEB_CONFIG');
    if (!ivbHomologacaoWebLocal() || !$arquivo) {
        return null;
    }
    $perfil = ivbHomologacaoWebLerJson($arquivo, 65536);
    if (($perfil['empresa'] ?? null) !== 1 || ($perfil['gravacao_producao'] ?? null) !== false
        || !is_string($perfil['copias'] ?? null)) {
        return null;
    }
    $pasta = realpath($perfil['copias']);
    $temp = realpath(sys_get_temp_dir());
    if ($pasta === false || $temp === false || dirname($pasta) !== $temp
        || strpos(basename($pasta), 'sd-ivb-vendas-') !== 0) {
        return null;
    }
    $relatorio = realpath($pasta . DIRECTORY_SEPARATOR . 'divergencias-web.json');
    if ($relatorio === false || dirname($relatorio) !== $pasta
        || basename($relatorio) !== 'divergencias-web.json') {
        return null;
    }
    $lote = ivbHomologacaoWebLerJson($relatorio, 4 * 1024 * 1024);
    return ($lote['formato'] ?? null) === 'superdunga-ivb-divergencias-v1'
        && ($lote['gravacao_producao'] ?? null) === false ? $lote : null;
}

function ivbHomologacaoWebResponder(): void
{
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    if (!ivbHomologacaoWebDisponivel() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(404);
        echo '{}';
        return;
    }
    $csrf = $_SESSION['ivb_previa_csrf'] ?? '';
    if ($csrf === '' || !hash_equals($csrf, (string)($_SERVER['HTTP_X_IVB_CSRF'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['erro' => 'Sessão inválida. Atualize a página.']);
        return;
    }
    $body = file_get_contents('php://input', false, null, 0, 65537);
    $dados = is_string($body) && strlen($body) <= 65536 ? json_decode($body, true, 12) : null;
    $acao = $dados['acao'] ?? null;
    if ($acao === 'confirmar') {
        $lote = $dados['lote_id'] ?? '';
        if (!is_string($lote) || !preg_match('/^[a-f0-9]{32}$/D', $lote)
            || !hash_equals($_SESSION['ivb_lote_homologacao'] ?? '', $lote)) {
            http_response_code(409);
            echo json_encode(['erro' => 'Gere uma nova prévia antes de confirmar.']);
            return;
        }
        $dados = ['acao' => 'confirmar', 'lote_id' => $lote,
            'relatorio_gerado_em' => $_SESSION['ivb_relatorio_homologacao'] ?? null];
    } elseif ($acao === 'prever' && is_array($dados['selecao'] ?? null)) {
        $_SESSION['ivb_lote_homologacao'] = $_SESSION['ivb_relatorio_homologacao'] = '';
    } else {
        http_response_code(400);
        echo json_encode(['erro' => 'Seleção de homologação inválida.']);
        return;
    }

    $executor = __DIR__ . '/../../docs/integracao_firebird/armazem/integracao_superdunga/ivb_homologacao_web.py';
    $processo = proc_open([(string)getenv('IVB_HOMOLOGACAO_WEB_PYTHON'), '-B', $executor,
        (string)getenv('IVB_HOMOLOGACAO_WEB_CONFIG')], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'],
        2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'a']], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($processo)) {
        http_response_code(503);
        echo json_encode(['erro' => 'Executor local indisponível.']);
        return;
    }
    fwrite($pipes[0], json_encode($dados));
    fclose($pipes[0]);
    $saida = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($processo);
    $resultado = json_decode((string)$saida, true, 24);
    if ($status !== 0 || !is_array($resultado) || !is_array($resultado['vendas'] ?? null)) {
        error_log('IVB homologacao web: ' . ($resultado['erro'] ?? 'executor_indisponivel'));
        http_response_code(409);
        echo json_encode(['erro' => $acao === 'confirmar'
            ? 'Confirmação não concluída. Confira o diagnóstico antes de repetir.'
            : 'Não foi possível gerar a prévia nas cópias de homologação.']);
        return;
    }
    if ($acao === 'prever') {
        $_SESSION['ivb_lote_homologacao'] = $resultado['lote_id'];
        $_SESSION['ivb_relatorio_homologacao'] = $resultado['relatorio_gerado_em'];
    }
    echo json_encode($resultado, JSON_INVALID_UTF8_SUBSTITUTE);
}
