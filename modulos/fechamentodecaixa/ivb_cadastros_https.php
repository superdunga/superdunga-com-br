<?php
declare(strict_types=1);
require_once __DIR__ . '/ivb_conector_prontidao.php';
require_once __DIR__ . '/ivb_cadastros_historico.php';

const IVB_CADASTROS_LIMITE = 4 * 1024 * 1024;
const IVB_CADASTROS_CHAVES = 50000;
const IVB_CADASTROS_TTL = 1800;
const IVB_CADASTROS_TABELAS = [
    'EST002' => 1, 'EST003' => 2, 'EST017' => 1, 'EST004' => 1, 'EST021' => 1,
    'EST038' => 1, 'EST018' => 1, 'CR002' => 1, 'REP003' => 1, 'REP004' => 1,
    'CP003' => 1, 'EST001' => 1, 'CR004' => 1, 'CP002' => 1,
];

function ivbCadastrosHabilitado(int $empresa = 1): bool
{
    if (!in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true)) {
        return false;
    }
    $modo = ivbEmpresaEnv($empresa, 'IVB_CADASTROS_HTTPS');
    return $modo === 'S' || ($empresa === 1 && $modo === false && is_file(ivbConectorCaminhoPadrao($empresa) . '/cadastros-piloto.json'));
}

function ivbCadastrosConfigPrivada(string $dir, int $agora, int $empresa = 1): ?array
{
    $arquivo = $dir . '/cadastros-piloto.json';
    if (!is_file($arquivo) || is_link($arquivo)) {
        return null;
    }
    $raw = file_get_contents($arquivo, false, null, 0, 1025);
    $dados = is_string($raw) && strlen($raw) <= 1024 ? json_decode($raw, true, 6) : null;
    if (!is_array($dados) || ($dados['ativo'] ?? null) !== true
        || !is_int($dados['valido_ate'] ?? null) || $dados['valido_ate'] <= $agora
        || $dados['valido_ate'] > $agora + 86400) {
        return null;
    }
    $identidades = $tokens = [];
    foreach (['principal', 'auxiliar'] as $lado) {
        $token = $dados[$lado . '_sha256'] ?? null;
        $recebido = $dados['recibos_utc'][$lado] ?? null;
        $recibo = $dir . '/prontidao-' . $lado . '.json';
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token)
            || !is_string($recebido) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}[+]00:00$/D', $recebido)
            || !is_file($recibo) || is_link($recibo)) {
            return null;
        }
        $conteudo = file_get_contents($recibo, false, null, 0, IVB_CONECTOR_RECIBO_LIMITE + 1);
        $r = is_string($conteudo) && strlen($conteudo) <= IVB_CONECTOR_RECIBO_LIMITE ? json_decode($conteudo, true, 4) : null;
        if (!is_array($r) || ($r['empresa'] ?? null) !== $empresa || ($r['lado'] ?? null) !== $lado
            || ($r['somente_leitura'] ?? null) !== true || ($r['recebido_em_utc'] ?? null) !== $recebido
            || !is_string($r['identidade'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $r['identidade'])) {
            return null;
        }
        $tokens[$lado] = $token;
        $identidades[$lado] = $r['identidade'];
    }
    if (hash_equals($tokens['principal'], $tokens['auxiliar'])
        || hash_equals($identidades['principal'], $identidades['auxiliar'])) {
        return null;
    }
    return [$dir, $tokens['principal'], $tokens['auxiliar'], $identidades];
}

function ivbCadastrosConfiguracao(int $empresa = 1): ?array
{
    if (ivbEmpresaEnv($empresa, 'IVB_CADASTROS_HTTPS') === 'S') {
        $config = ivbConectorConfiguracao($empresa);
        if ($config === null) {
            return null;
        }
        $config[] = ['principal' => ivbEmpresaEnv($empresa, 'IVB_CADASTROS_IDENTIDADE_PRINCIPAL'),
            'auxiliar' => ivbEmpresaEnv($empresa, 'IVB_CADASTROS_IDENTIDADE_AUXILIAR')];
        return $config;
    }
    return ivbCadastrosConfigPrivada(ivbConectorDiretorio(ivbConectorCaminhoPadrao($empresa)), time(), $empresa);
}

function ivbCadastrosFila(string $dir, callable $operacao, int $empresa = 1): array
{
    $lock = fopen($dir . '/cadastros-v1.lock', 'c');
    if (!$lock) {
        throw new RuntimeException('Fila de cadastros indisponivel.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Fila de cadastros bloqueada.');
        }
        $path = $dir . '/cadastros-v1.json';
        $estado = null;
        if (is_file($path)) {
            $raw = file_get_contents($path, false, null, 0, 2 * IVB_CADASTROS_LIMITE + 2049);
            $estado = is_string($raw) ? json_decode($raw, true, 12) : null;
            if (!is_array($estado) || !is_int($estado['expira'] ?? null) || ($estado['empresa'] ?? 1) !== $empresa) {
                throw new RuntimeException('Estado da previa invalido.');
            }
        }
        $agora = time();
        if ($estado !== null && $estado['expira'] <= $agora) {
            $estado = null;
        }
        $anterior = $estado;
        $resposta = $operacao($estado, $agora);
        if ($estado !== $anterior) {
            $tmp = tempnam($dir, 'cad-');
            if ($tmp === false) {
                throw new RuntimeException('Nao foi possivel preparar o estado.');
            }
            try {
                $json = json_encode($estado);
                if (!is_string($json) || realpath(dirname($tmp)) !== $dir || !chmod($tmp, 0600)
                    || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $path)) {
                    throw new RuntimeException('Nao foi possivel gravar o estado.');
                }
                if (isset($estado['lados']['principal'], $estado['lados']['auxiliar'])) {
                    try {
                        ivbHistoricoGravar($dir, ivbHistoricoMontar($estado, $empresa, $agora));
                    } catch (Throwable $e) {
                        error_log('IVB: nao foi possivel arquivar o resumo da previa.');
                    }
                }
            } finally {
                if (is_file($tmp)) {
                    unlink($tmp);
                }
            }
        }
        return $resposta;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function ivbCadastrosAbrir(?array &$estado, int $agora, array $ignorar, array $identidades, int $empresa = 1): array
{
    if ($estado !== null && count($estado['lados']) < 2) {
        return [409, ['erro' => 'Ja existe uma previa em andamento.']];
    }
    $tabelas = array_values(array_diff(array_keys(IVB_CADASTROS_TABELAS), $ignorar));
    if (!$tabelas) {
        return [422, ['erro' => 'Nenhum cadastro habilitado.']];
    }
    foreach (['principal', 'auxiliar'] as $lado) {
        if (!is_string($identidades[$lado] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $identidades[$lado])) {
            return [422, ['erro' => 'Identidades dos bancos ainda nao aprovadas.']];
        }
    }
    if (hash_equals($identidades['principal'], $identidades['auxiliar'])) {
        return [422, ['erro' => 'As identidades dos bancos devem ser distintas.']];
    }
    $estado = ['id' => bin2hex(random_bytes(16)), 'expira' => $agora + IVB_CADASTROS_TTL, 'empresa' => $empresa,
        'tabelas' => $tabelas, 'identidades' => $identidades, 'lados' => []];
    return [201, []];
}

function ivbCadastrosManifesto(?array $estado, string $lado, int $empresa = 1): array
{
    $lote = null;
    if ($estado !== null && !isset($estado['lados'][$lado])) {
        $lote = ['id' => $estado['id'], 'tabelas' => $estado['tabelas']];
    }
    return [200, ['empresa' => $empresa, 'lado' => $lado, 'lote' => $lote]];
}

function ivbCadastrosAceitar(?array &$estado, string $lado, array $dados): array
{
    if ($estado === null || ($dados['id'] ?? null) !== $estado['id']) {
        return [409, ['erro' => 'Lote indisponivel ou expirado.']];
    }
    if (count($dados) !== 4 || ($dados['somente_leitura'] ?? null) !== true
        || !is_string($dados['identidade'] ?? null) || !hash_equals($estado['identidades'][$lado], $dados['identidade'])
        || !is_array($dados['tabelas'] ?? null) || array_keys($dados['tabelas']) !== $estado['tabelas']) {
        return [422, ['erro' => 'Leitura fora do escopo do lote.']];
    }
    $total = 0;
    foreach ($dados['tabelas'] as $tabela => &$chaves) {
        if (!is_array($chaves) || $chaves !== array_values($chaves)
            || ($total += count($chaves)) > IVB_CADASTROS_CHAVES) {
            return [422, ['erro' => 'Lista de chaves invalida ou muito grande.']];
        }
        $formato = IVB_CADASTROS_TABELAS[$tabela] === 2 ? '/^[0-9]{1,18}\|[0-9]{1,18}$/D' : '/^[!-~]{1,64}$/D';
        foreach ($chaves as $chave) {
            if (!is_string($chave) || !preg_match($formato, $chave)
                || (IVB_CADASTROS_TABELAS[$tabela] === 1 && strpos($chave, '|') !== false)) {
                return [422, ['erro' => 'Chave de cadastro invalida.']];
            }
        }
        if (count($chaves) !== count(array_unique($chaves, SORT_STRING))) {
            return [422, ['erro' => 'A leitura contem chave duplicada.']];
        }
        sort($chaves, SORT_STRING);
    }
    unset($chaves);
    if (isset($estado['lados'][$lado]) && $estado['lados'][$lado] !== $dados['tabelas']) {
        return [409, ['erro' => 'Este lado ja entregou uma leitura diferente para o lote.']];
    }
    $estado['lados'][$lado] = $dados['tabelas'];
    return [200, ['empresa' => $estado['empresa'] ?? 1, 'lado' => $lado, 'id' => $estado['id'], 'somente_leitura' => true]];
}

function ivbCadastrosResumo(?array $estado): array
{
    if ($estado === null) {
        return ['situacao' => 'sem_lote'];
    }
    $resumo = ['situacao' => count($estado['lados']) === 2 ? 'concluido' : 'aguardando',
        'recebidos' => array_keys($estado['lados']), 'tabelas' => []];
    if ($resumo['situacao'] !== 'concluido') {
        return $resumo;
    }
    foreach ($estado['tabelas'] as $tabela) {
        $origem = $estado['lados']['principal'][$tabela];
        $destino = array_fill_keys($estado['lados']['auxiliar'][$tabela], true);
        $incluir = $atualizar = 0;
        $amostra = [];
        foreach ($origem as $chave) {
            $existe = isset($destino[$chave]);
            $existe ? $atualizar++ : $incluir++;
            if (count($amostra) < 10) {
                $amostra[] = ['chave' => $chave, 'acao' => $existe ? 'Atualizar' : 'Incluir'];
            }
        }
        $resumo['tabelas'][$tabela] = ['incluir' => $incluir, 'atualizar' => $atualizar,
            'sem_acao' => count($destino) - $atualizar, 'amostra' => $amostra];
    }
    return $resumo;
}
