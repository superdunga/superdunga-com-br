<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__ . '/ivb_monitor_lib.php';
header('Cache-Control: no-store');
header('Content-Type: application/json; charset=utf-8');
$metodo = $_SERVER['REQUEST_METHOD'] ?? '';
try {
    if ($metodo === 'GET') {
        require_once __DIR__ . '/../../config/auth.php';
        require_once __DIR__ . '/../../config/conexao.php';
        require_once __DIR__ . '/../../config/modulos.php';
        $empresa = (int)($_SESSION['empresa_id'] ?? 0);
        if (($_SESSION['nivel'] ?? '') !== 'MASTER' || empty($_SESSION['usuario_id'])
            || ($_GET['empresa'] ?? '') !== (string)$empresa || !ivbMonitorEmpresa($empresa)
            || !moduloPermitido($pdo_master, $empresa, 'fechamento_ivb_configuracao', 'MASTER')) {
            http_response_code(403);
            exit;
        }
        session_write_close();
        echo json_encode(ivbMonitorEstados($pdo_master, $empresa, time()));
        exit;
    }
    if ($metodo !== 'POST') { http_response_code(405); exit; }
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on','1'], true)) { http_response_code(404); exit; }
    $id = $_GET['empresa'] ?? null;
    $lado = $_GET['lado'] ?? null;
    $token = $_SERVER['HTTP_X_IVB_MONITOR'] ?? '';
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,8}$/D', $id) || !ivbMonitorEmpresa((int)$id)
        || !in_array($lado, ['principal','auxiliar'], true) || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
        http_response_code(403); exit;
    }
    $raw = file_get_contents('php://input', false, null, 0, 4097);
    $dados = is_string($raw) && strlen($raw) <= 4096 ? json_decode($raw, true, 4) : null;
    if (!ivbMonitorInforme($dados)) { http_response_code(400); exit; }
    require_once __DIR__ . '/../../config/conexao.php';
    http_response_code(ivbMonitorRegistrar($pdo_master, (int)$id, $lado, $token, $dados) ? 204 : 403);
} catch (Throwable $e) {
    error_log('IVB monitor indisponivel: ' . get_class($e));
    http_response_code(503);
}
