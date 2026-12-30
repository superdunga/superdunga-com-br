<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$raiz = getenv('SUPERDUNGA_RAIZ') ?: dirname(__DIR__);
require $raiz.'/config/conexao.php';
require_once $raiz.'/config/quitacao_agenda.php';
try {
    if (($argv[1] ?? '')==='--previa') {
        $inicio=microtime(true);
        $resumo=quitacaoPrevia($pdo_master);
        $resumo['ms']=(int)round((microtime(true)-$inicio)*1000);
        echo json_encode($resumo).PHP_EOL;
        exit;
    }
    if ($argc!==1) throw new InvalidArgumentException('Opção inválida');
    if (!quitacaoAgendaInstalada($pdo_master)) throw new RuntimeException('Instalação pendente',1);
    echo quitacaoAgendaExecutar($pdo_master).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR,'Falha na preparação de recebíveis: '.$e->getCode().PHP_EOL);
    exit(1);
}
