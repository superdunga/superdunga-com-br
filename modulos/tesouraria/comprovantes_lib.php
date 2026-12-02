<?php

function tesComprovanteTipos(): array
{
    return [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png', 'csv' => 'text/csv',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];
}

function tesComprovanteFormato(string $tmp, string $nome): string
{
    $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
    $tipo = tesComprovanteTipos()[$ext] ?? '';
    if (!$tipo || !is_file($tmp) || !filesize($tmp) || filesize($tmp) > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Anexe PDF, JPG, PNG, CSV ou DOCX, de ate 10 MB por arquivo.');
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $ok = $mime === $tipo;
    if ($ext === 'png' || $ext === 'jpg' || $ext === 'jpeg') {
        $info = @getimagesize($tmp);
        $ok = $ok && $info && $info['mime'] === $tipo;
    } elseif ($ext === 'pdf') {
        $ok = $ok && file_get_contents($tmp, false, null, 0, 5) === '%PDF-';
    } elseif ($ext === 'csv') {
        // CSV nao possui assinatura binaria. Aceitar texto delimitado, nunca conteudo ativo.
        $texto = file_get_contents($tmp);
        $ok = in_array($mime, ['text/plain', 'text/csv', 'application/csv'], true)
            && is_string($texto) && strpbrk($texto, ",;\t") !== false
            && strpos($texto, "\0") === false && strpos($texto, '<?') === false
            && !preg_match('/<\s*(?:html|script|svg|!doctype)\b/i', $texto);
    } elseif ($ext === 'docx') {
        $ok = false;
        if (in_array($mime, [$tipo, 'application/zip'], true) && class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($tmp) === true) {
                $manifesto = $zip->getFromName('[Content_Types].xml', 65536);
                $ok = $zip->locateName('word/document.xml') !== false
                    && $zip->locateName('word/vbaProject.bin', ZipArchive::FL_NOCASE) === false
                    && is_string($manifesto)
                    && strpos($manifesto, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml') !== false;
                $zip->close();
            }
        }
    }
    if (!$ok) {
        throw new InvalidArgumentException('O conteudo do comprovante nao corresponde ao formato informado.');
    }
    return $ext;
}

function tesComprovantesRecebidos($campo): array
{
    if ($campo === null) { return []; }
    foreach (['name', 'tmp_name', 'error'] as $k) {
        if (!is_array($campo[$k] ?? null)) { throw new InvalidArgumentException('Envio de comprovantes invalido.'); }
    }
    $arquivos = [];
    foreach ($campo['error'] as $i => $erro) {
        $nome = $campo['name'][$i] ?? null;
        $tmp = $campo['tmp_name'][$i] ?? null;
        if ($erro === UPLOAD_ERR_NO_FILE && $nome === '') { continue; }
        if ($erro !== UPLOAD_ERR_OK || !is_string($nome) || !is_string($tmp) || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('Falha no envio de um comprovante. Confira os anexos.');
        }
        $arquivos[] = ['tmp' => $tmp, 'nome' => $nome, 'ext' => tesComprovanteFormato($tmp, $nome)];
    }
    return $arquivos;
}

function tesComprovantePastaPrivada(): string
{
    $raiz = str_replace('\\', '/', dirname(__DIR__, 2));
    $pos = strpos($raiz . '/', '/public_html/');
    $home = $pos !== false ? substr($raiz, 0, $pos) : (getenv('HOME') ?: getenv('USERPROFILE'));
    if (!$home || !realpath($home)) { throw new RuntimeException('Pasta privada de comprovantes indisponivel.'); }
    $home = realpath($home);
    $privado = $home . DIRECTORY_SEPARATOR . '.superdunga';
    $dir = $privado . DIRECTORY_SEPARATOR . 'comprovantes';
    if (is_link($privado) || is_link($dir)) { throw new RuntimeException('Pasta privada de comprovantes invalida.'); }
    $normalizar = static function ($path) { return rtrim(str_replace('\\', '/', $path), '/') . '/'; };
    foreach ([$raiz, $_SERVER['DOCUMENT_ROOT'] ?? ''] as $publica) {
        if ($publica !== '' && realpath($publica) && stripos($normalizar($dir), $normalizar(realpath($publica))) === 0) {
            throw new RuntimeException('Pasta privada de comprovantes invalida.');
        }
    }
    return $dir;
}

function tesComprovanteLocalizar(string $chave): ?string
{
    if (!preg_match('~\A(uploads|privado)/comprovantes/([a-zA-Z0-9_-][a-zA-Z0-9._-]*)\z~', $chave, $m)
        || !isset(tesComprovanteTipos()[strtolower(pathinfo($m[2], PATHINFO_EXTENSION))])) {
        return null;
    }
    $base = realpath($m[1] === 'uploads' ? __DIR__ . '/../../uploads/comprovantes' : tesComprovantePastaPrivada());
    if (!$base) { return null; }
    $arquivo = $base . DIRECTORY_SEPARATOR . $m[2];
    return is_file($arquivo) && !is_link($arquivo) && dirname(realpath($arquivo)) === $base ? $arquivo : null;
}

function tesComprovanteDaEmpresa(PDO $db, int $empresa, $chave): ?string
{
    if ($empresa <= 0 || !is_string($chave) || strlen($chave) > 512) { return null; }
    $stmt = $db->prepare("SELECT c.caminho_arquivo FROM tesouraria_comprovantes c
        JOIN tesouraria_movimentacoes m ON m.id=c.movimentacao_id
        WHERE m.empresa_id=? AND c.caminho_arquivo=? LIMIT 1");
    $stmt->execute([$empresa, $chave]);
    $gravado = $stmt->fetchColumn();
    return $gravado !== false ? tesComprovanteLocalizar($gravado) : null;
}
