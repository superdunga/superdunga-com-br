<?php
require_once __DIR__ . '/../config/modulos.php';
require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_acesso.php';

function conferirAcesso($esperado, $obtido): void
{
    if ($esperado !== $obtido) {
        throw new RuntimeException(var_export([$esperado, $obtido], true));
    }
}

// Use the real ACL queries against an isolated catalog (no project database).
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('DATABASE', static function () { return 'teste'; });
$pdo->exec("ATTACH DATABASE ':memory:' AS information_schema;
    CREATE TABLE information_schema.TABLES (TABLE_SCHEMA, TABLE_NAME);
    CREATE TABLE sistema_modulos (id INTEGER PRIMARY KEY, codigo, ativo);
    CREATE TABLE usuario_modulos (usuario_id INTEGER, modulo_id INTEGER, ativo);
    CREATE TABLE perfil_modulos (perfil, modulo_id INTEGER, ativo);
    CREATE TABLE empresa_modulos (empresa_id INTEGER, modulo_id INTEGER, ativo);
    CREATE TABLE empresas (id INTEGER);
    INSERT INTO empresas VALUES (1),(5);
    INSERT INTO information_schema.TABLES VALUES ('teste','sistema_modulos'),('teste','usuario_modulos'),
        ('teste','perfil_modulos'),('teste','empresa_modulos')");
$stmt = $pdo->prepare("INSERT INTO sistema_modulos(codigo,ativo) VALUES (?, 'S')");
foreach (sistemaModulosPadrao() as $modulo) {
    $stmt->execute([$modulo['codigo']]);
}
$pdo->exec("INSERT INTO usuario_modulos SELECT 10, id, 'S' FROM sistema_modulos
    WHERE codigo IN ('fechamento_ivb_configuracao','fechamento_ivb_cadastros')");
$comPerfil = in_array('--com-perfil', $argv, true);
if ($comPerfil) {
    $pdo->exec("INSERT INTO perfil_modulos SELECT 'OPERADOR', id, 'S' FROM sistema_modulos
        WHERE codigo IN ('fechamento_ivb_configuracao','fechamento_ivb_vendas')");
}
putenv('IVB_EMPRESAS_HABILITADAS=1');
foreach ([
    [1, 'MASTER', 9, ['configuracao', 'cadastros', 'vendas']],
    [1, 'OPERADOR', 9, $comPerfil ? ['vendas'] : []],
    [1, 'OPERADOR', 10, ['cadastros']], // Individual overrides the profile, never the role ceiling.
    [1, 'ADMIN', 10, []], [1, 'CONFERENTE', 10, []], [1, 'CONSULTA', 10, []],
    [1, 'MASTER', 0, []], [5, 'MASTER', 9, []], [5, 'OPERADOR', 10, []],
] as [$empresa, $perfil, $usuario, $esperado]) {
    $_SESSION = ['usuario_id' => $usuario, 'nivel' => $perfil];
    conferirAcesso($esperado, array_keys(ivbSecoesPermitidas($pdo, $empresa, $perfil, $usuario)));
}
conferirAcesso(!$comPerfil, moduloPerfilPermitido($pdo, 'OPERADOR', 'fechamento_caixa'));
conferirAcesso(false, moduloPerfilPermitido($pdo, 'OPERADOR', 'fechamento_metas_vendas'));
conferirAcesso(false, moduloPermitido($pdo, 5, 'fechamento_ivb_vendas', 'MASTER'));
putenv('IVB_EMPRESAS_HABILITADAS=1,5');
$pdo->exec("INSERT INTO empresa_modulos SELECT 5, id, CASE WHEN codigo='fechamento_ivb_cadastros' THEN 'N' ELSE 'S' END FROM sistema_modulos");
conferirAcesso([], ivbSecoesPermitidas($pdo, 5, 'OPERADOR', 10));
conferirAcesso(['configuracao','vendas'], array_keys(ivbSecoesPermitidas($pdo, 5, 'MASTER', 10)));

$cad = ['cadastros' => 'Cadastros'];
$ven = ['vendas' => 'Vendas'];
foreach ([
    [$cad, [], [], ''], [[], [], [], null], [$cad, ['secao' => 'configuracao'], [], null],
    [$cad, ['secao' => 'vendas'], [], null], [$cad, ['secao' => []], [], null],
    [$cad, ['previa' => 1], [], 'cadastros'], [$ven, ['previa' => 1], [], null],
    [$cad, ['homologacao' => 1], [], null], [$ven, ['homologacao' => 1], [], 'vendas'],
    [$ven, ['execucao_ivb' => 1], [], 'vendas'], [$cad, ['execucao_ivb' => 1], [], null],
    [$cad, ['secao' => 'cadastros', 'execucao_ivb' => 1], [], null],
    [$ven, [], ['abrir_previa_cadastros_https' => 1], null], [$cad, [], ['abrir_previa_cadastros_https' => 1], 'cadastros'],
    [$cad, [], ['salvar_config_ivb' => 1], null], [['configuracao'=>1], [], ['salvar_config_ivb'=>1], 'configuracao'],
    [$cad, ['secao' => 'vendas'], ['disparar_ivb_producao' => 1], null],
    [$cad, ['secao' => 'cadastros'], ['disparar_ivb_producao' => 1], 'cadastros'],
    [$ven, ['secao' => 'vendas'], ['disparar_ivb_producao' => 1], 'vendas'],
    [$cad + $ven, ['previa' => 1, 'execucao_ivb' => 1], [], null],
] as [$secoes, $query, $form, $esperado]) {
    conferirAcesso($esperado, ivbSecaoRequisitada($secoes, $query, $form));
}
echo "IVB: permissoes, empresas e acoes validadas (" . ($comPerfil ? 'perfil configurado' : 'perfil sem regras') . ").\n";
