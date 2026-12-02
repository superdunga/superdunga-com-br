<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_configuracao.php';
$definicao = require __DIR__ . '/../modulos/fechamentodecaixa/ivb_parametros_armazem.php';

// Suppress connection diagnostics, which may contain deployment details.
ob_start(static function (string $saida): string { return ''; });
try {
    require __DIR__ . '/../config/conexao.php';
    $config = ivbConfigHomologacao($definicao['ivb'], ivbConfigCarregar($pdo_master, 1));
} catch (DomainException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, 'Não foi possível carregar os parâmetros do IVB.' . PHP_EOL);
    exit(1);
} finally {
    ob_end_clean();
}
echo json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
