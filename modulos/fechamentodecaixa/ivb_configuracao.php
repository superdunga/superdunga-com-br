<?php

function ivbConfigRegras(string $tipo): array
{
    if (in_array($tipo, ['inteiro_positivo', 'inteiro_nao_negativo', 'inteiro_opcional'], true)) {
        return [
            'padrao' => '[0-9]{1,10}', 'maximo' => 10, 'obrigatorio' => $tipo !== 'inteiro_opcional',
            'entrada' => 'numeric', 'minimo' => $tipo === 'inteiro_nao_negativo' ? 0 : 1,
        ];
    }
    $regras = [
        'sim_nao' => ['padrao' => '[SN]', 'maximo' => 1, 'obrigatorio' => true, 'entrada' => 'text'],
        'lista_recebimentos' => ['padrao' => '[0-9]{1,9}(?: *, *[0-9]{1,9})*',
            'maximo' => 255, 'obrigatorio' => false, 'entrada' => 'text'],
        'codigo_venda' => ['padrao' => '[A-Z0-9]{2}', 'maximo' => 2, 'obrigatorio' => true, 'entrada' => 'text'],
        'texto' => ['padrao' => null, 'maximo' => 512, 'obrigatorio' => true, 'entrada' => 'text'],
    ];
    if (!isset($regras[$tipo])) {
        throw new LogicException('Tipo de parametro IVB desconhecido.');
    }
    return $regras[$tipo];
}

function ivbConfigValidar(array $grupos, array $entrada): array
{
    $valores = $erros = [];
    foreach ($grupos as $parametros) {
        foreach ($parametros as [$chave, $rotulo, $padrao, $tipo]) {
            $regras = ivbConfigRegras($tipo);
            $valor = is_string($entrada[$chave] ?? null) ? trim($entrada[$chave], ' ') : null;
            $valido = $valor !== null && ($valor === '' ? !$regras['obrigatorio'] : (
                strlen($valor) <= $regras['maximo']
                && preg_match('/^(?:' . ($regras['padrao'] ?? '[^\x00-\x1f\x7f]+') . ')$/uD', $valor)
                && (!isset($regras['minimo']) || ((int)$valor >= $regras['minimo'] && (int)$valor <= 2147483647))
            ));
            if ($valido && $tipo === 'lista_recebimentos') {
                $valor = str_replace(' ', '', $valor);
            }
            if (!$valido) {
                $erros[$chave] = 'Confira o valor de ' . $rotulo . '.';
            }
            $valores[$chave] = $valor ?? $padrao;
        }
    }
    if (($valores['FiltroReceb'] ?? '') === 'S' && ($valores['TiposReceb'] ?? '') === '') {
        $erros['TiposReceb'] = 'Informe as formas de recebimento quando o filtro estiver ativo.';
    }
    return [$valores, $erros];
}

function ivbConfigCarregar(PDO $pdo, int $empresaId): array
{
    try {
        $stmt = $pdo->prepare('SELECT parametros FROM fechamento_ivb_config WHERE empresa_id = ?');
        $stmt->execute([$empresaId]);
        $json = $stmt->fetchColumn();
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) === 1146) {
            return [];
        }
        throw $e;
    }
    if ($json === false) {
        return [];
    }
    $dados = json_decode($json, true, 32);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($dados)) {
        throw new RuntimeException('Configuracao IVB invalida.');
    }
    return $dados;
}

function ivbConfigPrevia(array $grupos, array $salvos): array
{
    $padroes = [];
    foreach ($grupos as $parametros) {
        foreach ($parametros as [$chave, , $valor]) {
            $padroes[$chave] = $valor;
        }
    }
    [$config, $erros] = ivbConfigValidar($grupos, array_replace($padroes, $salvos));
    if ($erros) {
        return [[], 'Os parâmetros salvos são inválidos. Confira a aba Configuração.'];
    }
    foreach (['BancoOrigem', 'BancoDestino', 'EmpOrigem', 'EmpDestino'] as $chave) {
        if ($config[$chave] !== $padroes[$chave]) {
            return [[], 'A prévia só pode consultar os bancos e empresas homologados no agente do Armazém.'];
        }
    }
    if ($config['IntegraCadastros'] === 'N') {
        return [[], 'Cadastros desativados na configuração do IVB.'];
    }
    foreach (['ImportCaixaBanco', 'ImportTipoMovimetacao', 'ImportFuncionarios', 'Cadastromodificados_A_dias'] as $chave) {
        if ($config[$chave] !== $padroes[$chave]) {
            return [[], 'A prévia ainda não aplica o parâmetro ' . $chave . '.'];
        }
    }
    $opcoes = [
        'ImportProduto' => ['EST002', 'EST003', 'EST017', 'EST004', 'EST021'],
        'ImportTributacao' => ['EST038'], 'ImportCFOP' => ['EST018'], 'ImportClientes' => ['CR002'],
        'ImportFomaPagamento' => ['REP003'], 'ImportCidade' => ['REP004'], 'ImportFornecedor' => ['CP003'],
        'ImportVendedor' => ['EST001'], 'ImportTPRecebimento' => ['CR004'], 'ImportTPPagamento' => ['CP002'],
    ];
    $ignorar = [];
    foreach ($opcoes as $chave => $tabelas) {
        if ($config[$chave] === 'N') {
            array_push($ignorar, ...$tabelas);
        }
    }
    return [$ignorar, ''];
}

function ivbConfigSalvar(PDO $pdo, int $empresaId, int $usuarioId, array $valores): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS fechamento_ivb_config (
        empresa_id INT NOT NULL PRIMARY KEY,
        parametros TEXT NOT NULL,
        atualizado_por INT NOT NULL,
        atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $stmt = $pdo->prepare('INSERT INTO fechamento_ivb_config (empresa_id, parametros, atualizado_por)
        VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE parametros = VALUES(parametros),
        atualizado_por = VALUES(atualizado_por), atualizado_em = CURRENT_TIMESTAMP');
    $json = json_encode($valores);
    if ($json === false) {
        throw new RuntimeException('Configuracao IVB invalida.');
    }
    $stmt->execute([$empresaId, $json, $usuarioId]);
}
