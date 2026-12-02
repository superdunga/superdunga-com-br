<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../modulos/tesouraria/comprovantes_lib.php';

function comprova($ok, string $caso): void
{
    if (!$ok) { throw new RuntimeException($caso); }
}
function comprovaRecusa(callable $funcao): void
{
    try { $funcao(); } catch (InvalidArgumentException $e) { return; }
    throw new RuntimeException('Arquivo invalido aceito.');
}
$home = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sd-tes-teste-' . bin2hex(random_bytes(8));
mkdir($home, 0700);
putenv('HOME=' . $home);
$dir = $home . DIRECTORY_SEPARATOR . '.superdunga' . DIRECTORY_SEPARATOR . 'comprovantes';
$tmp = $home . '/amostra';
$chave = 'privado/comprovantes/recibo.csv';
try {
    comprova(tesComprovantePastaPrivada() === realpath($home) . DIRECTORY_SEPARATOR . '.superdunga' . DIRECTORY_SEPARATOR . 'comprovantes', 'Pasta de teste incorreta.');
    mkdir($dir, 0700, true);
    file_put_contents($dir . '/recibo.csv', "Data;Valor\n01/12;10,20\n");
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE tesouraria_movimentacoes (id INTEGER, empresa_id INTEGER)');
    $db->exec('CREATE TABLE tesouraria_comprovantes (movimentacao_id INTEGER, caminho_arquivo TEXT)');
    $db->exec('INSERT INTO tesouraria_movimentacoes VALUES (3,1),(4,2)');
    $db->prepare('INSERT INTO tesouraria_comprovantes VALUES (3,?)')->execute([$chave]);
    comprova(tesComprovanteDaEmpresa($db, 1, $chave) === realpath($dir . '/recibo.csv'), 'Anexo autorizado.');
    comprova(tesComprovanteDaEmpresa($db, 2, $chave) === null, 'Isolamento da empresa.');
    comprova(tesComprovanteDaEmpresa($db, 0, $chave) === null, 'Sem empresa.');
    comprova(tesComprovanteLocalizar('uploads/comprovantes/amostra.php') === null, 'Extensao antiga proibida.');
    comprova(tesComprovanteFormato($dir . '/recibo.csv', 'extrato.csv') === 'csv', 'CSV');
    file_put_contents($tmp, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    comprova(tesComprovanteFormato($tmp, 'recibo.PDF') === 'pdf', 'PDF');
    comprovaRecusa(function () use ($tmp) { tesComprovanteFormato($tmp, 'recibo.php'); });
    comprovaRecusa(function () use ($tmp) { tesComprovanteFormato($tmp, 'recibo.jpg'); });
    $im = imagecreatetruecolor(2, 2);
    imagepng($im, $tmp);
    comprova(tesComprovanteFormato($tmp, 'foto.png') === 'png', 'PNG');
    imagejpeg($im, $tmp);
    comprova(tesComprovanteFormato($tmp, 'foto.jpeg') === 'jpeg', 'JPEG');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<Types><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('word/document.xml', '<document/>');
    $zip->close();
    comprova(tesComprovanteFormato($tmp, 'recibo.docx') === 'docx', 'DOCX');
    file_put_contents($tmp, '');
    clearstatcache(true, $tmp);
    comprovaRecusa(function () use ($tmp) { tesComprovanteFormato($tmp, 'vazio.pdf'); });
    comprova(tesComprovantesRecebidos(null) === [], 'Comprovante opcional.');
    comprovaRecusa(function () { tesComprovantesRecebidos(['name'=>['foto.jpg'],'error'=>[UPLOAD_ERR_PARTIAL],'tmp_name'=>['']]); });
    echo "OK: formatos, recusas, arquivos privados e isolamento por empresa.\n";
} finally {
    if (is_file($tmp)) { unlink($tmp); }
    if (is_file($dir . '/recibo.csv')) { unlink($dir . '/recibo.csv'); }
    if (is_dir($dir)) { rmdir($dir); }
    if (is_dir(dirname($dir))) { rmdir(dirname($dir)); }
    rmdir($home);
}
