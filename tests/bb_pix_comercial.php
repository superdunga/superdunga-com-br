<?php
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../config/importacao_bb_pix.php';

function verificarBB(bool $ok, string $caso): void
{
    if (!$ok) throw new RuntimeException($caso);
}

$ofx = file_get_contents($argv[1]);
$dados = bbPixLer($ofx, 'comercial');
$dados['arquivo'] = 'teste.ofx';
foreach (['<BANKID>1<' => '<BANKID>2<', '372-7'=>'372-8', '149747-2'=>'149747-3',
          '</BANKACCTFROM>'=>'</BANKACCTFROM><BANKACCTFROM/>'] as $de=>$para) {
    try {
        bbPixLer(str_replace($de, $para, $ofx), 'comercial');
        throw new RuntimeException('Conta aceita indevidamente');
    } catch (DomainException $e) {}
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$pdo->exec("CREATE TABLE armazem_conciliacao_recebimentos (
    empresa_id, origem, CMCONTADOR, data_venda, data_prevista, data_recebimento, valor_bruto, valor_desconto,
    valor_liquido, identificador, id_transacao, arquivo_origem, descricao, pagador, parcela, total_parcelas,
    status, tipo_operacao, bandeira, UNIQUE(empresa_id,identificador))");
$p = bbPixPrevia($pdo, $dados);
verificarBB(count($p['novos'])===5 && $p['total']===10466 && $p['ignorados']===190, 'Prévia');
echo "OFX: 5 novos, R$ 104,66; 190 ignorados. Travas de conta OK.\n";
verificarBB(bbPixConfirmar($pdo, $dados, $p['novos'])===5, 'Inclusão');
verificarBB(bbPixConfirmar($pdo, $dados, $p['novos'])===0, 'Reimportação');
verificarBB($pdo->query("SELECT COUNT(*) FROM armazem_conciliacao_recebimentos WHERE empresa_id=1 AND CMCONTADOR=12 AND origem='BB_PIX_COMERCIAL'")->fetchColumn()==5, 'CM');
$pdo->exec('DELETE FROM armazem_conciliacao_recebimentos');
$pdo->exec("INSERT INTO armazem_conciliacao_recebimentos (empresa_id,origem,CMCONTADOR,bandeira,data_venda,valor_bruto,valor_liquido)
    VALUES (1,'CIELO_API_COMERCIAL',12,'PIX','2026-12-18 08:11:15',65,64.80),
           (1,'CIELO_API_COMERCIAL',12,'PIX','2026-12-18 10:25:00',7.99,7.90),
           (1,'CIELO_API_OUTROS',7,'PIX','2026-12-18 09:22:00',12.98,12.98)");
verificarBB(bbPixPrevia($pdo, $dados)['conferir']===2, 'Cielo');
verificarBB(bbPixConfirmar($pdo, $dados, $p['novos'])===3, 'Reconferência');
echo "SQLite em memória: CM 12, reimportação e sobreposição Cielo OK.\n";

$outros = file_get_contents($argv[2]);
foreach ([[$ofx,'outros'],[$outros,'comercial']] as [$arquivo,$grupo]) {
    try {
        bbPixLer($arquivo, $grupo);
        throw new RuntimeException('Troca de conta aceita');
    } catch (DomainException $e) {}
}
$d = bbPixLer($outros, 'outros');
$d['arquivo'] = 'outros.ofx';
$p = bbPixPrevia($pdo, $d);
verificarBB(count($p['novos'])===21 && $p['total']===57455 && $p['ignorados']===262 && count($p['devolucoes'])===1, 'Prévia Outros');
$pdo->exec("INSERT INTO armazem_conciliacao_recebimentos (empresa_id,origem,CMCONTADOR,bandeira,data_venda,valor_liquido)
    VALUES (1,'CIELO_API_COMERCIAL',12,'PIX','2026-12-19 08:40:00',2.00),
           (1,'CIELO_API_OUTROS',7,'PIX','2026-12-19 11:34:00',20.90)");
verificarBB(bbPixPrevia($pdo, $d)['conferir']===1, 'Cielo Outros por data real e CM');
$pdo->exec("DELETE FROM armazem_conciliacao_recebimentos WHERE origem LIKE 'CIELO%'");
verificarBB(bbPixConfirmar($pdo, $d, $p['novos'])===21, 'Inclusão Outros');
verificarBB($pdo->query("SELECT COUNT(*) FROM armazem_conciliacao_recebimentos WHERE data_venda LIKE '2026-12-19%' AND data_recebimento='2026-12-21'")->fetchColumn()==6, 'Sábado');
verificarBB(bbPixConfirmar($pdo, $d, $p['novos'])===0, 'Reimportação Outros');
verificarBB($pdo->query("SELECT COUNT(*) FROM armazem_conciliacao_recebimentos WHERE empresa_id=1 AND CMCONTADOR=7 AND origem='BB_PIX_OUTROS'")->fetchColumn()==21, 'CM Outros');
echo "Outros: 21 novos, R$ 574,55; CM 7, reimportação e troca de contas OK.\n";

$pdo->exec("DELETE FROM armazem_conciliacao_recebimentos");
foreach (BB_PIX_CONTAS as $grupo => $regra) {
    $base = '<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>BRL</CURDEF><BANKACCTFROM>'
        . '<BANKID>1</BANKID><BRANCHID>372-7</BRANCHID><ACCTID>'.$regra['conta'].'</ACCTID></BANKACCTFROM><BANKTRANLIST>';
    $fim = '</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>';
    $pix = '<STMTTRN><NAME>Pix-Recebido QR Code</NAME><TRNTYPE>CREDIT</TRNTYPE><TRNAMT>15.90</TRNAMT>'
        . '<CHECKNUM>190840100</CHECKNUM><MEMO>19/12 08:40 12345678901</MEMO><DTPOSTED>20261221</DTPOSTED></STMTTRN>';
    $dev = '<STMTTRN><NAME>Pix-Recebimento devolvido</NAME><TRNTYPE>DEBIT</TRNTYPE><TRNAMT>-15.90</TRNAMT>'
        . '<CHECKNUM>120701</CHECKNUM><MEMO>19/12 09:12 12345678901</MEMO><DTPOSTED>20261221</DTPOSTED></STMTTRN>';
    $d = bbPixLer($base.$dev.$pix.$fim, $grupo);
    $p = bbPixPrevia($pdo, $d);
    verificarBB($p['devolvidos']===1 && !$p['novos'] && !$p['total'], 'Mesmo dia');
    verificarBB(bbPixConfirmar($pdo,$d,$d['itens'])===0, 'Bloqueio na confirmação');
    foreach (['20/12 09:12','19/12 07:00'] as $data) {
        $p = bbPixPrevia($pdo, bbPixLer($base.str_replace('19/12 09:12',$data,$dev).$pix.$fim, $grupo));
        verificarBB(count($p['novos'])===1, 'Outro dia ou anterior à venda');
    }
    $p = bbPixPrevia($pdo, bbPixLer($base.$dev.$pix.str_replace('190840100','190840101',$pix).$fim, $grupo));
    verificarBB($p['conferir']===2 && !$p['novos'], 'Devolução ambígua');
    echo "Devoluções $grupo OK\n";
}
