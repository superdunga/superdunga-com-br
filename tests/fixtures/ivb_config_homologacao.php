<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

echo json_encode([
    'formato' => 'superdunga-ivb-config-homologacao-v1',
    'empresa' => 1,
    'gravacao_producao' => false,
    'parametros' => [
        'TipoVenda' => 'VE', 'FiltroReceb' => 'S', 'TiposReceb' => '2,3,12',
        'SometeFinanceiroGerado' => 'S', 'DataInicialVendas' => '2026-11-30',
        'ImportFuncionarios' => 'N', 'ImportCaixaBanco' => 'N', 'ImportTipoMovimetacao' => 'N',
        'IntegraAuto' => 'S', 'TempoVerifica' => '30',
        'ImportNTRevenda' => 'S', 'ImportNTConsumo' => 'S', 'ImportConhTransporte' => 'S',
        'FinancNotaCompra' => 'S', 'VerificarFornecedor' => 'S',
        'DadosClienteNFCE' => 'S', 'ManterNome' => 'S',
        'VerificarEstoque' => 'S', 'SimplesNacional' => 'N',
    ],
]), PHP_EOL;
