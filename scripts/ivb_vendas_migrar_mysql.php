<?php
// Executar na hospedagem com os consumidores antigos parados, antes de liberar o painel novo.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../modulos/fechamentodecaixa/ivb_vendas_fila.php';
require_once __DIR__.'/../config/conexao.php';
$empresa = filter_var($argv[1] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
if (!$empresa || !ivbEmpresaHabilitada($empresa)) { throw new RuntimeException('Informe uma empresa IVB habilitada.'); }
$pdo_master->exec('CREATE TABLE IF NOT EXISTS ivb_vendas_fila (
 empresa INT NOT NULL PRIMARY KEY, estado LONGTEXT NOT NULL
) ENGINE=InnoDB');
$pdo_master->exec('CREATE TABLE IF NOT EXISTS ivb_vendas_pedidos (
 ordem BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, empresa INT NOT NULL,
 pedido CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, dados LONGTEXT NOT NULL,
 UNIQUE KEY empresa_pedido (empresa,pedido), KEY empresa_ordem (empresa,ordem),
 FOREIGN KEY (empresa) REFERENCES ivb_vendas_fila(empresa)
) ENGINE=InnoDB');
$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__.'/..');
$res = ivbProducaoCanalTransacao(static function ($estado,$dir) use ($pdo_master,$empresa) {
    $q=$pdo_master->prepare('SELECT 1 FROM ivb_vendas_fila WHERE empresa=?');
    $q->execute([$empresa]);
    if ($q->fetchColumn()) { return ['ja_migrada'=>true]; }
    if ($empresa === 1 && !is_file($dir.'/vendas-manuais.json')) {
        throw new RuntimeException('Arquivo original da empresa 1 ausente; migracao bloqueada.');
    }
    ivbVendaImportarEstado($pdo_master,$empresa,$estado);
    return ['preservados'=>count($estado['pedidos']??[]),'ocultos'=>$empresa===1?count($estado['pedidos']??[]):0];
},$empresa,true);
echo ivbVendaJson($res),PHP_EOL;
