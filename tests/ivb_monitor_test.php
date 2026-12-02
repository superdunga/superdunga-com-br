<?php
declare(strict_types=1);
require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_monitor_lib.php';
function conferirMonitor($ok, string $mensagem) {
    if (!$ok) { throw new RuntimeException($mensagem); }
}
putenv('IVB_EMPRESAS_HABILITADAS=1,5');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE ivb_monitor_conexoes (empresa_id INTEGER, lado TEXT, verificador TEXT,
    estado TEXT, recebido_utc TEXT, caminho TEXT, PRIMARY KEY(empresa_id, lado))');
$agora = 1800000000;
$db->sqliteCreateFunction('UTC_TIMESTAMP', function () use (&$agora) { return gmdate('Y-m-d H:i:s', $agora); });
$tokens = [];
$insert = $db->prepare('INSERT INTO ivb_monitor_conexoes (empresa_id,lado,verificador) VALUES(1,?,?)');
foreach (['principal','auxiliar'] as $lado) {
    $tokens[$lado] = bin2hex(random_bytes(32));
    $insert->execute([$lado, hash('sha256', $tokens[$lado])]);
}
$dados = ['estado'=>'ok', 'caminho'=>'C:\\Banco\\ESTOQUE.FDB'];
$estados = function () use ($db, &$agora) { return ivbMonitorEstados($db, 1, $agora); };
conferirMonitor($estados()['auxiliar']['estado'] === 'aguardando', 'Ainda nao houve sinal.');
conferirMonitor(!ivbMonitorRegistrar($db, 1, 'auxiliar', $tokens['principal'], $dados), 'Token cruzou lados.');
conferirMonitor(!ivbMonitorRegistrar($db, 5, 'principal', $tokens['principal'], $dados), 'Token cruzou empresas.');
conferirMonitor(!ivbMonitorRegistrar($db, 1, 'principal', $tokens['principal'], ['estado'=>'ok']), 'OK sem caminho.');
foreach ($tokens as $lado => $token) {
    conferirMonitor(ivbMonitorRegistrar($db, 1, $lado, $token, $dados), 'Recebimento.');
    conferirMonitor($estados()[$lado]['estado'] === 'ok', 'Estado nao conferiu.');
}
$agora += 600;
conferirMonitor($estados()['principal']['estado'] === 'ok', 'Sinal expirou antes da tolerancia.');
$agora++;
conferirMonitor($estados()['principal']['estado'] === 'sem_comunicacao', 'Sinal antigo marcado como ativo.');
conferirMonitor(ivbMonitorRegistrar($db, 1, 'auxiliar', $tokens['auxiliar'], ['estado'=>'falha']), 'Falha nao aceita.');
$a = $estados()['auxiliar'];
conferirMonitor($a['estado'] === 'falha' && $a['caminho'] === $dados['caminho'], 'Falha perdeu ultimo caminho.');
conferirMonitor($estados()['principal']['estado'] === 'sem_comunicacao', 'Falha alterou outro lado.');
conferirMonitor(ivbMonitorEstados($db, 5, $agora)['principal']['estado'] === 'nao_configurado', 'Empresa sem monitor.');
conferirMonitor(ivbMonitorRegistrar($db, 1, 'auxiliar', $tokens['auxiliar'], $dados)
    && $estados()['auxiliar']['estado'] === 'ok', 'Recuperacao da leitura.');
echo "OK: recebimento, isolamento, falha, ausencia de sinal e recuperacao (SQLite em memoria).\n";
