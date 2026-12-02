<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_previa_fila.php';

$empresa = ivbEmpresaDoConector($_GET);
if (!ivbEmpresaHabilitada($empresa) || ($empresa !== 1 && !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true))) {
    ivbPreviaResponder(404, ['erro' => 'Servico indisponivel.']);
    exit;
}
$esperado = (string)ivbEmpresaEnv($empresa, 'IVB_PREVIA_TOKEN_SHA256');
if ($esperado === '') {
    try {
        $caminho = ivbPreviaDiretorio($empresa) . '/token.sha256';
        if (is_file($caminho) && !is_link($caminho) && is_readable($caminho)) {
            $esperado = trim((string)file_get_contents($caminho, false, null, 0, 80));
        }
    } catch (RuntimeException $e) {
        // Missing private configuration leaves the agent endpoint closed.
    }
}
$token = (string)($_SERVER['HTTP_X_IVB_TOKEN'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/D', $esperado) || $token === '' ||
    !hash_equals($esperado, hash('sha256', $token))) {
    ivbPreviaResponder(403, ['erro' => 'Acesso negado.']);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ivbPreviaResponder(405, ['erro' => 'Metodo nao permitido.']);
    exit;
}
try {
    $acao = $_GET['acao'] ?? '';
    if ($acao === 'retirar') {
        $resposta = ivbPreviaFila(static function (&$estado, $agora, &$alterar): array {
            return ivbPreviaRetirar($estado, $alterar, ($_SERVER['HTTP_X_IVB_PREVIA_PROTOCOLO'] ?? '') === '2');
        }, $empresa);
    } elseif ($acao === 'concluir') {
        $raw = file_get_contents('php://input', false, null, 0, IVB_PREVIA_MAX_BYTES + 1);
        if ($raw === false || strlen($raw) > IVB_PREVIA_MAX_BYTES) {
            ivbPreviaResponder(413, ['erro' => 'Resposta de previa excede o limite.']);
            exit;
        }
        $corpo = json_decode($raw, true, 32);
        if (!is_array($corpo) || !is_string($corpo['id'] ?? null) || !array_key_exists('previa', $corpo)) {
            ivbPreviaResponder(400, ['erro' => 'Resposta de previa invalida.']);
            exit;
        }
        $resposta = ivbPreviaFila(static function (&$estado, $agora, &$alterar) use ($corpo): array {
            return ivbPreviaConcluir($estado, $agora, $alterar, $corpo);
        }, $empresa);
    } else {
        $resposta = [400, ['erro' => 'Acao invalida.']];
    }
    ivbPreviaResponder(...$resposta);
} catch (Throwable $e) {
    error_log('IVB: falha na fila do agente: ' . get_class($e));
    ivbPreviaResponder(503, ['erro' => 'Fila da previa indisponivel.']);
}
