<?php
require_once __DIR__.'/../config/importacao_pluxee.php';
function conferirPluxee($ok, string $motivo): void {
    if (!$ok) throw new RuntimeException($motivo);
}
if (PHP_SAPI !== 'cli' || $argc !== 2) exit("Uso: php tests/pluxee_comercial.php vendas.xlsx\n");
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE armazem_conciliacao_recebimentos (
    id INTEGER PRIMARY KEY,empresa_id, origem, CMCONTADOR, data_venda, data_prevista, valor_bruto NUMERIC,
    valor_desconto NUMERIC, valor_liquido NUMERIC, identificador UNIQUE, autorizacao, numero_estabelecimento,
    id_transacao, arquivo_origem, descricao, pagador, parcela, total_parcelas, status, tipo_operacao, bandeira,data_recebimento)");
require_once __DIR__.'/../config/modulos.php';
conferirPluxee(moduloDisponivelNaEmpresa('fechamento_pluxee_comercial', 1)
    && !moduloDisponivelNaEmpresa('fechamento_pluxee_comercial', 2)
    && sistemaModuloDefinicao('fechamento_pluxee_comercial')['padrao_bloqueado'], 'Permissões');
$linhas = pluxeeLerXlsx($argv[1]);
$vendas = pluxeeVendas($linhas);
conferirPluxee(array_column($vendas, 'centavos') === [450,348] && array_column($vendas, 'taxa') === [16,13], 'Valores');
foreach ([[2,1,'00000000000000'],[13,3,'ESTORNO'],[15,6,'R$ 8,00'],[14,5,'700002'],[13,8,'31/02/2027']] as $caso) {
    $invalido = $linhas;
    $invalido[$caso[0]][$caso[1]] = $caso[2];
    try {
        pluxeeVendas($invalido);
        throw new LogicException('Aceitou alteração inválida');
    } catch (RuntimeException $e) {}
}
conferirPluxee(pluxeeImportarComercial($pdo, $vendas, 'teste.xlsx') === [2,0], 'Importação');
conferirPluxee($pdo->query('SELECT ROUND(SUM(valor_liquido),2) FROM armazem_conciliacao_recebimentos')->fetchColumn() == 7.69, 'Líquido');
conferirPluxee(pluxeeImportarComercial($pdo, $vendas, 'outro.xlsx') === [0,2], 'Repetição');
$novas = $vendas;
$novas[0]['autorizacao'] = '100001';
$novas[1]['centavos']++;
try {
    pluxeeImportarComercial($pdo, $novas, 'conflito.xlsx');
    throw new LogicException('Aceitou conflito');
} catch (RuntimeException $e) {
    conferirPluxee(strpos($e->getMessage(), 'já importada') !== false, 'Erro inesperado');
}
conferirPluxee($pdo->query('SELECT COUNT(*) FROM armazem_conciliacao_recebimentos')->fetchColumn() == 2, 'Rollback');
foreach ($pdo->query('SELECT * FROM armazem_conciliacao_recebimentos') as $r) {
    conferirPluxee($r['empresa_id'] == 1 && $r['CMCONTADOR'] == 15 && $r['origem'] === 'PLUXEE_COMERCIAL'
        && $r['data_prevista'] === '2027-01-13' && $r['data_venda'] === '2026-12-29 10:00:00', 'Dados');
}
conferirPluxee($pdo->query("SELECT COUNT(*) FROM armazem_conciliacao_recebimentos
    WHERE data_venda BETWEEN '2026-12-29 07:00:00' AND '2026-12-30 03:00:00'")->fetchColumn() == 2, 'Fechamento');
$pdo->exec("UPDATE armazem_conciliacao_recebimentos SET data_venda='2026-12-29 00:00:00',
    identificador='PLUXEE_COMERCIAL:58742902000183:2026-12-29 00:00:00:' || autorizacao");
conferirPluxee(pluxeeImportarComercial($pdo, $vendas, 'legado.xlsx') === [0,2], 'Importação anterior');
$comHora = $linhas;
$comHora[13][1] .= ' 00:00';
$comHora[14][1] .= ' 17:42:15';
conferirPluxee(array_column(pluxeeVendas($comHora), 'hora') === ['00:00:00','17:42:15'], 'Hora explícita');
foreach ([12 => 'Hora da transação', 13 => '09:25', 14 => '', 15 => ''] as $i => $hora) {
    array_splice($linhas[$i], 2, 0, [$hora]);
}
conferirPluxee(array_column(pluxeeVendas($linhas), 'hora') === ['09:25:00','10:00:00'], 'Coluna de hora');
echo "OK: Pluxee, datas, taxas, duplicidade, rollback e validações.\n";
