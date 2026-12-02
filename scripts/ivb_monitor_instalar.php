<?php
// Local CLI only. A verifier can provision a slot, but cannot authenticate an agent.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_monitor_lib.php';
$schema = $argc === 2 && $argv[1] === '--schema';
if (!$schema && ($argc !== 4 || !preg_match('/^[1-9][0-9]{0,8}$/D', $argv[1])
    || !ivbMonitorEmpresa((int)$argv[1]) || !in_array($argv[2], ['principal','auxiliar'], true)
    || !preg_match('/^[a-f0-9]{64}$/D', $argv[3]))) {
    fwrite(STDERR, "Uso: --schema ou EMPRESA principal|auxiliar SHA256\n"); exit(1);
}
require __DIR__ . '/../config/conexao.php';
$pdo_master->exec("CREATE TABLE IF NOT EXISTS ivb_monitor_conexoes (
    empresa_id INT NOT NULL, lado VARCHAR(8) NOT NULL, verificador CHAR(64) NOT NULL,
    estado VARCHAR(5) NULL, caminho VARCHAR(512) NULL, recebido_utc DATETIME NULL,
    PRIMARY KEY (empresa_id,lado), UNIQUE KEY uniq_ivb_monitor_verificador (verificador)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
if (!$schema) {
    $q=$pdo_master->prepare('SELECT verificador FROM ivb_monitor_conexoes WHERE empresa_id=? AND lado=?');
    $q->execute([(int)$argv[1],$argv[2]]);
    $existente=$q->fetchColumn();
    if ($existente === false) {
        $q=$pdo_master->prepare('INSERT INTO ivb_monitor_conexoes (empresa_id,lado,verificador) VALUES (?,?,?)');
        $q->execute([(int)$argv[1],$argv[2],$argv[3]]);
    } elseif (!hash_equals($existente, $argv[3])) {
        fwrite(STDERR, "Ja provisionado para outro monitor; nenhuma credencial foi substituida.\n"); exit(1);
    }
}
echo "Monitor preparado no SuperDunga.\n";
