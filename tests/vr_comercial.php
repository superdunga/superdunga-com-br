<?php
require_once __DIR__.'/../config/importacao_vr.php';
function conferirVR($ok, string $motivo): void {
    if (!$ok) throw new RuntimeException($motivo);
}
if (PHP_SAPI !== 'cli' || $argc !== 3) exit("Uso: php tests/vr_comercial.php vendas.zip reembolsos.zip\n");
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE armazem_conciliacao_recebimentos (
    id INTEGER PRIMARY KEY,empresa_id, origem, CMCONTADOR, data_venda, data_prevista, valor_bruto NUMERIC,
    valor_desconto NUMERIC, valor_liquido NUMERIC, identificador UNIQUE, autorizacao, numero_estabelecimento,
    id_transacao, arquivo_origem, descricao, pagador, parcela, total_parcelas, status, tipo_operacao, bandeira,data_recebimento)");
$v = vrExtratoComercial($argv[1], 'zip');
try {
    vrExtratoComercial($argv[2], 'zip');
    throw new LogicException('Reembolso aceito indevidamente');
} catch (RuntimeException $e) {
    conferirVR(strpos($e->getMessage(), 'extrato de vendas') !== false, 'Arquivo incorreto');
}
conferirVR($v['tipo'] === 'vendas' && count($v['linhas']) === 1, 'Layout');
conferirVR(vrImportarComercial($pdo, $v['linhas'], 'vendas.zip') === [1,0], 'Venda');
$linha = $pdo->query('SELECT * FROM armazem_conciliacao_recebimentos')->fetch();
conferirVR($linha['CMCONTADOR'] == 15 && $linha['data_prevista'] === '2027-01-08'
    && $linha['data_venda'] === '2026-12-24 11:00:00' && $linha['autorizacao'] === '000001'
    && $linha['valor_liquido'] == 31.76 && $linha['valor_desconto'] == 1.19
    && $linha['valor_bruto'] == 32.95, 'Previsão');
$outra = ['autorizacao' => '000002'] + $v['linhas'][0];
conferirVR(vrImportarComercial($pdo, [$v['linhas'][0], $outra], 'novo.zip') === [1,1], 'Vendas individuais');
conferirVR(vrImportarComercial($pdo, [$outra], 'repetido.zip') === [0,1], 'Duplicidade');
conferirVR($pdo->query('SELECT COUNT(*) FROM armazem_conciliacao_recebimentos')->fetchColumn() == 2, 'Total');
echo "OK: vendas individuais, taxa, prazo, duplicidade e rejeição do ZIP de reembolsos.\n";
