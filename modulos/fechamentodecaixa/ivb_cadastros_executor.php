<?php
ini_set('display_errors','0');
require_once __DIR__.'/ivb_cadastros_execucoes.php';
require_once __DIR__.'/ivb_producao_canal.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
$empresa=ivbEmpresaDoConector($_GET);
$conferir = ($_GET['acao'] ?? '') === 'conferir_cadastros';
if (!ivbEmpresaHabilitada($empresa) || (!$conferir && !ivbCadExecAtivo($empresa))
    || !in_array(strtolower($_SERVER['HTTPS']??''),['on','1'],true)) { http_response_code(404); exit; }
$lado=ivbProducaoCanalLado((string)($_SERVER['HTTP_X_IVB_PRODUCAO_TOKEN']??''),[
    'principal'=>ivbEmpresaEnv($empresa,'IVB_PRODUCAO_PRINCIPAL_SHA256'),
    'auxiliar'=>ivbEmpresaEnv($empresa,'IVB_PRODUCAO_AUXILIAR_SHA256')]);
if (!$lado) { http_response_code(403); exit; }
if ($_SERVER['REQUEST_METHOD']!=='POST') { http_response_code(405); exit; }
if ($conferir) {
    echo json_encode(['ok' => true, 'empresa' => $empresa, 'lado' => $lado, 'fila_consultada' => false]);
    exit;
}
try {
    $raw=file_get_contents('php://input',false,null,0,16777217);
    $dados=strlen($raw)<=16777216?json_decode($raw,true):null;
    if (!is_array($dados) || !in_array($_GET['acao']??'',['retirar','confirmar'],true)) { http_response_code(400); exit; }
    if (array_key_exists('envio',$dados) && strlen($raw)>750*1024) { http_response_code(413); exit; }
    require __DIR__.'/../../config/conexao.php';
    $dados['acao']=$_GET['acao'];
    echo json_encode(ivbCadExecPasso($pdo_master,$empresa,$lado,$dados));
} catch (DomainException $e) { http_response_code(409); echo '{"erro":"Conflito na confirmacao"}'; }
catch (InvalidArgumentException $e) { http_response_code(400); echo '{"erro":"Confirmacao invalida"}'; }
catch (Throwable $e) { error_log('IVB cadastros: '.get_class($e)); http_response_code(503); echo '{"erro":"Canal indisponivel"}'; }
