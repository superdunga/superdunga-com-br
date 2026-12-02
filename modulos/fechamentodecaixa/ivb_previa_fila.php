<?php
require_once __DIR__ . '/ivb_acesso.php';

const IVB_PREVIA_TTL = 300;
const IVB_PREVIA_MAX_BYTES = 20 * 1024 * 1024;

function ivbPreviaDiretorio(int $empresa = 1): string
{
    $paiDoSite = dirname(__DIR__, 3);
    $home = basename($paiDoSite) === 'public_html' ? dirname($paiDoSite) : $paiDoSite;
    $padrao = $home . '/.superdunga/secrets/ivb_previa_empresa1';
    $dir = realpath(ivbEmpresaPasta($empresa, 'previa', 'IVB_PREVIA_DIR', $padrao));
    $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: realpath(__DIR__ . '/../..');
    $app = realpath(__DIR__ . '/../..');
    $normalizar = static function (string $path): string {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    };
    if (!$dir || !$web || !$app || !is_dir($dir) || !is_writable($dir)
        || strpos($normalizar($dir) . '/', $normalizar($web) . '/') === 0
        || strpos($normalizar($dir) . '/', $normalizar($app) . '/') === 0
        || strpos($normalizar($dir) . '/', $normalizar($home . '/public_html') . '/') === 0) {
        throw new RuntimeException('Fila da previa nao configurada.');
    }
    return $dir;
}

function ivbPreviaFila(callable $operacao, int $empresa = 1): array
{
    require_once __DIR__ . '/ivb_previa_compartilhada.php';
    return ivbPreviaFilaRoteada($operacao, $empresa);
}

function ivbPreviaFilaPrivada(callable $operacao, int $empresa = 1): array
{
    $dir = ivbPreviaDiretorio($empresa);

    $lock = fopen($dir . '/previa.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        if ($lock) {
            fclose($lock);
        }
        throw new RuntimeException('Fila da previa indisponivel.');
    }
    try {
        $path = $dir . '/previa.json';
        $estado = null;
        if (is_file($path)) {
            $conteudo = file_get_contents($path);
            $estado = $conteudo === false ? null : json_decode($conteudo, true, 32);
            if (!is_array($estado) || ($estado['empresa'] ?? 1) !== $empresa) {
                throw new RuntimeException('Fila da previa invalida.');
            }
        }
        $agora = time();
        $alterar = false;
        if ($estado && $estado['expira'] <= $agora) {
            $estado = null;
            $alterar = true;
        }
        [$codigo, $resposta] = $operacao($estado, $agora, $alterar);
        if ($alterar) {
            if ($estado === null) {
                if (is_file($path) && !unlink($path)) {
                    throw new RuntimeException('Nao foi possivel limpar a previa expirada.');
                }
            } else {
                $temp = tempnam($dir, 'ivb-');
                if ($temp === false) {
                    throw new RuntimeException('Nao foi possivel preparar a fila.');
                }
                try {
                    $json = json_encode($estado, JSON_UNESCAPED_UNICODE);
                    if ($json === false || realpath(dirname($temp)) !== $dir || file_put_contents($temp, $json) !== strlen($json)
                        || !rename($temp, $path)) {
                        throw new RuntimeException('Nao foi possivel gravar a fila.');
                    }
                } finally {
                    if (is_file($temp)) {
                        unlink($temp);
                    }
                }
            }
        }
        return [$codigo, $resposta];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function ivbPreviaPedir(?array &$estado, int $agora, bool &$alterar, int $usuario, array $ignorar = [], int $empresa = 1): array
{
    if ($estado && in_array($estado['situacao'], ['pendente', 'consultando'], true)) {
        return $estado['usuario'] === $usuario && ($estado['ignorar'] ?? []) === $ignorar
            ? [202, ['id' => $estado['id']]]
            : [409, ['erro' => 'Já há uma prévia em andamento.']];
    }
    $estado = ['id' => bin2hex(random_bytes(16)), 'usuario' => $usuario, 'empresa' => $empresa,
        'situacao' => 'pendente', 'expira' => $agora + IVB_PREVIA_TTL, 'ignorar' => $ignorar];
    $alterar = true;
    return [202, ['id' => $estado['id']]];
}

function ivbPreviaStatus(?array $estado, int $usuario, string $id): array
{
    if (!$estado || $estado['usuario'] !== $usuario || $estado['id'] !== $id) {
        return [404, ['erro' => 'Pedido de prévia expirado ou indisponível.']];
    }
    $resposta = ['situacao' => $estado['situacao']];
    if ($estado['situacao'] === 'pronta') {
        $resposta['previa'] = $estado['previa'];
    } elseif (isset($estado['erro'])) {
        $resposta['erro'] = $estado['erro'];
    }
    return [200, $resposta];
}

function ivbPreviaRetirar(?array &$estado, bool &$alterar, bool $aceitaFiltros = false): array
{
    if (!$estado || $estado['situacao'] !== 'pendente') {
        return [200, ['pedido' => null]];
    }
    $alterar = true;
    $ignorar = $estado['ignorar'] ?? [];
    if ($ignorar && !$aceitaFiltros) {
        $estado['situacao'] = 'falhou';
        $estado['erro'] = 'Atualize o conector da empresa para usar os filtros salvos na prévia.';
        return [200, ['pedido' => null]];
    }
    $estado['situacao'] = 'consultando';
    return [200, ['pedido' => $estado['id'], 'ignorar' => $ignorar]];
}

function ivbPreviaConcluir(?array &$estado, int $agora, bool &$alterar, array $corpo): array
{
    if (!$estado || $estado['situacao'] !== 'consultando' || $estado['id'] !== ($corpo['id'] ?? null)) {
        return [409, ['erro' => 'Pedido de prévia indisponível.']];
    }
    $previa = $corpo['previa'] ?? null;
    if ($previa !== null && (!is_array($previa) || ($previa['empresa'] ?? null) !== ($estado['empresa'] ?? 1) ||
        ($previa['formato'] ?? null) !== 'superdunga-ivb-cadastros-v1' ||
        ($previa['tabelas_ignoradas'] ?? []) !== ($estado['ignorar'] ?? []))) {
        return [422, ['erro' => 'Resposta de prévia inválida.']];
    }
    $estado['situacao'] = $previa === null ? 'falhou' : 'pronta';
    $estado['previa'] = $previa;
    $estado['expira'] = $agora + IVB_PREVIA_TTL;
    $alterar = true;
    return [200, ['ok' => true]];
}

function ivbPreviaResponder(int $codigo, array $resposta): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($resposta, JSON_UNESCAPED_UNICODE);
}
