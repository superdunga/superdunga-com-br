<?php
require_once __DIR__ . '/ivb_acesso.php';

// Transport only. Payloads reference approved local plans, never SQL or credentials.
const IVB_PRODUCAO_CANAL_LIMITE = 262144;

function ivbProducaoCanalHex($valor, int $tamanho): bool
{
    return is_string($valor) && strlen($valor) === $tamanho && preg_match('/^[a-f0-9]+$/D', $valor) === 1;
}

function ivbProducaoHashVendas(int $empresa)
{
    if (!ivbEmpresaHabilitada($empresa)) {
        return false;
    }
    $env = ivbEmpresaEnv($empresa, 'IVB_VENDAS_TOKEN_SHA256');
    if ($env !== false) {
        return $env;
    }
    if ($empresa !== 1) {
        return false;
    }
    $real = ivbProducaoCaminhoPrivadoVendas('ivb-vendas-e1.sha256');
    return $real !== false && is_file($real) ? @file_get_contents($real, false, null, 0, 65) : false;
}

function ivbProducaoCaminhoPrivadoVendas(string $nome)
{
    if (!in_array($nome, ['ivb-vendas-e1.sha256', 'ivb-vendas-e1', 'ivb-vendas-e1/manual.habilitado'], true)) {
        return false;
    }
    $pai = dirname(__DIR__, 3);
    $home = basename($pai) === 'public_html' ? dirname($pai) : $pai;
    $arquivo = $home . '/.superdunga/secrets/' . $nome;
    $real = realpath($arquivo);
    if ($real === false || is_link($arquivo)) { return false; }
    $normalizar = static function (string $path): string {
        return rtrim(str_replace('\\', '/', $path), '/');
    };
    if ($normalizar($real) !== $normalizar($arquivo)) {
        return false;
    }
    foreach ([dirname(__DIR__, 2), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $publico) {
        $raiz = $publico !== '' ? realpath($publico) : false;
        if ($raiz !== false && strpos($normalizar($real), $normalizar($raiz) . '/') === 0) {
            return false;
        }
    }
    return $real;
}

function ivbProducaoPastaVendas(int $empresa)
{
    if (!ivbEmpresaHabilitada($empresa)) {
        return false;
    }
    if ($empresa === 1) {
        return ivbProducaoCaminhoPrivadoVendas('ivb-vendas-e1');
    }
    try {
        $dir = ivbEmpresaPasta($empresa, 'vendas', 'IVB_VENDAS_DIR');
        $normalizar = static function (string $p): string {
            $p = rtrim(str_replace('\\', '/', $p), '/') . '/';
            return PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p;
        };
        foreach ([dirname(__DIR__, 2), $_SERVER['DOCUMENT_ROOT'] ?? ''] as $publico) {
            $raiz = $publico !== '' ? realpath($publico) : false;
            if ($raiz !== false && strpos($normalizar($dir), $normalizar($raiz)) === 0) {
                return false;
            }
        }
        return is_dir($dir) && is_writable($dir) ? $dir : false;
    } catch (RuntimeException $e) {
        return false;
    }
}

function ivbProducaoCanalLado(string $token, array $hashes): ?string
{
    if (!ivbProducaoCanalHex($token, 64)
        || !ivbProducaoCanalHex($hashes['principal'] ?? null, 64)
        || !ivbProducaoCanalHex($hashes['auxiliar'] ?? null, 64)
        || $hashes['principal'] === $hashes['auxiliar']) {
        return null;
    }
    foreach ($hashes as $lado => $hash) {
        if (hash_equals($hash, hash('sha256', $token))) {
            return $lado;
        }
    }
    return null;
}

function ivbProducaoCanalPedido(array $plano, int $empresa = 1): array
{
    if (count($plano) !== 6 || ($plano['empresa'] ?? null) !== $empresa || ($plano['automatico'] ?? null) !== false
        || !ivbProducaoCanalHex($plano['lote'] ?? null, 32)
        || !ivbProducaoCanalHex($plano['tentativa'] ?? null, 32)
        || !ivbProducaoCanalHex($plano['plano'] ?? null, 64)
        || !in_array($plano['fase'] ?? null, ['cadastros', 'compras_cte', 'vendas_aptas'], true)) {
        throw new InvalidArgumentException('Plano fora do escopo manual da empresa.');
    }
    return ['pedido' => $plano, 'passo' => 'aplicar_auxiliar', 'entregue' => false, 'recibos' => []];
}

function ivbProducaoCanalAgendar(array &$estado, array $plano, int $empresa = 1): array
{
    $novo = ivbProducaoCanalPedido($plano, $empresa);
    $usadas = $estado['tentativas'] ?? [];
    if (($estado && $estado['passo'] !== 'concluido') || isset($usadas[$plano['tentativa']])
        || count($usadas) >= 4096) {
        return [409, ['erro' => 'Fila ocupada ou tentativa ja utilizada.']];
    }
    $usadas[$plano['tentativa']] = true;
    $estado = $novo + ['tentativas' => $usadas, 'historico' => $estado['historico'] ?? []];
    return [201, ['ok' => true]];
}

function ivbProducaoCanalDisparoHabilitado(int $empresa = 1): bool
{
    return ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_CANAL') === 'S' && ivbEmpresaEnv($empresa, 'IVB_PRODUCAO_DISPARO_MANUAL') === 'S'
        && in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
}

function ivbProducaoCanalDisparar(array &$estado, array $aprovacao, int $operador, int $agora, ?array $fasesPermitidas = null, int $empresa = 1): array
{
    $fases = ['cadastros', 'compras_cte', 'vendas_aptas'];
    if ($operador < 1 || ($aprovacao['operador'] ?? null) !== $operador
        || !is_int($aprovacao['expira_em'] ?? null) || $aprovacao['expira_em'] <= $agora
        || !is_array($aprovacao['etapas'] ?? null) || array_keys($aprovacao['etapas']) !== $fases) {
        return [422, ['erro' => 'Aprovacao manual ausente, expirada ou de outro operador.']];
    }
    $lote = $aprovacao['etapas']['cadastros']['lote'] ?? null;
    $tentativas = [];
    foreach ($aprovacao['etapas'] as $fase => $plano) {
        if (!is_array($plano) || ($plano['empresa'] ?? null) !== $empresa
            || ($plano['fase'] ?? null) !== $fase || ($plano['lote'] ?? null) !== $lote) {
            return [422, ['erro' => 'As etapas nao correspondem ao mesmo lote.']];
        }
        ivbProducaoCanalPedido($plano, $empresa);
        $tentativas[] = $plano['tentativa'];
    }
    if (count(array_unique($tentativas)) !== count($fases)) {
        return [422, ['erro' => 'As etapas devem ter tentativas distintas.']];
    }
    $dadosAprovacao = json_encode($aprovacao);
    if (!is_string($dadosAprovacao)) {
        return [422, ['erro' => 'Aprovacao invalida.']];
    }
    $hashAprovacao = hash('sha256', $dadosAprovacao);
    $fase = $fases[0];
    if ($estado) {
        $atual = $estado['pedido'];
        if ($estado['passo'] !== 'concluido') {
            return [409, ['erro' => 'Existe etapa em andamento ou aguardando conferencia.']];
        }
        if ($atual['lote'] === $lote) {
            $pos = array_search($atual['fase'], $fases, true);
            if ($pos === false || !isset($fases[$pos + 1]) || ($estado['hash_aprovacao'] ?? null) !== $hashAprovacao) {
                return [409, ['erro' => 'Lote concluido ou aprovacao alterada.']];
            }
            $fase = $fases[$pos + 1];
        } elseif ($atual['fase'] !== 'vendas_aptas') {
            return [409, ['erro' => 'Conclua o lote atual antes de abrir outro.']];
        }
    }
    if ($fasesPermitidas !== null && !in_array($fase, $fasesPermitidas, true)) {
        $destino = $fase === 'vendas_aptas' ? 'Vendas' : 'Cadastros';
        return [409, ['erro' => 'A próxima etapa deve ser executada em ' . $destino . '.']];
    }
    $resposta = ivbProducaoCanalAgendar($estado, $aprovacao['etapas'][$fase], $empresa);
    if ($resposta[0] === 201) {
        $estado['hash_aprovacao'] = $hashAprovacao;
        $estado['operador'] = $operador;
    }
    return $resposta;
}

function ivbProducaoCanalRetirar(array &$estado, string $lado): array
{
    $passo = $estado['passo'] ?? null;
    $esperado = ['aplicar_auxiliar' => 'auxiliar', 'marcar_principal' => 'principal'][$passo] ?? null;
    if ($lado !== $esperado || $estado['entregue']) {
        return [200, ['pedido' => null]];
    }
    $pedido = $estado['pedido'] + ['lado' => $lado, 'passo' => $passo];
    if ($lado === 'principal') {
        $pedido['prova_auxiliar'] = $estado['recibos']['auxiliar']['prova'];
    }
    $estado['entregue'] = true;
    return [200, ['pedido' => $pedido]];
}

function ivbProducaoCanalConfirmar(array &$estado, string $lado, array $recibo): array
{
    $empresa = $estado['pedido']['empresa'] ?? null;
    if (($recibo['lote'] ?? null) !== ($estado['pedido']['lote'] ?? null)
        || ($recibo['tentativa'] ?? null) !== ($estado['pedido']['tentativa'] ?? null)
        || ($recibo['plano'] ?? null) !== ($estado['pedido']['plano'] ?? null)
        || ($recibo['lado'] ?? null) !== $lado
        || !in_array($recibo['situacao'] ?? null, ['confirmado', 'inconclusivo'], true)
        || ($recibo['empresa'] ?? 1) !== $empresa
        || count($recibo) !== ($empresa === 1 && !array_key_exists('empresa', $recibo) ? 6 : 7)
        || ($recibo['situacao'] === 'confirmado'
            ? !ivbProducaoCanalHex($recibo['prova'] ?? null, 64)
            : !array_key_exists('prova', $recibo) || $recibo['prova'] !== null)) {
        return [422, ['erro' => 'Comprovante fora do escopo.']];
    }
    if (isset($estado['recibos'][$lado])) {
        return $estado['recibos'][$lado] == $recibo ? [200, ['ok' => true]] : [409, ['erro' => 'Recibo divergente.']];
    }
    $esperado = ['auxiliar' => 'aplicar_auxiliar', 'principal' => 'marcar_principal'][$lado] ?? null;
    if ($esperado !== ($estado['passo'] ?? null) || empty($estado['entregue'])) {
        return [409, ['erro' => 'Etapa nao entregue ou fora de ordem.']];
    }
    $estado['recibos'][$lado] = $recibo;
    $estado['entregue'] = false;
    $estado['passo'] = $recibo['situacao'] === 'inconclusivo' ? 'conferencia_manual'
        : ($lado === 'auxiliar' ? 'marcar_principal' : 'concluido');
    if ($estado['passo'] !== 'marcar_principal') {
        $historico = $estado['historico'] ?? [];
        $historico[] = array_intersect_key($estado['pedido'], array_flip(['empresa', 'lote', 'fase']))
            + ['operador' => $estado['operador'] ?? null, 'situacao' => $estado['passo'], 'em_utc' => gmdate(DATE_ATOM)];
        $estado['historico'] = array_slice($historico, -100);
    }
    return [200, ['ok' => true]];
}

function ivbProducaoCanalTransacao(callable $operacao, int $empresa = 1, bool $vendas = false): array
{
    if ($vendas && !ivbEmpresaHabilitada($empresa)) {
        throw new RuntimeException('Fila de vendas indisponivel para esta empresa.');
    }
    $config = $vendas ? ivbProducaoPastaVendas($empresa)
        : ivbEmpresaPasta($empresa, 'producao', 'IVB_PRODUCAO_CANAL_DIR');
    $dir = $config ? realpath($config) : false;
    $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $app = realpath(__DIR__ . '/../..');
    $normalizar = static function (string $p): string {
        $p = rtrim(str_replace('\\', '/', $p), '/') . '/';
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($p) : $p;
    };
    if (!$dir || !$web || !$app || !is_dir($dir) || !is_writable($dir)
        || strpos($normalizar($dir), $normalizar($web)) === 0
        || strpos($normalizar($dir), $normalizar($app)) === 0) {
        throw new RuntimeException('Diretorio privado do canal indisponivel.');
    }
    $base = $vendas ? '/vendas-manuais' : '/producao';
    $lock = fopen($dir . $base . '.lock', 'c');
    if (!$lock) {
        throw new RuntimeException('Trava indisponivel.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Trava indisponivel.');
        }
        $path = $dir . $base . '.json';
        $estado = [];
        if (is_file($path)) {
            $raw = file_get_contents($path, false, null, 0, IVB_PRODUCAO_CANAL_LIMITE + 1);
            $estado = is_string($raw) && strlen($raw) <= IVB_PRODUCAO_CANAL_LIMITE ? json_decode($raw, true) : null;
            if ($vendas) {
                if (!is_array($estado['pedidos'] ?? null) || !array_key_exists('ativo', $estado)) {
                    throw new RuntimeException('Fila privada de vendas invalida.');
                }
            } elseif (!is_array($estado) || !isset($estado['pedido'], $estado['passo'], $estado['recibos'], $estado['tentativas'])
                || !is_array($estado['pedido']) || !is_array($estado['recibos']) || !is_array($estado['tentativas'])
                || !in_array($estado['passo'], ['aplicar_auxiliar', 'marcar_principal', 'concluido', 'conferencia_manual'], true)
                || !is_bool($estado['entregue'] ?? null)) {
                throw new RuntimeException('Fila privada invalida.');
            }
            if (!$vendas) { ivbProducaoCanalPedido($estado['pedido'], $empresa); }
        }
        $anterior = $estado;
        $resposta = $operacao($estado, $dir);
        if ($estado !== $anterior) {
            $json = json_encode($estado);
            $tmp = tempnam($dir, 'prod-');
            if ($tmp === false) {
                throw new RuntimeException('Fila nao gravada.');
            }
            try {
                if (!is_string($json) || strlen($json) > IVB_PRODUCAO_CANAL_LIMITE
                    || realpath(dirname($tmp)) !== $dir || !chmod($tmp, 0600)
                    || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) {
                    throw new RuntimeException('Fila nao gravada.');
                }
            } finally {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
        return $resposta;
    } finally {
        fclose($lock);
    }
}
