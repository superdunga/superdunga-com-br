<?php
declare(strict_types=1);

// This snapshot is for display only. It is never an input to the executor or its queue.
function ivbHistoricoMontar(array $estado, int $empresa, int $data, array $coletas = []): array
{
    if (($estado['empresa'] ?? 1) !== $empresa || !preg_match('/^[0-9a-f]{32}$/D', $estado['id'] ?? '')
        || empty($estado['tabelas']) || !isset($estado['lados']['principal'], $estado['lados']['auxiliar'])) {
        throw new RuntimeException('Lote incompleto ou de outra empresa.');
    }
    if ($coletas) {
        foreach (['principal','auxiliar'] as $lado) {
            $c = $coletas[$lado] ?? [];
            if (($c['lado'] ?? null) !== $lado || ($c['lote'] ?? null) !== $estado['id']
                || ($c['empresa'] ?? null) !== $empresa || ($c['somente_leitura'] ?? null) !== true) {
                throw new RuntimeException('Coletas de campos nao correspondem ao lote.');
            }
        }
    }
    $res = ['empresa'=>$empresa, 'lote'=>$estado['id'], 'data'=>$data, 'comparado'=>(bool)$coletas, 'tabelas'=>[]];
    foreach ($estado['tabelas'] as $t) {
        if (!isset(IVB_CADASTROS_TABELAS[$t], $estado['lados']['principal'][$t], $estado['lados']['auxiliar'][$t])) {
            throw new RuntimeException('Cadastro ausente no manifesto.');
        }
        $destino = array_fill_keys($estado['lados']['auxiliar'][$t], true);
        $linha = ['novos'=>[], 'existentes'=>0, 'diferentes'=>[]];
        foreach ($estado['lados']['principal'][$t] as $chave) {
            if (!isset($destino[$chave])) {
                $linha['novos'][] = $chave;
                continue;
            }
            ++$linha['existentes'];
            if (!$coletas) { continue; }
            $a = $coletas['principal']['tabelas'][$t][$chave] ?? [];
            $b = $coletas['auxiliar']['tabelas'][$t][$chave] ?? [];
            if (!$a || array_diff_key($a, $b) || array_diff_key($b, $a)) {
                throw new RuntimeException('Comparacao incompleta para ' . $t . '/' . $chave);
            }
            $campos = [];
            foreach ($a as $campo => $hash) {
                if (!preg_match('/^[0-9a-f]{64}$/D', $hash) || !preg_match('/^[0-9a-f]{64}$/D', $b[$campo])) {
                    throw new RuntimeException('Assinatura de campo invalida.');
                }
                if ($hash !== $b[$campo]) { $campos[] = $campo; }
            }
            if ($campos) { $linha['diferentes'][] = ['chave'=>$chave, 'campos'=>$campos]; }
        }
        $res['tabelas'][$t] = $linha;
    }
    return $res;
}

function ivbHistoricoGravar(string $dir, array $rel): void
{
    $json = json_encode($rel);
    $tmp = tempnam($dir, 'hist-');
    try {
        if (!is_string($json) || !$tmp || realpath(dirname($tmp)) !== realpath($dir) || !chmod($tmp, 0600)
            || file_put_contents($tmp, $json) !== strlen($json)
            || !rename($tmp, $dir . '/cadastros-ultima-concluida.json')) {
            throw new RuntimeException('Falha ao guardar a ultima previa.');
        }
    } finally {
        if ($tmp && is_file($tmp)) { unlink($tmp); }
    }
}

function ivbHistoricoLer(int $empresa): ?array
{
    $pasta = ivbConectorCaminhoPadrao($empresa);
    if (!is_dir($pasta)) { return null; }
    $path = ivbConectorDiretorio($pasta, false) . '/cadastros-ultima-concluida.json';
    if (!is_file($path) || is_link($path)) { return null; }
    $raw = file_get_contents($path, false, null, 0, IVB_CADASTROS_LIMITE + 1);
    $rel = is_string($raw) && strlen($raw) <= IVB_CADASTROS_LIMITE ? json_decode($raw, true, 12) : null;
    return is_array($rel) && ($rel['empresa'] ?? null) === $empresa && isset($rel['tabelas'], $rel['lote'], $rel['data']) ? $rel : null;
}
