<?php
require '../../config/auth.php';
require '../../config/conexao.php';
require_once __DIR__ . '/comprovantes_lib.php';

$empresa = (int)($_SESSION['empresa_id'] ?? 0);
$chave = $_GET['file'] ?? null;
$caminho = tesComprovanteDaEmpresa($pdo_master, $empresa, $chave);
if (!$caminho || !is_readable($caminho)) {
    http_response_code(404);
    exit('Comprovante nao encontrado.');
}

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: sandbox; default-src 'none'");
header('Content-Type: ' . tesComprovanteTipos()[strtolower(pathinfo($caminho, PATHINFO_EXTENSION))]);
header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($caminho)));
header('Content-Length: ' . filesize($caminho));
readfile($caminho);
