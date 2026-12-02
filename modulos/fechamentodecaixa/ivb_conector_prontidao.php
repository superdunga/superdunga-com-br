<?php
declare(strict_types=1);
require_once __DIR__ . '/ivb_acesso.php';
const IVB_CONECTOR_RECIBO_LIMITE = 2048;

function ivbConectorCaminhoValido($caminho): bool
{
    return is_string($caminho) && strlen($caminho) <= 512
        && preg_match('~^(?:[a-zA-Z]:[\\\\/]|/(?!/))[^\x00-\x1f\x7f<>"|?*:]+$~uD', $caminho) === 1;
}

function ivbConectorLado(string $token, string $principal, string $auxiliar): ?string
{
    if (!preg_match('/^[a-f0-9]{64}$/D', $token)
        || !preg_match('/^[a-f0-9]{64}$/D', $principal)
        || !preg_match('/^[a-f0-9]{64}$/D', $auxiliar)
        || hash_equals($principal, $auxiliar)) {
        return null;
    }
    $hash = hash('sha256', $token);
    if (hash_equals($principal, $hash)) {
        return 'principal';
    }
    return hash_equals($auxiliar, $hash) ? 'auxiliar' : null;
}

function ivbConectorRegistrar(string $dir, string $lado, array $dados, int $empresa = 1): ?array
{
    if (!in_array($lado, ['principal', 'auxiliar'], true)
        || array_diff_key($dados, array_flip(['identidade', 'somente_leitura', 'caminho_banco']))
        || (array_key_exists('caminho_banco', $dados) && !ivbConectorCaminhoValido($dados['caminho_banco']))
        || ($dados['somente_leitura'] ?? null) !== true
        || !is_string($dados['identidade'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $dados['identidade'])) {
        return null;
    }
    $estado = [
        'empresa' => $empresa,
        'lado' => $lado,
        'identidade' => $dados['identidade'],
        'somente_leitura' => true,
        'recebido_em_utc' => gmdate(DATE_ATOM),
    ];
    if (isset($dados['caminho_banco'])) {
        $estado['caminho_banco'] = $dados['caminho_banco'];
    }
    $tmp = tempnam($dir, 'ivb-');
    if ($tmp === false) {
        throw new RuntimeException('Estado indisponivel.');
    }
    try {
        $json = json_encode($estado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || realpath(dirname($tmp)) !== $dir || !chmod($tmp, 0600)
            || file_put_contents($tmp, $json) !== strlen($json)
            || !rename($tmp, $dir . '/prontidao-' . $lado . '.json')) {
            throw new RuntimeException('Estado indisponivel.');
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
    return $estado;
}

function ivbConectorConfigPrivada(string $dir, int $agora): ?array
{
    $arquivo = $dir . '/piloto.json';
    if (!is_file($arquivo) || is_link($arquivo)) {
        return null;
    }
    $raw = file_get_contents($arquivo, false, null, 0, 1025);
    $dados = is_string($raw) && strlen($raw) <= 1024 ? json_decode($raw, true, 4) : null;
    if (!is_array($dados) || ($dados['ativo'] ?? null) !== true
        || !is_int($dados['valido_ate'] ?? null) || $dados['valido_ate'] <= $agora
        || $dados['valido_ate'] > $agora + 86400
        || !is_string($dados['principal_sha256'] ?? null)
        || !is_string($dados['auxiliar_sha256'] ?? null)) {
        return null;
    }
    return [$dir, $dados['principal_sha256'], $dados['auxiliar_sha256']];
}

function ivbConectorCaminhoPadrao(int $empresa = 1): string
{
    $pai = dirname(__DIR__, 3);
    $home = basename($pai) === 'public_html' ? dirname($pai) : $pai;
    return ivbEmpresaPasta($empresa, 'conectores', 'IVB_CONECTOR_ESTADO_DIR', $home . '/.superdunga/secrets/ivb_conectores_empresa1');
}

function ivbConectorDiretorio(string $config, bool $escrita = true): string
{
    $dir = $config === '' ? false : realpath($config);
    $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $app = realpath(__DIR__ . '/../..');
    $pai = dirname(__DIR__, 3);
    $home = basename($pai) === 'public_html' ? dirname($pai) : $pai;
    $normalizar = static function (string $path): string {
        $path = rtrim(str_replace('\\', '/', $path), '/') . '/';
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    };
    if (!$dir || !$web || !$app || !is_dir($dir) || !is_readable($dir) || ($escrita && !is_writable($dir))
        || strpos($normalizar($dir), $normalizar($web)) === 0
        || strpos($normalizar($dir), $normalizar($app)) === 0
        || strpos($normalizar($dir), $normalizar($home . '/public_html')) === 0) {
        throw new RuntimeException('Diretorio privado indisponivel.');
    }
    return $dir;
}

function ivbConectorConfiguracao(int $empresa = 1): ?array
{
    $modo = ivbEmpresaEnv($empresa, 'IVB_CONECTOR_PRONTIDAO');
    if ($modo === 'S') {
        return [ivbConectorDiretorio(ivbConectorCaminhoPadrao($empresa)),
            (string)ivbEmpresaEnv($empresa, 'IVB_CONECTOR_PRINCIPAL_SHA256'), (string)ivbEmpresaEnv($empresa, 'IVB_CONECTOR_AUXILIAR_SHA256')];
    }
    if ($modo !== false) {
        return null;
    }
    $caminho = ivbConectorCaminhoPadrao($empresa);
    return is_dir($caminho) ? ivbConectorConfigPrivada(ivbConectorDiretorio($caminho), time()) : null;
}

function ivbConectorLerRecibo(string $dir, string $lado, int $agora, int $empresa = 1): ?array
{
    if (!in_array($lado, ['principal', 'auxiliar'], true)) {
        return null;
    }
    $arquivo = $dir . '/prontidao-' . $lado . '.json';
    if (!is_file($arquivo) || is_link($arquivo)) {
        return null;
    }
    $raw = file_get_contents($arquivo, false, null, 0, IVB_CONECTOR_RECIBO_LIMITE + 1);
    $dados = is_string($raw) && strlen($raw) <= IVB_CONECTOR_RECIBO_LIMITE ? json_decode($raw, true, 4) : null;
    if (!is_array($dados) || ($dados['empresa'] ?? null) !== $empresa || ($dados['lado'] ?? null) !== $lado
        || ($dados['somente_leitura'] ?? null) !== true || !is_string($dados['identidade'] ?? null)
        || !preg_match('/^[a-f0-9]{64}$/D', $dados['identidade']) || !is_string($dados['recebido_em_utc'] ?? null)
        || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}\+00:00$/D', $dados['recebido_em_utc'])) {
        return null;
    }
    $hora = DateTimeImmutable::createFromFormat(DATE_ATOM, $dados['recebido_em_utc']);
    if (!$hora || $hora->format(DATE_ATOM) !== $dados['recebido_em_utc'] || $hora->getTimestamp() > $agora) {
        return null;
    }
    $caminho = $dados['caminho_banco'] ?? null;
    return ['hora' => $hora, 'caminho' => ivbConectorCaminhoValido($caminho) ? $caminho : null];
}

function ivbConectorUltimoRecibo(string $dir, string $lado, int $agora, int $empresa = 1): ?DateTimeImmutable
{
    return ivbConectorLerRecibo($dir, $lado, $agora, $empresa)['hora'] ?? null;
}

function ivbConectorRecibosDoPainel(int $empresa = 1): array
{
    $recibos = ['principal' => null, 'auxiliar' => null];
    $caminho = ivbConectorCaminhoPadrao($empresa);
    if (!is_dir($caminho)) {
        return $recibos;
    }
    $dir = ivbConectorDiretorio($caminho, false);
    $agora = time();
    foreach (array_keys($recibos) as $lado) {
        $recibos[$lado] = ivbConectorLerRecibo($dir, $lado, $agora, $empresa);
    }
    return $recibos;
}
