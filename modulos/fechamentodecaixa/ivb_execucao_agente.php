<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_previa_fila.php';
require_once __DIR__ . '/ivb_execucao_fila.php';

$empresa = ivbEmpresaDoConector($_GET);
if (!ivbExecucaoDisponivel($empresa)) {
    ivbPreviaResponder(404, ['erro' => 'Servico indisponivel.']);
    exit;
}
$esperado = (string)ivbEmpresaEnv($empresa, 'IVB_EXECUCAO_TOKEN_SHA256');
$token = (string)($_SERVER['HTTP_X_IVB_EXECUCAO_TOKEN'] ?? '');
if (!preg_match('/^[a-f0-9]{64}$/D', $esperado) || strlen($token) < 32
    || !hash_equals($esperado, hash('sha256', $token))) {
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
        $r = ivbExecucaoFila('ivbExecucaoRetirar', $empresa);
    } elseif ($acao === 'concluir' && ($dados = ivbExecucaoLerCorpo()) !== null) {
        $r = ivbExecucaoFila(static function (&$estado) use ($dados): array {
            return ivbExecucaoConcluir($estado, $dados);
        }, $empresa);
    } else {
        $r = [400, ['erro' => 'Requisicao invalida.']];
    }
    ivbPreviaResponder(...$r);
} catch (Throwable $e) {
    error_log('IVB homologacao HTTPS: ' . get_class($e));
    ivbPreviaResponder(503, ['erro' => 'Fila de homologacao indisponivel.']);
}
