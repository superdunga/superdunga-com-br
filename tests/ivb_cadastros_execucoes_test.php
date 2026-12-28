<?php
require_once __DIR__.'/../modulos/fechamentodecaixa/ivb_cadastros_execucoes.php';
function checkCad($b) { if (!$b) { throw new Exception('Falha na fila de cadastros'); } }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->sqliteCreateFunction('UTC_TIMESTAMP',static function(){ return gmdate('Y-m-d H:i:s'); });
$db->exec('CREATE TABLE ivb_cadastros_execucoes (id TEXT PRIMARY KEY,empresa INT,chave TEXT,ativo INT,modo TEXT,operador INT,etapa TEXT,contexto TEXT,plano TEXT,assinatura TEXT,quantidade INT,tabelas TEXT,detalhe TEXT,inicio TEXT,alterado TEXT, UNIQUE(empresa,ativo),UNIQUE(empresa,chave))');
$db->exec('CREATE TABLE ivb_cadastros_eventos (empresa INT,lote TEXT,evento TEXT,recibo TEXT,em TEXT)');
$db->exec('CREATE TABLE ivb_cadastros_partes (empresa INT,lote TEXT,indice INT,assinatura TEXT,tamanho INT,partes INT,trecho BLOB, PRIMARY KEY(empresa,lote,indice))');
$db->exec("INSERT INTO ivb_cadastros_execucoes(id,empresa,ativo,modo,etapa,contexto,quantidade) VALUES('job',1,1,'manual','preparar','{}',0)");
checkCad(ivbCadExecHoraBrasilia('2026-12-03 20:44:25') === '03/12/2026 17:44:25');
checkCad(ivbCadExecHoraBrasilia('2026-12-04 01:30:00') === '03/12/2026 22:30:00');
checkCad(ivbCadExecHistorico($db,2,true) === []);
$estadoPreparar = ivbCadExecEstadoHistorico(ivbCadExecHistorico($db,1,true)[0]);
checkCad($estadoPreparar['em_andamento']);
$run=static function($lado,$r)use($db){return ivbCadExecPasso($db,1,$lado,$r);};
$claim=['acao'=>'retirar'];
checkCad($run('auxiliar',$claim)['pedido']===null);
checkCad($run('principal',$claim)['pedido']['etapa']==='preparar');
checkCad($run('principal',$claim)['pedido']===null);
$plano='[{"tabela":"EST004","acao":"upsert"}]';
$r=['acao'=>'confirmar','id'=>'job','etapa'=>'preparar','ok'=>true,'plano'=>$plano];
checkCad($run('principal',$r)['ok']);
checkCad($run('principal',$r)['ok']);
checkCad($run('auxiliar',$claim)['pedido']['etapa']==='aplicar');
checkCad($run('auxiliar',$claim)['pedido']===null);
$r=['acao'=>'confirmar','id'=>'job','etapa'=>'aplicar','ok'=>true,'prova'=>hash('sha256',$plano)];
checkCad($run('auxiliar',$r)['ok']);
checkCad($run('principal',$claim)['pedido']['etapa']==='marcar');
$r['etapa']='marcar';
checkCad($run('principal',$r)['ok']);
checkCad($run('principal',$r)['ok']);
checkCad($db->query("SELECT etapa FROM ivb_cadastros_execucoes")->fetchColumn()==='concluido');
$estadoConcluido = ivbCadExecEstadoHistorico(ivbCadExecHistorico($db,1,true)[0]);
checkCad(!$estadoConcluido['em_andamento'] && $estadoConcluido['versao'] !== $estadoPreparar['versao']);
checkCad((int)$db->query('SELECT COUNT(*) FROM ivb_cadastros_eventos')->fetchColumn()===6);
checkCad(strpos(ivbCadExecHistorico($db,1,true)[0]['detalhe'],'Sem comprovante')!==false);
$db->exec('CREATE TABLE fechamento_ivb_config (empresa_id INT,parametros TEXT)');
putenv('IVB_E1_CADASTROS_EXECUCAO=S');
putenv('IVB_E1_CADASTROS_AUTO=S'); // A configuracao antiga nao pode iniciar um lote.
$filaOciosa=static function($lotes,$eventos)use($db,$run,$claim) {
    foreach (['principal','auxiliar','principal','auxiliar'] as $lado) {
        checkCad($run($lado,$claim)['pedido']===null);
    }
    checkCad((int)$db->query('SELECT COUNT(*) FROM ivb_cadastros_execucoes')->fetchColumn()===$lotes);
    checkCad((int)$db->query('SELECT COUNT(*) FROM ivb_cadastros_eventos')->fetchColumn()===$eventos);
};
$manual = str_repeat('a', 32);
checkCad(!ivbCadExecAbrir($db,1,$manual,0));
checkCad(!ivbCadExecAbrir($db,1,'',7));
$filaOciosa(1,6);
checkCad(ivbCadExecAbrir($db,1,$manual,7));
checkCad(!ivbCadExecAbrir($db,1,str_repeat('b', 32),7));
checkCad(!ivbCadExecAbrir($db,1,$manual,7));
$job=$db->query('SELECT id,modo,chave,operador FROM ivb_cadastros_execucoes WHERE ativo=1')->fetch(PDO::FETCH_ASSOC);
$id=$job['id'];
checkCad($job['modo']==='manual' && $job['chave']==='m:'.$manual && (int)$job['operador']===7);
$pedido=$run('principal',$claim)['pedido'];
checkCad($pedido['id']===$id && !array_key_exists('esperados',$pedido['contexto']) && $pedido['contexto']['config']['IntegraCadastros']==='S');
$run('principal',['acao'=>'confirmar','id'=>$id,'etapa'=>'preparar','ok'=>true,'plano'=>'[]']);
checkCad(!ivbCadExecAbrir($db,1,$manual,7));
$filaOciosa(2,8);
$db->exec("INSERT INTO ivb_cadastros_execucoes(id,empresa,ativo,modo,etapa) VALUES('legado',1,1,'automatico','aplicar')");
$filaOciosa(3,8);
checkCad($db->query("SELECT etapa FROM ivb_cadastros_execucoes WHERE id='legado'")->fetchColumn()==='aplicar');
echo "OK: fila exclusivamente manual, sem previa, entrega unica, recibos repetidos e historico preservado.\n";

foreach ([3,2] as $campos) {
    $idTeste="teste$campos";
    $db->exec("INSERT INTO ivb_cadastros_execucoes(id,empresa,ativo,modo,etapa,contexto,quantidade)
        VALUES('$idTeste',9,1,'manual','preparar','{}',0)");
    $teste=static function($lado,$msg)use($db){return ivbCadExecPasso($db,9,$lado,$msg);};
    $teste('principal',$claim);
    $dados='[{"tabela":"EST004","acao":"upsert","chave":{"EMPRESA":1,"CODPRODUTO":"004434"},"campos":{"NCM":"02071423","REGSTAMP":null,"REGIMPORT":"N","REGDISAB":"S"}}]';
    $base=['acao'=>'confirmar','id'=>$idTeste,'ok'=>true];
    $teste('principal',$base+['etapa'=>'preparar','plano'=>$dados]);
    $teste('auxiliar',$claim);
    $base['prova']=hash('sha256',$dados);
    $msgTeste=$base+['etapa'=>'aplicar','conferencia'=>['registros'=>1,'campos'=>$campos,'controles'=>6-$campos]];
    checkCad($teste('auxiliar',$msgTeste)['ok'] && $teste('auxiliar',$msgTeste)['ok']);
    $marcar=$teste('principal',$claim)['pedido'];
    if ($campos===3) {
        checkCad($marcar['etapa']==='marcar');
        $teste('principal',$base+['etapa'=>'marcar']);
        checkCad(strpos(ivbCadExecHistorico($db,9,true)[0]['detalhe'],'1/1 registros conferidos, 3 campos')!==false);
    } else {
        checkCad($marcar===null && ivbCadExecHistorico($db,9)[1]['etapa']==='conferencia');
    }
}

// Optional fixture from the actual Python serializer; never use a real plan here.
if (($argv[1]??null)==='--blocos') {
    $db->exec("INSERT INTO ivb_cadastros_execucoes(id,empresa,ativo,modo,etapa,contexto,quantidade)
        VALUES('grande',2,1,'manual','preparar','{}',0)");
    $passo=static function($lado,$msg)use($db){return ivbCadExecPasso($db,2,$lado,$msg);};
    checkCad($passo('principal',$claim)['pedido']['blocos_v1']);
    foreach(json_decode(stream_get_contents(STDIN),true) as $m) {
        checkCad($passo('auxiliar',$claim)['pedido']===null);
        $confirmar=['acao'=>'confirmar']+$m;
        checkCad($passo('principal',$confirmar)['ok']);
        checkCad($passo('principal',$confirmar)['ok']);
    }
    $codigos=[];
    for ($i=1;$i<=7;$i++) {
        $p=$passo('auxiliar',$claim)['pedido'];
        checkCad($p['contexto']['serie']['atual']===$i && $p['id']==='grande');
        checkCad($passo('auxiliar',$claim)['pedido']===null);
        foreach(json_decode($p['plano'],true) as $op) $codigos[]=(int)$op['chave']['CODPRODUTO'];
        $msg=['acao'=>'confirmar','id'=>'grande','etapa'=>'aplicar','ok'=>true,'prova'=>hash('sha256',$p['plano'])];
        $itens=json_decode($p['plano'],true);
        $conf=['registros'=>count($itens),'campos'=>array_sum(array_map(static function($item){
            return count($item['chave'])+count($item['campos']??[]);
        },$itens))];
        checkCad($passo('auxiliar',$msg+['conferencia'=>$conf])['ok']);
        checkCad($passo('principal',$claim)['pedido']['plano']===$p['plano']);
        $msg['etapa']='marcar';
        if ($i===2) $msg['resumo_marcacao']=['pendentes'=>1,'ja_marcados'=>0];
        checkCad($passo('principal',$msg)['ok'] && $passo('principal',$msg)['ok']);
    }
    $fim=ivbCadExecHistorico($db,2,true)[0];
    checkCad($codigos===range(0,1351) && (int)$fim['quantidade']===1352 && $fim['etapa']==='concluido');
    checkCad(strpos($fim['detalhe'],'Mantidos em N: 1')!==false);
    checkCad(strpos($fim['detalhe'],'1352/1352 registros conferidos')!==false);
    checkCad((int)$db->query("SELECT COUNT(*) FROM ivb_cadastros_partes WHERE empresa=2")->fetchColumn()===0);
    echo "1352 OK\n";
}
if (($argv[1]??null)==='--partes-sinteticas') {
    $msgs=json_decode(stream_get_contents(STDIN),true);
    $fim=array_pop($msgs);
    checkCad(count($msgs)>1 && $fim['id']==='job-sintetico');
    $db->exec("INSERT INTO ivb_cadastros_execucoes(id,empresa,ativo,modo,etapa,contexto,quantidade)
        VALUES('job-sintetico',2,1,'manual','preparar_retirado','{}',0)");
    $call=static function($msg,$lado='principal',$empresa=2)use($db) {
        return ivbCadExecPasso($db,$empresa,$lado,['acao'=>'confirmar']+$msg);
    };
    $rejeita=static function($acao) {
        try { $acao(); } catch (DomainException $e) { return; }
        throw new Exception('Deveria rejeitar o recibo.');
    };
    $rejeita(function()use($call,$msgs){$call($msgs[0],'auxiliar');});
    $rejeita(function()use($call,$msgs){$call($msgs[0],'principal',1);});
    $primeira=array_shift($msgs);
    foreach (array_reverse($msgs) as $msg) {
        checkCad($call($msg)['indice']===$msg['indice']);
        checkCad($call($msg)['indice']===$msg['indice']);
    }
    $rejeita(function()use($call,$fim){$call($fim);});
    checkCad(ivbCadExecPasso($db,2,'auxiliar',['acao'=>'retirar'])['pedido']===null);
    $aviso=['id'=>$fim['id'],'etapa'=>'preparar','aviso'=>'HTTP 413; tentativa 1; parte 0'];
    checkCad($call($aviso)['ok'] && $call($aviso)['ok']);
    checkCad($db->query('SELECT etapa FROM ivb_cadastros_execucoes WHERE empresa=2')->fetchColumn()==='preparar_retirado');
    $trocada=$msgs[0]; $trocada['trecho'].='x';
    $rejeita(function()use($call,$trocada){$call($trocada);});
    $trocada=$primeira; $trocada['hash']=str_repeat('0',64);
    $rejeita(function()use($call,$trocada){$call($trocada);});
    // Same manifest, bad aggregate hash must never release an auxiliary write.
    $db->exec("UPDATE ivb_cadastros_partes SET trecho='X'||substr(CAST(trecho AS BLOB),2) WHERE indice=1");
    $call($primeira);
    $rejeita(function()use($call,$fim){$call($fim);});
    $db->prepare('UPDATE ivb_cadastros_partes SET trecho=? WHERE indice=1')->execute([$msgs[0]['trecho']]);
    checkCad($call($fim)['ok'] && $call($fim)['ok']);
    checkCad((int)$db->query('SELECT COUNT(*) FROM ivb_cadastros_partes')->fetchColumn()===0);
    $pedido=ivbCadExecPasso($db,2,'auxiliar',$claim)['pedido'];
    checkCad($pedido['assinatura']===$fim['hash'] && hash('sha256',$pedido['plano'])===$fim['hash']);
    checkCad(count(json_decode($pedido['plano'],true))===539);
    checkCad(ivbCadExecPasso($db,2,'auxiliar',$claim)['pedido']===null);
    $prova=['id'=>$fim['id'],'etapa'=>'aplicar','ok'=>true,'prova'=>$fim['hash']];
    checkCad($call($prova,'auxiliar')['ok'] && $call($prova,'auxiliar')['ok']);
    checkCad(ivbCadExecPasso($db,2,'principal',$claim)['pedido']['etapa']==='marcar');
    checkCad(ivbCadExecPasso($db,2,'principal',$claim)['pedido']===null);
    $prova['etapa']='marcar';
    checkCad($call($prova)['ok'] && $call($prova)['ok'] && $call($fim)['ok']);
    checkCad((int)$db->query("SELECT COUNT(*) FROM ivb_cadastros_eventos WHERE empresa=2")->fetchColumn()===6);
    echo "OK: 539 ficticios, hash integral, retirada unica por lado; sem Firebird.\n";
}
