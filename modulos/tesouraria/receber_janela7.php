<?php
// Endpoint separado: uma hospedagem antiga nunca recebe uma foto parcial como integral.
header('Content-Type: application/json');
function negarJanela7($status) {
    http_response_code($status);
    echo json_encode(['erro' => 'Janela de sete dias recusada']);
    exit;
}
$raw = file_get_contents('php://input');
$req = json_decode($raw, true);
$destino = $req['empresa'] ?? null;
if (!in_array($destino, [1,4,5], true)) negarJanela7(409);
$public = $destino === 1
    ? (getenv('SD_J7_PUBLIC') ?: @file_get_contents(__DIR__.'/janela7-publica.pem'))
    : (getenv('SD_J7_EMPORIO_PUBLIC') ?: @file_get_contents(__DIR__.'/janela7-emporio-publica.pem'));
if (!$public || !function_exists('openssl_verify')) negarJanela7(503);
$signature = base64_decode($_SERVER['HTTP_X_SD_J7'] ?? '', true);
if (!$signature) negarJanela7(401);
if (openssl_verify($raw, $signature, $public, OPENSSL_ALGO_SHA256) !== 1) negarJanela7(403);
$origem = $destino === 5 ? 6 : 1;
$manifest = json_decode(file_get_contents(__DIR__.'/janela7.json'), true);
// Durante a instalacao, aceitar o mapa anterior apenas para as tabelas dele.
if (isset($manifest['cr003']) && ($req['mapa'] ?? '') !== hash('sha256', json_encode($manifest))) {
    unset($manifest['cr003']);
}
$today = new DateTimeImmutable('today', new DateTimeZone('-03:00'));
$start = $today->modify('-6 days')->format('Y-m-d');
$end = $today->modify('+1 day')->format('Y-m-d');
if (($req['origem'] ?? ($destino === 1 ? 1 : null)) !== $origem ||
    abs(time() - (int)($req['ts'] ?? 0)) > 90 ||
    ($req['inicio'] ?? '') !== $start || ($req['fim'] ?? '') !== $end ||
    ($req['mapa'] ?? '') !== hash('sha256', json_encode($manifest))) {
    negarJanela7(409);
}
if (($req['acao'] ?? '') === 'validar') {
    echo json_encode(['status'=>'ok','inicio'=>$start,'fim'=>$end]);
    exit;
}
$name = $req['tabela'] ?? '';
if (!isset($manifest[$name])) negarJanela7(422);
$rules = $manifest[$name];
$leitura = (int)($req['leitura'] ?? 0);
if ($leitura < time()-300 || $leitura > time()+30) negarJanela7(409);
$keys = $rules[1];
$rows = $req['dados'] ?? null;
if (!is_array($rows) || count($rows) !== ($req['total'] ?? null)) negarJanela7(422);
// A rota antiga deve rejeitar o envelope caso os arquivos publicados estejam desencontrados.
$_GET = ['empresa'=>$destino, 'tabela'=>'janela7'];
define('J7_TABELA', $name);
if ($req['acao'] === 'dados') {
    if (!$rows) negarJanela7(422);
    foreach ($rows as $row) {
        if (($row['EMPRESA'] ?? null) !== $destino) negarJanela7(422);
    }
    define('J7_DADOS', $rows);
    require __DIR__.'/receber_firebird.php';
    exit;
}
if ($req['acao'] !== 'ativos' || !$keys) negarJanela7(422);
$seen = [];
$ids7 = [];
foreach ($rows as $values) {
    if (!is_array($values) || count($values) !== count($keys)) negarJanela7(422);
    foreach ($values as $v) {
        if (!is_int($v) && (!is_string($v) || trim($v)==='')) negarJanela7(422);
    }
    $key = implode("\x1F", $values);
    if (isset($seen[$key])) negarJanela7(422);
    $seen[$key] = true;
    $item = array_combine($keys, $values);
    if (($item['EMPRESA'] ?? $destino) !== $destino) negarJanela7(422);
    $ids7[] = $name === 'bnc001' ? $item['MOVCONTADOR'] : $item;
}
// Only fixed manifest identifiers and server-generated calendar boundaries enter SQL.
$range = function ($col) use ($start,$end) {
    return "($col >= '$start' AND $col < '$end')";
};
$parts = [];
foreach ($rules[0] as $field) $parts[] = $range("m.$field");
if (isset($rules[2])) {
    list($parent,$pk,$fk,$date) = $rules[2];
    $parts[] = "EXISTS (SELECT 1 FROM armazem_$parent p WHERE p.EMPRESA=m.EMPRESA
        AND p.$pk=m.$fk AND ".$range("p.$date").")";
}
$scope7 = ' AND ('.implode(' OR ', $parts).')';
if ($name === 'est008') $scope7 .= ' AND m.ITEMVENDACONTADOR >= '.($origem === 1 ? 55908 : 1);
define('J7_ESCOPO', $scope7);
// Nunca declarar ausente uma linha vista por outra rotina durante a leitura.
$cut = gmdate('Y-m-d H:i:s', $leitura - 10800 - 30);
$guard = " AND (m.ultima_presenca_firebird IS NULL OR m.ultima_presenca_firebird < FROM_UNIXTIME(".($leitura-30)."))";
if (in_array('REGSTAMP', $rules[0], true)) {
    $guard .= " AND (m.REGSTAMP IS NULL OR m.REGSTAMP < '$cut')";
}
define('J7_AUSENCIA', $guard);
define('J7_DADOS', $ids7);
if (!$ids7) {
    // Never infer mass deletion from an empty response.
    echo json_encode(['status'=>'vazio','processados'=>0]);
    exit;
}
if ($name === 'bnc001') {
    require __DIR__.'/receber_ids_bnc001.php';
    exit;
}
if ($name === 'est008') {
    $_GET['sync_id'] = 'j7_'.bin2hex(random_bytes(16));
    $_GET['finalizar'] = '1';
    $_GET['aplicar'] = '1';
    $_GET['total_esperado'] = count($ids7);
}
require __DIR__.'/receber_firebird.php';
