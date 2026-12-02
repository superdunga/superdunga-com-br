<?php
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_producao_canal.php';

function ivbProducaoResponder(int $codigo, array $corpo): void
{
    http_response_code($codigo);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($corpo);
}

$empresa = ivbEmpresaDoConector($_GET);
if (ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_CANAL') !== 'S' || !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
    ivbProducaoResponder(404, ['erro' => 'Canal desabilitado.']);
    return;
}
$lado = ivbProducaoCanalLado((string)($_SERVER['HTTP_X_IVB_PRODUCAO_TOKEN'] ?? ''), [
    'principal' => ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_PRINCIPAL_SHA256'),
    'auxiliar' => ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_AUXILIAR_SHA256'),
]);
if ($lado === null) {
    ivbProducaoResponder(403, ['erro' => 'Acesso negado.']);
    return;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    ivbProducaoResponder(405, ['erro' => 'Metodo nao permitido.']);
    return;
}
try {
    $acao = $_GET['acao'] ?? '';
    if ($acao === 'retirar') {
        $resposta = ivbProducaoCanalTransacao(static function (&$estado) use ($lado) {
            return ivbProducaoCanalRetirar($estado, $lado);
        }, $empresa);
    } elseif ($acao === 'confirmar') {
        $raw = file_get_contents('php://input', false, null, 0, IVB_PRODUCAO_CANAL_LIMITE + 1);
        $recibo = is_string($raw) && strlen($raw) <= IVB_PRODUCAO_CANAL_LIMITE ? json_decode($raw, true) : null;
        $resposta = is_array($recibo) ? ivbProducaoCanalTransacao(static function (&$estado) use ($lado, $recibo) {
            return ivbProducaoCanalConfirmar($estado, $lado, $recibo);
        }, $empresa) : [400, ['erro' => 'Comprovante invalido.']];
    } else {
        $resposta = [400, ['erro' => 'Acao invalida.']];
    }
    ivbProducaoResponder(...$resposta);
} catch (Throwable $e) {
    error_log('IVB producao canal: ' . get_class($e));
    ivbProducaoResponder(503, ['erro' => 'Canal indisponivel.']);
}
