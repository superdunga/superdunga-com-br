<?php
// Endpoint separado: uma hospedagem antiga nunca recebe uma foto parcial como integral.
header('Content-Type: application/json');
function negarJanela7($status) {
    http_response_code($status);
    echo json_encode(['erro' => 'Janela de sete dias recusada']);
    exit;
}
$secret = trim((string)getenv('SD_ARMAZEM_J7'));
if ($secret === '') {
    $parent = dirname(__DIR__, 3);
    $home = basename($parent) === 'public_html' ? dirname($parent) : $parent;
    $file = $home.'/.superdunga/secrets/armazem-janela7.key';
    $root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ($root && realpath($file) === $file && strpos($file, $root.'/') !== 0 && is_readable($file)) {
        $secret = trim((string)file_get_contents($file));
    }
}
$raw = file_get_contents('php://input');
if (!preg_match('/^[a-f0-9]{64}$/D', $secret)) negarJanela7(503);
if (empty($_SERVER['HTTP_X_SD_J7'])) negarJanela7(401);
if (!hash_equals(hash_hmac('sha256', $raw, $secret), $_SERVER['HTTP_X_SD_J7'])) {
    negarJanela7(403);
}
$req = json_decode($raw, true);
$manifest = json_decode(file_get_contents(__DIR__.'/janela7.json'), true);
$today = new DateTimeImmutable('today', new DateTimeZone('-03:00'));
$start = $today->modify('-6 days')->format('Y-m-d');
$end = $today->modify('+1 day')->format('Y-m-d');
if (!is_array($req) || ($req['empresa'] ?? null) !== 1 ||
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
$_GET = ['empresa'=>1, 'tabela'=>'janela7'];
define('J7_TABELA', $name);
if ($req['acao'] === 'dados') {
    if (!$rows) negarJanela7(422);
    foreach ($rows as $row) {
        if (($row['EMPRESA'] ?? null) !== 1) negarJanela7(422);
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
    if (($item['EMPRESA'] ?? 1) !== 1) negarJanela7(422);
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
if ($name === 'est008') $scope7 .= ' AND m.ITEMVENDACONTADOR >= 55908';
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
