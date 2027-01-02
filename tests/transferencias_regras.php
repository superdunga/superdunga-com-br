<?php
require_once __DIR__.'/config/transferencias_recebiveis.php';
$regras=regrasCreditosListar($p,1);
$casos=[
    ['CIELO_API_COMERCIAL',2,30,'Cielo Vendas Crédito','data'],
    ['CIELO_API_OUTROS',14,29,'Cielo Vendas Crédito','data'],
    ['CIELO_API_COMERCIAL',3,30,'Cielo Vendas Débito','bandeira'],
    ['CIELO_API_OUTROS',6,29,'Cielo Vendas Débito','bandeira'],
    ['CIELO_API_COMERCIAL',12,30,'26/12 11:35 58742902000183 teste','individual'],
    ['CIELO_API_OUTROS',7,29,'26/12 11:35 26732639000155 teste','individual'],
    ['ALELO_EDI_COMERCIAL',15,30,'Depósito ALELO S.A. 123','data'],
    ['BB_PIX_COMERCIAL',12,30,'','individual'],
    ['BB_PIX_OUTROS',7,29,'','individual'],
    ['PAGSEGURO_PIX',7,15,'Pix recebido - teste','individual'],
    ['SIPAG_PIX_COMERCIAL',12,22,'PIX RECEBIDO - OUTRA','individual'],
    ['SIPAG_PIX_OUTROS',7,18,'TRANSF.RECEBIDA - PIX 1','individual']
];
foreach ($casos as list($o,$cm,$conta,$h,$modo)) {
    $r=['origem'=>$o,'CMCONTADOR'=>$cm,'data_prevista'=>'2026-12-26','data_venda'=>'2026-12-26 11:30:59',
        'id_transacao'=>'00123','recebimento_id'=>1,'bandeira'=>'Visa','valido'=>true,'liquido'=>'10.00',
        'taxa'=>0,'contabaixa'=>$conta,'containterm'=>$conta===30 ? 33 : ($conta===29 ? 12 : null)];
    $e=['id'=>40,'cbcontador'=>$conta,'valor'=>'10.0000','historico'=>$h,'documento'=>'00123',
        'data_movimento'=>strpos($h,'26/12')===0 ? '2026-12-28' : '2026-12-26'];
    $ver=function($itens,$creditos,$n) use ($regras,$o,$cm) {
        if (count(trPlano($regras,$itens,$creditos))!==$n) throw new RuntimeException($o.' '.$cm);
    };
    $ver([$r],[$e],1);
    $ver([$r],[$e,['id'=>41]+$e],0);
    $ver([$r],[['cbcontador'=>99]+$e],0);
    $ver([$r],[['valor'=>'10.01']+$e],0);
    $ver([$r],[['documento'=>'123','historico'=>'26/12 11:38 00000000000000']+$e],0);
    if ($modo!=='individual') {
        $segundo=['recebimento_id'=>2]+$r;
        $ver([$r,$segundo],[['valor'=>'20']+$e],1);
        $ver([$r,['valido'=>false,'liquido'=>0]+$segundo],[$e],0);
        $ver([$r,['bandeira'=>'Elo']+$segundo],[['valor'=>'20']+$e],$modo==='data'?1:0);
    } else {
        $ver([$r,['recebimento_id'=>2]+$r],[$e],0);
    }
}
echo '12 OK';
