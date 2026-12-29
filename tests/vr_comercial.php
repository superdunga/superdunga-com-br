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
$r = vrExtratoComercial($argv[2], 'zip');
conferirVR($v['tipo']==='vendas' && $r['tipo']==='reembolsos', 'Layout');
$guias = $r['linhas'];
conferirVR(count($guias)===1 && $guias[0]['centavos']===3295 && $guias[0]['taxa']===119 && $guias[0]['liquido']===3176, 'Guia');
$direta = vrConferirGuias($pdo, $guias);
conferirVR($direta[0]['criar'] && vrAplicarGuias($pdo, $direta, 'refund.zip') === [1,0], 'Guia sem venda');
$registro = $pdo->query('SELECT * FROM armazem_conciliacao_recebimentos')->fetch();
conferirVR($registro['data_venda']==='2026-12-24 00:00:00' && $registro['CMCONTADOR']==15
    && $registro['data_prevista']==='2027-01-08' && $registro['valor_bruto']==32.95 && $registro['valor_desconto']==1.19
    && $registro['valor_liquido']==31.76 && $registro['autorizacao']===null && $registro['data_recebimento']===null, 'Guia direta');
conferirVR(vrAplicarGuias($pdo,vrConferirGuias($pdo,$guias),'outra.zip')===[0,0], 'Guia repetida');
try {
    vrImportarComercial($pdo,$v['linhas'],'sales.zip');
    throw new LogicException('Venda após guia não bloqueada');
} catch (RuntimeException $e) {
    conferirVR(strpos($e->getMessage(), 'Já existe guia') === 0, 'Bloqueio');
}
conferirVR($pdo->query('SELECT COUNT(*) FROM armazem_conciliacao_recebimentos')->fetchColumn()==1,'Sem duplicidade');
$pdo->exec('DELETE FROM armazem_conciliacao_recebimentos');
conferirVR(vrImportarComercial($pdo,$v['linhas'],'a.zip')===[1,0], 'Venda');
$ler = function () use ($pdo) {
    return $pdo->query('SELECT * FROM armazem_conciliacao_recebimentos')->fetchAll(PDO::FETCH_ASSOC);
};
$linha = $ler()[0];
conferirVR($linha['CMCONTADOR']==15 && $linha['data_prevista']==='2027-01-08' && $linha['valor_liquido']==31.76
    && $linha['valor_desconto']==1.19 && $linha['valor_bruto']==32.95, 'Previsão');
conferirVR(vrAplicarGuias($pdo,vrConferirGuias($pdo,$guias),'refund.zip')===[0,1], 'Vínculo');
conferirVR(vrAplicarGuias($pdo,vrConferirGuias($pdo,$guias),'refund.zip')===[0,0], 'Repetição');
conferirVR(strpos($ler()[0]['descricao'],$guias[0]['numero'])!==false && $ler()[0]['data_recebimento']===null,'Sem baixa');
$guias[0]['prevista']='2027-01-12';
$guias[0]['taxa']=120;
$guias[0]['liquido']=3175;
vrAplicarGuias($pdo,vrConferirGuias($pdo,$guias),'refund.zip');
conferirVR(vrImportarComercial($pdo,$v['linhas'],'renomeado.zip')===[0,1], 'Duplicação');
conferirVR(count($ler())===1 && $ler()[0]['data_prevista']==='2027-01-12' && $ler()[0]['valor_liquido']==31.75,'Guia prevalece');
$guias[0]['centavos']++;
conferirVR(vrConferirGuias($pdo,$guias)[0]['motivo']!=='','Divergência');
$pdo->exec('DELETE FROM armazem_conciliacao_recebimentos');
$grupo = [];
foreach ([1000, 1000, 1295] as $i => $valor) {
    $grupo[] = ['autorizacao' => '00000'.$i, 'centavos' => $valor, 'taxa' => (int)round($valor * 0.036)] + $v['linhas'][0];
}
vrImportarComercial($pdo, $grupo, 'grupo.zip');
$guia = $r['linhas'][0];
$outra = ['numero' => '123'] + $guia;
conferirVR(vrConferirGuias($pdo, [$guia, $outra])[0]['motivo'] !== '', 'Corte ambíguo');
$plano = vrConferirGuias($pdo, [$guia]);
conferirVR(vrAplicarGuias($pdo, $plano, 'refund.zip') === [0,3], 'Rateio');
conferirVR(round(array_sum(array_column($ler(), 'valor_liquido')), 2) == 31.76, 'Líquido do grupo');
conferirVR(vrConferirGuias($pdo, [$outra])[0]['motivo'] !== '', 'Guia diferente');
echo "OK: venda, guia, previsão, duplicidade, divergência, prioridade, rateio e ambiguidade. SQLite em memória.\n";
