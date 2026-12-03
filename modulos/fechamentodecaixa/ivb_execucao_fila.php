<?php
require_once __DIR__ . '/ivb_acesso.php';

const IVB_EXECUCAO_LIMITE = 256 * 1024;

function ivbExecucaoDisponivel(int $empresa = 1): bool
{
    return ivbEmpresaEnv($empresa, 'IVB_EXECUCAO_HOMOLOGACAO') === 'S'
        && in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['on', '1'], true);
}

function ivbExecucaoIntegrarDisponivel(int $empresa): bool
{
    return ivbExecucaoDisponivel($empresa) && ivbEmpresaEnv($empresa, 'IVB_EXECUCAO_INTEGRAR_VENDAS') === 'S';
}

function ivbExecucaoId($valor): bool
{
    return is_string($valor) && preg_match('/^[a-f0-9]{32}$/D', $valor) === 1;
}

function ivbExecucaoLerCorpo(): ?array
{
    $texto = file_get_contents('php://input', false, null, 0, IVB_EXECUCAO_LIMITE + 1);
    $dados = is_string($texto) && strlen($texto) <= IVB_EXECUCAO_LIMITE ? json_decode($texto, true, 24) : null;
    return is_array($dados) ? $dados : null;
}

function ivbExecucaoFila(callable $operacao, int $empresa = 1): array
{
    $config = ivbEmpresaPasta($empresa, 'homologacao', 'IVB_EXECUCAO_FILA_DIR');
    $dir = $config !== '' ? realpath($config) : false;
    $web = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $app = realpath(__DIR__ . '/../..');
    $normalizar = static function (string $p): string {
        $p = rtrim(str_replace('\\', '/', $p), '/') . '/';
        return PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p;
    };
    if (!$dir || !$web || !$app || !is_dir($dir) || !is_writable($dir)
        || strpos($normalizar($dir), $normalizar($web)) === 0
        || strpos($normalizar($dir), $normalizar($app)) === 0) {
        throw new RuntimeException('Diretorio privado da fila nao configurado.');
    }
    $lock = fopen($dir . '/execucao.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        if ($lock) {
            fclose($lock);
        }
        throw new RuntimeException('Fila bloqueada.');
    }
    try {
        $path = $dir . '/execucao.json';
        $estado = ['empresa' => $empresa, 'pedidos' => [], 'ativo' => null, 'ultima_preparacao' => null];
        if (is_file($path)) {
            $estado = json_decode((string)file_get_contents($path), true, 32);
            if (!is_array($estado['pedidos'] ?? null) || ($estado['empresa'] ?? 1) !== $empresa || !array_key_exists('ativo', $estado)
                || !array_key_exists('ultima_preparacao', $estado)) {
                throw new RuntimeException('Estado da fila invalido.');
            }
        }
        $anterior = $estado;
        $resposta = $operacao($estado);
        if ($estado !== $anterior) {
            $json = json_encode($estado, JSON_UNESCAPED_UNICODE);
            $tmp = tempnam($dir, 'exec-');
            if ($tmp === false) {
                throw new RuntimeException('Fila nao gravada.');
            }
            try {
                if (!is_string($json) || realpath(dirname($tmp)) !== $dir || file_put_contents($tmp, $json) !== strlen($json)
                    || !rename($tmp, $path)) {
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
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function ivbExecucaoPedir(array &$estado, int $usuario, array $dados): array
{
    $id = $dados['id'] ?? null;
    $tipo = $dados['tipo'] ?? null;
    $porPeriodo = in_array($tipo, ['preparar', 'integrar'], true);
    $parametro = $porPeriodo ? 'fim' : 'preparacao';
    if ($usuario < 1 || !ivbExecucaoId($id) || !in_array($tipo, ['preparar', 'integrar', 'validar', 'confirmar'], true)
        || count($dados) !== ($tipo === 'validar' ? 4 : 3) || !is_string($dados[$parametro] ?? null)) {
        return [400, ['erro' => 'Comando invalido.']];
    }
    $trocas = $dados['trocas'] ?? [];
    if ($tipo === 'validar' && !ivbExecucaoTrocasValidas($trocas)) {
        return [422, ['erro' => 'Escolhas de substituicao invalidas.']];
    }
    $valor = $dados[$parametro];
    $existente = $estado['pedidos'][$id] ?? null;
    if ($existente) {
        return $existente['usuario'] === $usuario && $existente['tipo'] === $tipo
            && $existente['entrada'] === $valor && ($existente['trocas'] ?? []) === $trocas
            ? [202, ['id' => $id]] : [409, ['erro' => 'Identificador ja usado.']];
    }
    if ($estado['ativo'] !== null || count($estado['pedidos']) >= 128) {
        return [409, ['erro' => 'Fila ocupada ou aguardando revisao.']];
    }
    $pedido = ['id' => $id, 'usuario' => $usuario, 'tipo' => $tipo, 'entrada' => $valor,
        'situacao' => 'pendente', 'criado_em' => gmdate(DATE_ATOM)];
    if ($porPeriodo) {
        $data = DateTimeImmutable::createFromFormat('!Y-m-d', $valor, new DateTimeZone('America/Sao_Paulo'));
        $hoje = new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo'));
        if (!$data || $data->format('Y-m-d') !== $valor || $data > $hoje) {
            return [422, ['erro' => 'Data final invalida.']];
        }
        $pedido['fim'] = $valor;
        $estado['ultima_preparacao'] = null;
    } else {
        $anterior = ivbExecucaoId($valor) ? ($estado['pedidos'][$valor] ?? null) : null;
        if ($valor !== $estado['ultima_preparacao'] || !$anterior || $anterior['usuario'] !== $usuario
            || !ivbExecucaoId($anterior['resultado']['lote_id'] ?? null)
            || ($tipo === 'confirmar' && $anterior['resultado']['situacao'] !== 'aguardando_confirmacao_das_vendas')) {
            return [409, ['erro' => 'Gere uma nova preparacao antes de confirmar.']];
        }
        if ($tipo === 'validar') {
            $permitidas = [];
            foreach (($anterior['resultado']['divergencias'] ?? []) as $opcao) {
                $permitidas[$opcao['venda'] . ':' . $opcao['produto']] = true;
            }
            foreach ($trocas as $t) {
                if (!isset($permitidas[$t['venda'] . ':' . $t['produto']])) {
                    return [422, ['erro' => 'Escolha fora das pendencias deste lote.']];
                }
            }
        }
        $pedido['lote_id'] = $anterior['resultado']['lote_id'];
        $pedido['relatorio_gerado_em'] = $anterior['resultado']['relatorio_gerado_em'];
        if ($tipo === 'validar') {
            $pedido['trocas'] = $trocas;
        }
        $estado['ultima_preparacao'] = null;
    }
    $estado['pedidos'][$id] = $pedido;
    $estado['ativo'] = $id;
    return [202, ['id' => $id]];
}

function ivbExecucaoTrocasValidas($trocas): bool
{
    if (!is_array($trocas) || !$trocas || count($trocas) > 250 || array_keys($trocas) !== range(0, count($trocas) - 1)) {
        return false;
    }
    $itens = [];
    foreach ($trocas as $t) {
        if (!is_array($t) || count($t) !== 3 || !is_int($t['venda'] ?? null) || $t['venda'] < 1
            || !is_string($t['produto'] ?? null) || !is_string($t['substituto'] ?? null)
            || !preg_match('/^[A-Za-z0-9_.-]{1,30}$/D', $t['produto'])
            || !preg_match('/^[A-Za-z0-9_.-]{1,30}$/D', $t['substituto'])
            || $t['produto'] === $t['substituto']) {
            return false;
        }
        $chave = $t['venda'] . ':' . $t['produto'];
        if (isset($itens[$chave])) {
            return false;
        }
        $itens[$chave] = true;
    }
    return true;
}

function ivbExecucaoStatus(array $estado, int $usuario, ?string $id): array
{
    if ($id === null) {
        foreach (array_reverse($estado['pedidos']) as $pedido) {
            if ($pedido['usuario'] === $usuario) {
                return ivbExecucaoStatus($estado, $usuario, $pedido['id']);
            }
        }
        return [200, ['situacao' => 'sem_pedidos']];
    }
    $p = $estado['pedidos'][$id] ?? null;
    if (!$p || $p['usuario'] !== $usuario) {
        return [404, ['erro' => 'Pedido indisponivel.']];
    }
    $atual = $estado['ultima_preparacao'] === $id && $estado['ativo'] === null;
    return [200, ['confirmavel' => $atual && $p['resultado']['situacao'] === 'aguardando_confirmacao_das_vendas',
        'revisavel' => $atual && !empty($p['resultado']['divergencias'])]
        + array_intersect_key($p, array_flip(['id', 'tipo', 'situacao', 'resultado']))];
}

function ivbExecucaoRetirar(array &$estado): array
{
    $id = $estado['ativo'];
    if ($id === null || $estado['pedidos'][$id]['situacao'] !== 'pendente') {
        return [200, ['pedido' => null]];
    }
    $p = &$estado['pedidos'][$id];
    $p['situacao'] = 'executando';
    $p['retirado_em'] = gmdate(DATE_ATOM);
    return [200, ['pedido' => ['empresa' => $estado['empresa'] ?? 1, 'gravacao_producao' => false]
        + array_intersect_key($p, array_flip(['id', 'tipo', 'fim', 'lote_id', 'relatorio_gerado_em', 'trocas']))]];
}

function ivbExecucaoConcluir(array &$estado, array $dados): array
{
    $id = $dados['id'] ?? null;
    $resultado = $dados['resultado'] ?? null;
    if (!ivbExecucaoId($id) || !is_array($resultado) || ($resultado['empresa'] ?? null) !== ($estado['empresa'] ?? 1)
        || ($resultado['gravacao_producao'] ?? null) !== false
        || !is_string($resultado['situacao'] ?? null)) {
        return [422, ['erro' => 'Resultado invalido.']];
    }
    $p = $estado['pedidos'][$id] ?? null;
    if ($p && isset($p['resultado'])) {
        return $p['resultado'] === $resultado ? [200, ['ok' => true]] : [409, ['erro' => 'Resultado ja registrado.']];
    }
    if ($estado['ativo'] !== $id || !$p || $p['situacao'] !== 'executando') {
        return [409, ['erro' => 'Pedido nao retirado.']];
    }
    $revisavel = $p['tipo'] !== 'confirmar'
        && in_array($resultado['situacao'], ['aguardando_confirmacao_das_vendas', 'sem_vendas_aptas'], true);
    if (($revisavel && (!ivbExecucaoId($resultado['lote_id'] ?? null)
            || !is_string($resultado['relatorio_gerado_em'] ?? null) || strlen($resultado['relatorio_gerado_em']) > 64))
        || (!$revisavel && (isset($resultado['lote_id']) || isset($resultado['relatorio_gerado_em'])))) {
        return [422, ['erro' => 'Resultado de preparacao invalido.']];
    }
    $situacoesPorTipo = [
        'preparar' => ['aguardando_confirmacao_das_vendas', 'sem_vendas_aptas', 'sem_vendas_pendentes', 'entradas_pendentes'],
        'integrar' => ['aguardando_confirmacao_das_vendas', 'sem_vendas_aptas', 'sem_vendas_pendentes', 'concluido_em_homologacao'],
        'validar' => ['aguardando_confirmacao_das_vendas', 'sem_vendas_aptas', 'revisao_recusada'],
    ];
    $validas = $situacoesPorTipo[$p['tipo']] ?? ['concluido_em_homologacao'];
    if (!in_array($resultado['situacao'], array_merge($validas, ['inconclusivo']), true)) {
        return [422, ['erro' => 'Situacao invalida para este comando.']];
    }
    $seguro = $resultado['situacao'] !== 'inconclusivo';
    $estado['pedidos'][$id]['situacao'] = $seguro ? 'concluido' : 'inconclusivo';
    $estado['pedidos'][$id]['resultado'] = $resultado;
    $estado['pedidos'][$id]['concluido_em'] = gmdate(DATE_ATOM);
    if ($seguro) {
        $estado['ativo'] = null;
        $estado['ultima_preparacao'] = $revisavel ? $id : null;
    }
    return [200, ['ok' => true]];
}
