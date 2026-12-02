<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_conector_prontidao.php';
require_once __DIR__ . '/ivb_cadastros_https.php';

function ivbCadastrosResponder(int $codigo, array $dados): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($dados);
}

$empresa = ivbEmpresaDoConector($_GET);
if (!ivbEmpresaHabilitada($empresa) || !ivbCadastrosHabilitado($empresa)) {
    ivbCadastrosResponder(404, ['erro' => 'Servico indisponivel.']);
    return;
}
try {
    $config = ivbCadastrosConfiguracao($empresa);
    if ($config === null) {
        ivbCadastrosResponder(404, ['erro' => 'Servico indisponivel.']);
        return;
    }
    [$dir, $principal, $auxiliar] = $config;
    $lado = ivbConectorLado((string)($_SERVER['HTTP_X_IVB_CONECTOR_TOKEN'] ?? ''), $principal, $auxiliar);
    if ($lado === null) {
        ivbCadastrosResponder(403, ['erro' => 'Acesso negado.']);
        return;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        ivbCadastrosResponder(405, ['erro' => 'Metodo nao permitido.']);
        return;
    }
    if (($_GET['acao'] ?? null) === 'manifesto') {
        ivbCadastrosResponder(...ivbCadastrosFila($dir, static function ($estado) use ($lado, $empresa) {
            return ivbCadastrosManifesto($estado, $lado, $empresa);
        }, $empresa));
        return;
    }
    if (($_GET['acao'] ?? null) === 'entregar') {
        $raw = file_get_contents('php://input', false, null, 0, IVB_CADASTROS_LIMITE + 1);
        $dados = is_string($raw) && strlen($raw) <= IVB_CADASTROS_LIMITE ? json_decode($raw, true, 8) : null;
        if (is_array($dados)) {
            ivbCadastrosResponder(...ivbCadastrosFila($dir, static function (&$estado) use ($lado, $dados) {
                return ivbCadastrosAceitar($estado, $lado, $dados);
            }, $empresa));
            return;
        }
    }
    ivbCadastrosResponder(400, ['erro' => 'Pedido invalido.']);
} catch (Throwable $e) {
    error_log('IVB cadastros HTTPS: ' . get_class($e));
    ivbCadastrosResponder(503, ['erro' => 'Previa indisponivel.']);
}
