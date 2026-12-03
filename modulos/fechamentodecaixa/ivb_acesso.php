<?php

function ivbEmpresaHabilitada(int $empresa): bool
{
    $lista = getenv('IVB_EMPRESAS_HABILITADAS');
    return $empresa > 0 && in_array((string)$empresa, explode(',', $lista === false ? '1' : $lista), true);
}

function ivbEmpresaDoConector(array $query): int
{
    $id = $query['empresa'] ?? '1'; // Existing pilot agents omit the parameter.
    return is_string($id) && preg_match('/^[1-9][0-9]{0,8}$/D', $id) ? (int)$id : 0;
}

function ivbOperadoresHabilitados(int $empresa): bool
{
    return $empresa === 1 || ivbEmpresaEnv($empresa, 'IVB_OPERADORES') === 'S';
}

function ivbEmpresaEnv(int $empresa, string $chave)
{
    if (!ivbEmpresaHabilitada($empresa)) {
        return false;
    }
    $valor = getenv('IVB_E' . $empresa . '_' . substr($chave, 4));
    return $valor === false && $empresa === 1 ? getenv($chave) : $valor;
}

function ivbEmpresaPasta(int $empresa, string $canal, string $chaveLegada, string $padraoLegado = ''): string
{
    if (!ivbEmpresaHabilitada($empresa)) {
        throw new RuntimeException('IVB indisponivel para esta empresa.');
    }
    $pai = dirname(__DIR__, 3);
    $home = basename($pai) === 'public_html' ? dirname($pai) : $pai;
    $raiz = (string)getenv('IVB_EMPRESAS_DIR') ?: $home . '/.superdunga/secrets/ivb';
    if ($empresa === 1) {
        $legado = (string)ivbEmpresaEnv(1, $chaveLegada) ?: $padraoLegado;
        if ($legado !== '') {
            // The pilot may use its existing private directories, never a tenant namespace.
            $real = realpath($legado);
            $realRaiz = realpath($raiz);
            if ($real && $realRaiz && stripos(str_replace('\\', '/', $real) . '/', rtrim(str_replace('\\', '/', $realRaiz), '/') . '/') === 0) {
                throw new RuntimeException('Diretorio legado invade o espaco multiempresa.');
            }
            return $legado;
        }
    }
    $pasta = rtrim($raiz, '/\\') . '/empresa-' . $empresa;
    $dir = $pasta . '/' . $canal;
    foreach ([$pasta, $dir] as $caminho) {
        $realPai = realpath(dirname($caminho));
        $real = realpath($caminho);
        if ($real === false || $realPai === false || is_link($caminho)
            || strcasecmp(str_replace('\\', '/', $real), str_replace('\\', '/', $realPai) . '/' . basename($caminho)) !== 0
            || (PHP_OS_FAMILY !== 'Windows' && basename($real) !== basename($caminho))) {
            throw new RuntimeException('Diretorio privado da empresa indisponivel.');
        }
    }
    return $dir;
}

function ivbSecoesPermitidas(PDO $pdo, int $empresa, string $perfil, int $usuario): array
{
    if (!ivbEmpresaHabilitada($empresa) || $usuario < 1 || $usuario !== (int)($_SESSION['usuario_id'] ?? 0)) {
        return [];
    }
    $secoes = [];
    foreach (['configuracao' => 'Configuração', 'cadastros' => 'Cadastros', 'vendas' => 'Vendas'] as $secao => $nome) {
        if (moduloPermitido($pdo, $empresa, 'fechamento_ivb_' . $secao, $perfil)) {
            $secoes[$secao] = $nome;
        }
    }
    return $secoes;
}

function ivbSecaoRequisitada(array $secoes, array $query, array $form): ?string
{
    $secao = $query['secao'] ?? '';
    if (!$secoes || !is_string($secao)) {
        return null;
    }
    // AJAX clients historically omit secao. Authorize the action itself before dispatch.
    $acoes = [];
    foreach (['previa' => 'cadastros', 'homologacao' => 'vendas', 'execucao_ivb' => 'vendas'] as $chave => $alvo) {
        if (isset($query[$chave])) {
            $acoes[] = $alvo;
        }
    }
    foreach (['salvar_config_ivb' => 'configuracao', 'abrir_previa_cadastros_https' => 'cadastros',
              'integrar_vendas_manual' => 'vendas'] as $chave => $alvo) {
        if (isset($form[$chave])) {
            $acoes[] = $alvo;
        }
    }
    if (isset($form['disparar_ivb_producao'])) {
        if (!in_array($secao, ['cadastros', 'vendas'], true)) {
            return null;
        }
        $acoes[] = $secao;
    }
    if ($acoes) {
        if (count($acoes) !== 1 || ($secao !== '' && $secao !== $acoes[0])) {
            return null;
        }
        $secao = $acoes[0];
    }
    return $secao === '' || isset($secoes[$secao]) ? $secao : null;
}
