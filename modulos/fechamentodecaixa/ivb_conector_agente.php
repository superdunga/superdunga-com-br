<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_conector_prontidao.php';

function ivbConectorResponder(int $status, array $dados): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($dados);
}

$empresa = ivbEmpresaDoConector($_GET);
if (!ivbEmpresaHabilitada($empresa) || !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
    ivbConectorResponder(404, ['erro' => 'Servico indisponivel.']);
    return;
}
try {
    $config = ivbConectorConfiguracao($empresa);
    if ($config === null) {
        ivbConectorResponder(404, ['erro' => 'Servico indisponivel.']);
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        ivbConectorResponder(405, ['erro' => 'Metodo nao permitido.']);
        return;
    }
    [$dir, $principal, $auxiliar] = $config;
    $lado = ivbConectorLado((string)($_SERVER['HTTP_X_IVB_CONECTOR_TOKEN'] ?? ''), $principal, $auxiliar);
    if ($lado === null) {
        ivbConectorResponder(403, ['erro' => 'Acesso negado.']);
        return;
    }
    $corpo = file_get_contents('php://input', false, null, 0, IVB_CONECTOR_RECIBO_LIMITE + 1);
    $dados = is_string($corpo) && strlen($corpo) <= IVB_CONECTOR_RECIBO_LIMITE ? json_decode($corpo, true, 4) : null;
    $estado = is_array($dados) ? ivbConectorRegistrar($dir, $lado, $dados, $empresa) : null;
    if ($estado === null) {
        ivbConectorResponder(400, ['erro' => 'Relatorio invalido.']);
        return;
    }
    unset($estado['identidade'], $estado['caminho_banco']);
    ivbConectorResponder(200, $estado);
} catch (Throwable $e) {
    error_log('IVB prontidao do conector: ' . get_class($e) . ' linha ' . $e->getLine());
    ivbConectorResponder(503, ['erro' => 'Estado indisponivel.']);
}
