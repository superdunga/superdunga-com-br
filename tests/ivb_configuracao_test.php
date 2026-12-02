<?php

require __DIR__ . '/../modulos/fechamentodecaixa/ivb_configuracao.php';
require __DIR__ . '/../modulos/fechamentodecaixa/ivb_previa_fila.php';
$definicao = require __DIR__ . '/../modulos/fechamentodecaixa/ivb_parametros_armazem.php';
$grupos = $definicao['ivb'];
$padroes = $tipos = [];
foreach ($grupos as $parametros) {
    foreach ($parametros as [$chave, , $valor, $tipo]) {
        $padroes[$chave] = $valor;
        $tipos[$chave] = $tipo;
    }
}

function conferirIvb(bool $condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new RuntimeException($mensagem);
    }
}

$ajuda = array_filter($definicao['ajuda'], static function (string $texto): bool { return trim($texto) !== ''; });
conferirIvb(!array_diff_key($padroes, $ajuda) && !array_diff_key($ajuda, $padroes),
    'Cada parametro do IVB deve ter uma explicacao e cada explicacao deve corresponder a um parametro.');
$configHomologacao = ivbConfigHomologacao($grupos, [
    'ImportFuncionarios' => 'S', 'DataInicialVendas' => '2026-12-01', 'FinancNotaCompra' => 'N',
    'ClientePadrao' => '7', 'VerificarEstoque' => 'N', 'SimplesNacional' => 'S', 'senha' => 'nao exportar',
]);
conferirIvb($configHomologacao['empresa'] === 1 && $configHomologacao['gravacao_producao'] === false
    && $configHomologacao['parametros']['ImportFuncionarios'] === 'S'
    && $configHomologacao['parametros']['DataInicialVendas'] === '2026-12-01'
    && $configHomologacao['parametros']['FinancNotaCompra'] === 'N'
    && $configHomologacao['parametros']['VerificarEstoque'] === 'N'
    && $configHomologacao['parametros']['SimplesNacional'] === 'S'
    && !isset($configHomologacao['parametros']['ClientePadrao'])
    && !isset($configHomologacao['parametros']['BancoOrigem']) && !isset($configHomologacao['parametros']['senha']),
    'A homologacao so recebe os parametros aplicados, sem conexoes ou credenciais.');
foreach (['ImportProduto' => 'N', 'BancoDestino' => 'outro:/estoque.fdb',
    'ImportarVBStatusCancelado' => 'S', 'DataInicialVendas' => '2026-02-29'] as $chave => $valor) {
    try {
        ivbConfigHomologacao($grupos, [$chave => $valor]);
        throw new RuntimeException('A homologacao nao deve ignorar configuracao invalida ou nao aplicada.');
    } catch (DomainException $e) {
        conferirIvb(strpos($e->getMessage(), $chave) !== false, 'Identificar parametro bloqueado.');
    }
}

$camposDigitaveis = [
    'BancoOrigem' => 'texto', 'BancoDestino' => 'texto', 'EmpOrigem' => 'inteiro_positivo',
    'EmpDestino' => 'inteiro_positivo', 'Usuario' => 'inteiro_positivo', 'TipoVenda' => 'codigo_venda',
    'DataInicialVendas' => 'data',
    'TiposReceb' => 'lista_recebimentos', 'ClientePadrao' => 'inteiro_opcional',
    'Cadastromodificados_A_dias' => 'inteiro_nao_negativo', 'TempoVerifica' => 'inteiro_positivo',
];
conferirIvb(array_filter($tipos, static function (string $tipo): bool { return $tipo !== 'sim_nao'; }) === $camposDigitaveis,
    'Distinguir todos os campos digitaveis das chaves S/N.');
[$configComData, $errosData] = ivbConfigValidar($grupos, array_replace($padroes, ['DataInicialVendas' => '2028-02-29']));
conferirIvb(!$errosData && $configComData['DataInicialVendas'] === '2028-02-29', 'Aceitar data inicial valida.');
foreach (['', '2026-02-29', '30/11/2026', '0000-01-01'] as $dataInvalida) {
    [, $errosData] = ivbConfigValidar($grupos, array_replace($padroes, ['DataInicialVendas' => $dataInvalida]));
    conferirIvb(isset($errosData['DataInicialVendas']), 'Recusar data inicial invalida.');
}
conferirIvb(ivbConfigPrevia($grupos, ['DataInicialVendas' => '2028-02-29']) === ivbConfigPrevia($grupos, []),
    'A data inicial de vendas nao interfere na previa dos cadastros.');
[$valores, $erros] = ivbConfigValidar($grupos, $padroes + ['Chave' => 'ignorar', 'senha' => 'ignorar']);
conferirIvb($valores === $padroes && !$erros, 'Aceitar o config original sem campos extras.');
[$valoresFormulario, $errosFormulario] = ivbConfigValidarFormulario(1, $grupos,
    array_replace($padroes, ['BancoOrigem' => 'tentativa-de-troca', 'BancoDestino' => 'tentativa-de-troca']),
    ['BancoDestino' => $padroes['BancoDestino']]);
conferirIvb(!$errosFormulario && $valoresFormulario === array_replace(
    array_diff_key($padroes, array_flip(['BancoOrigem', 'BancoDestino'])),
    array_intersect_key($padroes, array_flip(['BancoOrigem', 'BancoDestino']))
), 'O formulario nao altera os enderecos dos conectores.');
foreach (array_keys($tipos, 'sim_nao', true) as $chave) {
    foreach (['S', 'N'] as $opcao) {
        [, $erros] = ivbConfigValidar($grupos, array_replace($padroes, [$chave => $opcao]));
        conferirIvb(!$erros, 'Aceitar S e N para ' . $chave . '.');
    }
    [, $erros] = ivbConfigValidar($grupos, array_replace($padroes, [$chave => 'X']));
    conferirIvb(isset($erros[$chave]), 'Recusar valor alternativo para ' . $chave . '.');
}
[$valores, $erros] = ivbConfigValidar($grupos, array_replace($padroes, [
    'TiposReceb' => '2, 3, 12', 'IntegraAuto' => 'S', 'TempoVerifica' => '45',
]));
conferirIvb(!$erros && $valores['TiposReceb'] === '2,3,12' && $valores['IntegraAuto'] === 'S'
    && $valores['TempoVerifica'] === '45', 'Normalizar a lista e manter os valores editados.');
[, $erros] = ivbConfigValidar($grupos, array_replace($padroes, [
    'EmpOrigem' => ['1'], 'TempoVerifica' => '0', 'VerificarEstoque' => 'sim',
    'TiposReceb' => '', 'BancoDestino' => "host\nDebug=S",
]));
conferirIvb(count($erros) === 5 && isset($erros['EmpOrigem'], $erros['TempoVerifica'],
    $erros['VerificarEstoque'], $erros['TiposReceb'], $erros['BancoDestino']), 'Recusar entradas invalidas.');
[, $erros] = ivbConfigValidar($grupos, array_replace($padroes, ['FiltroReceb' => 'N', 'TiposReceb' => '']));
conferirIvb(!$erros, 'Aceitar lista vazia com filtro desativado.');
[$outros, $erros] = ivbConfigValidar($grupos, array_replace($padroes, [
    'ClientePadrao' => '00042', 'TipoVenda' => 'VB', 'Cadastromodificados_A_dias' => '0',
]));
conferirIvb(!$erros && $outros['ClientePadrao'] === '00042', 'Aceitar outro tipo e preservar zeros no codigo.');
[, $erros] = ivbConfigValidar($grupos, array_replace($padroes, [
    'ClientePadrao' => '0', 'TipoVenda' => 'VENDA', 'Cadastromodificados_A_dias' => '-1',
]));
conferirIvb(count($erros) === 3 && isset($erros['ClientePadrao'], $erros['TipoVenda'],
    $erros['Cadastromodificados_A_dias']), 'Recusar codigos e numeros fora das regras.');

conferirIvb(ivbConfigPrevia($grupos, []) === [[], ''], 'Manter a previa original sem config salvo.');
[$ignorar, $bloqueio] = ivbConfigPrevia($grupos, ['ImportProduto' => 'N', 'ImportClientes' => 'N']);
conferirIvb(!$bloqueio && $ignorar === ['EST002', 'EST003', 'EST017', 'EST004', 'EST021', 'CR002'],
    'Omitir as tabelas das opcoes desativadas.');
foreach (['BancoDestino' => 'outro:/outro.fdb', 'EmpOrigem' => '2', 'IntegraCadastros' => 'N',
    'ImportFuncionarios' => 'S', 'Cadastromodificados_A_dias' => '2'] as $chave => $valor) {
    [, $bloqueio] = ivbConfigPrevia($grupos, [$chave => $valor]);
    conferirIvb($bloqueio !== '', 'Nao ignorar mudanca ainda nao suportada: ' . $chave);
}
$estado = null;
$alterar = false;
ivbPreviaPedir($estado, 100, $alterar, 7, $ignorar);
conferirIvb(ivbPreviaRetirar($estado, $alterar)[1]['pedido'] === null && $estado['situacao'] === 'falhou',
    'Agente antigo nao recebe pedido filtrado.');
ivbPreviaPedir($estado, 100, $alterar, 7, $ignorar);
$id = $estado['id'];
conferirIvb(ivbPreviaRetirar($estado, $alterar, true)[1]['ignorar'] === $ignorar, 'Agente recebe a selecao do pedido.');
$previa = ['formato' => 'superdunga-ivb-cadastros-v1', 'empresa' => 1];
conferirIvb(ivbPreviaConcluir($estado, 101, $alterar, ['id' => $id, 'previa' => $previa])[0] === 422,
    'Nao aceitar previa que nao declara o filtro aplicado.');
$previa['tabelas_ignoradas'] = $ignorar;
conferirIvb(ivbPreviaConcluir($estado, 101, $alterar, ['id' => $id, 'previa' => $previa])[0] === 200,
    'Aceitar a resposta usando os filtros salvos.');

if ($dsn = getenv('IVB_CONFIG_TEST_DSN')) {
    $pdo = new PDO($dsn, 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    conferirIvb(ivbConfigCarregar($pdo, 1) === [], 'Carregar sem tabela criada.');
    ivbConfigSalvar($pdo, 1, 7, $padroes);
    conferirIvb(ivbConfigCarregar($pdo, 1) === $padroes, 'Recarregar o config salvo.');
    ivbConfigSalvar($pdo, 1, 8, $valores);
    conferirIvb(ivbConfigCarregar($pdo, 1) === $valores, 'Atualizar o config da empresa.');
    conferirIvb(ivbConfigCarregar($pdo, 2) === [], 'Nao reaproveitar o config de outra empresa.');
    $autor = $pdo->query('SELECT atualizado_por FROM fechamento_ivb_config WHERE empresa_id = 1')->fetchColumn();
    conferirIvb((int)$autor === 8, 'Registrar o autor da edicao.');
    echo "Persistencia MySQL/MariaDB: OK\n";
}
echo "Validacao dos parametros do IVB: OK\n";
