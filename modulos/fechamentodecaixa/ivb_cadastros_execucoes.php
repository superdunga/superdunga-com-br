<?php
require_once __DIR__ . '/ivb_configuracao.php';
require_once __DIR__ . '/ivb_acesso.php';
require_once __DIR__ . '/ivb_cadastros_partes.php';

function ivbCadExecAtivo(int $empresa): bool
{
    return ivbEmpresaEnv($empresa, 'IVB_CADASTROS_EXECUCAO') === 'S';
}

function ivbCadExecHistorico(PDO $db, int $empresa, bool $somenteUltimo = false): array
{
    $q = $db->prepare('SELECT id,inicio,alterado,modo,operador,etapa,quantidade,tabelas,detalhe
        FROM ivb_cadastros_execucoes WHERE empresa=? ORDER BY inicio DESC,id DESC LIMIT ' . ($somenteUltimo ? '1' : '100'));
    $q->execute([$empresa]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function ivbCadExecEstadoHistorico(array $linha): array
{
    return [
        'versao' => hash('sha256', serialize($linha)),
        'em_andamento' => in_array($linha['etapa'] ?? null,
            ['preparar', 'preparar_retirado', 'aplicar', 'aplicar_retirado', 'marcar', 'marcar_retirado'], true),
    ];
}

function ivbCadExecHoraBrasilia($utc): string
{
    if (!is_string($utc) || $utc === '') { return '—'; }
    // The hosting PHP timezone database still assumes Brazilian daylight saving time.
    return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('-03:00'))->format('d/m/Y H:i:s');
}

function ivbCadExecAbrir(PDO $db, int $empresa, string $pedido, int $operador): bool
{
    if ($operador <= 0 || !preg_match('/^[a-f0-9]{32}$/D', $pedido) || !ivbCadExecAtivo($empresa)) {
        return false;
    }
    $padrao = ivbConfigPadroes(ivbConfigDefinicao($empresa)['ivb']);
    list($config,$erros) = ivbConfigValidar(ivbConfigDefinicao($empresa)['ivb'],array_replace($padrao, ivbConfigCarregar($db, $empresa)));
    if ($erros) { throw new RuntimeException('Configuracao IVB invalida.'); }
    if (($config['IntegraCadastros'] ?? '') !== 'S') { return false; }
    if (!ivbConfigConexoesConferem($empresa, $config, $padrao)) {
        throw new RuntimeException('Conexoes da empresa nao conferem.');
    }
    $campos = ['EmpOrigem','EmpDestino','IntegraCadastros','ImportProduto','ImportTributacao','ImportCFOP',
        'ImportClientes','ImportFomaPagamento','ImportCidade','ImportFornecedor','ImportVendedor',
        'ImportTPRecebimento','ImportTPPagamento','ImportConhTransporte','ImportFuncionarios','ImportCaixaBanco','ImportTipoMovimetacao'];
    $ctx = ['config'=>array_intersect_key($config,array_flip($campos))];
    $json = json_encode($ctx, JSON_UNESCAPED_UNICODE);
    if (!is_string($json)) { throw new RuntimeException('Contexto invalido.'); }
    $q = $db->prepare("INSERT INTO ivb_cadastros_execucoes
        (id,empresa,chave,ativo,modo,operador,etapa,contexto,inicio,alterado)
        VALUES(?,?,?,1,'manual',?,'preparar',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    try {
        $q->execute([bin2hex(random_bytes(16)), $empresa, 'm:'.$pedido, $operador, $json]);
        return true;
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062 || ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
            && strpos($e->getMessage(),'UNIQUE constraint failed')!==false)) { return false; }
        throw $e;
    }
}

// Negative indices store complete blocks; non-negative ones are HTTP fragments.
// The locked execution owns both. Do not release any writes until the full selection arrives.
function ivbCadProximoBloco(PDO $db, array $r, int $indice): array
{
    $args = [$r['empresa'], $r['id'], -$indice];
    $q = $db->prepare('SELECT assinatura,trecho FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice=?');
    $q->execute($args);
    $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b || !hash_equals($b['assinatura'],hash('sha256',$b['trecho']))) {
        throw new DomainException('Bloco de cadastros ausente ou divergente.');
    }
    $db->prepare('DELETE FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice=?')->execute($args);
    return [$b['trecho'], $b['assinatura']];
}

function ivbCadExecPasso(PDO $db, int $empresa, string $lado, array $req): array
{
    $retirar = ($req['acao'] ?? '') === 'retirar';
    $db->beginTransaction();
    try {
        $lock = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        // Somente pedidos manuais podem ser retirados. Aceite recibos de etapas ja entregues.
        $q = $db->prepare('SELECT * FROM ivb_cadastros_execucoes WHERE empresa=? AND ativo=1'
            .($retirar ? " AND modo='manual'" : '').$lock);
        $q->execute([$empresa]); $r = $q->fetch(PDO::FETCH_ASSOC);
        $recibo=null;
        if (!$retirar) {
            $recibo=hash('sha256',$lado.':'.json_encode($req));
            $q=$db->prepare('SELECT 1 FROM ivb_cadastros_eventos WHERE empresa=? AND lote=? AND recibo=?');
            $q->execute([$empresa,$req['id']??'',$recibo]);
            if ($q->fetchColumn()) { $db->commit(); return ['ok'=>true]; }
        }
        $out = ['pedido'=>null]; $evento=null;
        if ($retirar && $r && in_array($r['etapa'],$lado==='principal'?['preparar','marcar']:['aplicar'],true)) {
            $out['pedido'] = ['id'=>$r['id'],'etapa'=>$r['etapa'],'empresa'=>$empresa,
                'contexto'=>json_decode($r['contexto'],true),'plano'=>$r['plano'],'assinatura'=>$r['assinatura']];
            if ($r['etapa']==='preparar') { $out['pedido']['blocos_v1']=true; }
            $db->prepare("UPDATE ivb_cadastros_execucoes SET etapa=?,alterado=UTC_TIMESTAMP() WHERE id=?")
                ->execute([$r['etapa'].'_retirado',$r['id']]);
            $evento=$r['etapa'].'_retirado';
        } elseif (!$retirar) {
            if (!$r || $r['id'] !== ($req['id'] ?? '') || $r['etapa'] !== ($req['etapa'] ?? '').'_retirado'
                || !in_array($req['etapa'],$lado==='principal'?['preparar','marcar']:['aplicar'],true)) {
                throw new DomainException('Recibo fora de ordem.');
            }
            if (array_key_exists('aviso',$req)) {
                if (count($req)!==4 || !is_string($req['aviso']) ||
                    !preg_match('/^(HTTP [1-5][0-9]{2}|[A-Za-z]{1,45}); tentativa [1-4]; parte (final|[0-9]{1,3})$/D',$req['aviso'])) {
                    throw new InvalidArgumentException('Aviso invalido.');
                }
                $db->prepare('UPDATE ivb_cadastros_execucoes SET detalhe=?,alterado=UTC_TIMESTAMP() WHERE empresa=? AND id=?')
                    ->execute(['Confirmacao suspensa: '.$req['aviso'],$empresa,$r['id']]);
                $db->prepare('INSERT INTO ivb_cadastros_eventos (empresa,lote,evento,recibo,em) VALUES(?,?,?,?,UTC_TIMESTAMP())')
                    ->execute([$empresa,$r['id'],'confirmacao_suspensa',$recibo]);
                $db->commit(); return ['ok'=>true];
            }
            $reunido=null;
            $ctx=json_decode($r['contexto']??'{}',true);
            $serie=$ctx['serie']??null;
            $bloco=$req['bloco']??null;
            if ($req['etapa']==='preparar' && ($req['ok']??false) && ($serie || $bloco!==null)) {
                $qtd=$req['blocos']??null;
                $total=$req['total']??null;
                if (!is_int($bloco) || !is_int($qtd) || !is_int($total) || $qtd<2 || $qtd>$total
                    || $total>200*$qtd || $total>2147483647 || $bloco>$qtd
                    || $bloco!==1+($serie['recebidos']??0)
                    || ($serie && ($serie['blocos']!==$qtd || $serie['total']!==$total))) {
                    throw new DomainException('Sequencia de blocos invalida.');
                }
            }
            if (array_key_exists('envio',$req)) {
                if ($lado!=='principal' || $req['etapa']!=='preparar') { throw new DomainException('Etapa incorreta.'); }
                $reunido=ivbCadReceberParte($db,$empresa,$r['id'],$req);
                if ($reunido===null) {
                    $db->commit(); return ['ok'=>true,'indice'=>$req['indice']];
                }
            }
            $plano=$r['plano']; $hash=$r['assinatura']; $n=(int)$r['quantidade']; $det=''; $tabelas=$r['tabelas'];
            if (($req['ok'] ?? null) === false) {
                $etapa=$req['etapa']==='preparar'?'falhou':'conferencia';
                $det=substr(preg_replace('/[^A-Za-z0-9_ .:-]/','',(string)($req['erro']??'Erro no conector')),0,160);
            } elseif (($req['ok'] ?? null) !== true) { throw new InvalidArgumentException('Resposta invalida.'); }
            elseif ($req['etapa']==='preparar') {
                $plano=$reunido??($req['plano']??null);
                if ($reunido===null) {
                    $q=$db->prepare('SELECT 1 FROM ivb_cadastros_partes WHERE empresa=? AND lote=? AND indice>=0 LIMIT 1');
                    $q->execute([$empresa,$r['id']]);
                    if ($q->fetchColumn()) { throw new DomainException('Envio em partes em andamento.'); }
                }
                $ops=is_string($plano)?json_decode($plano,true):null;
                if (!is_array($ops) || count($ops)>1000 || substr(ltrim($plano),0,1)!=='[') { throw new InvalidArgumentException('Plano invalido.'); }
                $totais=$serie ? json_decode($tabelas,true) : [];
                foreach ($ops as $op) {
                    $t=$op['tabela']??'';
                    if (!in_array($t,['EST002','EST003','EST004','EST017','EST021','EST038','EST018','CR002','REP003','REP004','CP003','EST001','CR004','CP002','REP001','BNC003','BNC004','BNC002','BNC005','BNC008','BNC014'],true)
                        || ($op['acao']??'')!=='upsert') { throw new InvalidArgumentException('Operacao fora de cadastros.'); }
                    $totais[$t]=($totais[$t]??0)+1;
                }
                $tabelas=json_encode($totais);
                $n=count($ops); $hash=hash('sha256',$plano); $etapa=$n?'aplicar':'sem_pendencias';
                if ($bloco!==null) {
                    if (!$n || $n>200 || strlen($plano)>6291456) { throw new DomainException('Bloco invalido.'); }
                    $n+=(int)$r['quantidade'];
                    if (($bloco===$qtd && $n!==$total) || ($bloco<$qtd && $n>=$total)) {
                        throw new DomainException('Total de cadastros divergente.');
                    }
                    $serie=['blocos'=>$qtd,'total'=>$total,'recebidos'=>$bloco,'atual'=>1,
                            'confirmados'=>0,'pendentes'=>0,'ja'=>0];
                    $db->prepare('INSERT INTO ivb_cadastros_partes (empresa,lote,indice,assinatura,tamanho,partes,trecho) VALUES(?,?,?,?,?,?,?)')
                        ->execute([$empresa,$r['id'],-$bloco,$hash,strlen($plano),$qtd,$plano]);
                    if ($bloco<$qtd) {
                        $etapa='preparar_retirado';
                        $det="Recebidos $n de $total cadastros. Bloco $bloco de $qtd.";
                        $plano=$hash=null;
                    } else {
                        list($plano,$hash)=ivbCadProximoBloco($db,$r,1);
                        $det="Bloco 1 de $qtd. Total: $total.";
                    }
                }
            } else {
                if (!is_string($req['prova']??null) || !hash_equals($hash,$req['prova'])) { throw new DomainException('Comprovante invalido.'); }
                $etapa=$req['etapa']==='aplicar'?'marcar':'concluido';
                if ($etapa==='marcar' && array_key_exists('conferencia',$req)) {
                    $ops=json_decode($plano,true);
                    $campos=0;
                    $controles=0;
                    foreach ($ops as $op) {
                        $campos+=count($op['chave']??[])+count($op['campos']??[]);
                        $controles+=count(array_intersect(['REGSTAMP','REGIMPORT','REGDISAB'],array_keys($op['campos']??[])));
                    }
                    $c=$req['conferencia'];
                    // Older agents compared all columns and reported no exclusions.
                    $excluidos=array_key_exists('controles',(array)$c) ? $controles : 0;
                    $campos-=$excluidos;
                    if (!$campos || ($c['controles']??0)!==$excluidos || ($c['registros']??null)!==count($ops) || ($c['campos']??null)!==$campos) {
                        $etapa='conferencia';
                        $det='Conferencia do auxiliar divergente. Marcacao bloqueada.';
                    } else {
                        $ctx['verificados']=($ctx['verificados']??0)+count($ops);
                        $ctx['campos_verificados']=($ctx['campos_verificados']??0)+$campos;
                        $r['contexto']=json_encode($ctx);
                    }
                }
                if ($etapa === 'concluido' && isset($req['resumo_marcacao'])) {
                    $s = $req['resumo_marcacao'];
                    $p = $s['pendentes'] ?? null;
                    $j = $s['ja_marcados'] ?? null;
                    if (!is_int($p) || !is_int($j) || min($p,$j)<0 || $p+$j>($serie?count(json_decode($plano,true)):$n)) {
                        throw new InvalidArgumentException('Resumo de marcacao invalido.');
                    }
                    $det = "Auxiliar confirmado. Alterados e mantidos em N para a proxima carga: $p. Ja marcados: $j.";
                }
                if ($serie && $etapa!=='conferencia') {
                    if ($etapa==='concluido') {
                        $serie['confirmados']+=count(json_decode($plano,true));
                        $serie['pendentes']+=$p??0;
                        $serie['ja']+=$j??0;
                        if ($serie['atual']<$serie['blocos']) {
                            list($plano,$hash)=ivbCadProximoBloco($db,$r,++$serie['atual']);
                            $etapa='aplicar';
                        }
                    }
                    $det="Bloco {$serie['atual']} de {$serie['blocos']}. Processados {$serie['confirmados']} de $n. Mantidos em N: {$serie['pendentes']}. Ja marcados: {$serie['ja']}.";
                }
                if ($etapa==='concluido' || $etapa==='marcar') {
                    $v=$ctx['verificados']??0;
                    $f=$ctx['campos_verificados']??0;
                    $det=$v ? "Auxiliar: $v/$n registros conferidos, $f campos." : "Sem comprovante de conferencia dos campos.";
                    if ($etapa==='concluido') {
                        $pend=$serie['pendentes']??$p??0;
                        $jaS=$serie['ja']??$j??0;
                        $det.=" Principal: ".($n-$pend)." em S (ja marcados: $jaS). Mantidos em N: $pend.";
                    }
                }
            }
            if ($serie) {
                $ctx['serie']=$serie;
                $r['contexto']=json_encode($ctx);
                if ($etapa==='conferencia') {
                    $det=substr("Bloco {$serie['atual']}/{$serie['blocos']}. Processados {$serie['confirmados']}. ".$det,0,160);
                }
            }
            $ativo=in_array($etapa,['falhou','sem_pendencias','concluido'],true)?null:1;
            $db->prepare('UPDATE ivb_cadastros_execucoes SET etapa=?,ativo=?,plano=?,contexto=?,assinatura=?,quantidade=?,tabelas=?,detalhe=?,alterado=UTC_TIMESTAMP() WHERE id=?')
                ->execute([$etapa,$ativo,$ativo?$plano:null,$ativo?$r['contexto']:null,$hash,$n,$tabelas,$det,$r['id']]);
            $evento=$etapa==='preparar_retirado'?'bloco_recebido':$etapa;
            if ($req['etapa']==='preparar') {
                $db->prepare('DELETE FROM ivb_cadastros_partes WHERE empresa=? AND lote=?'.($ativo?' AND indice>=0':''))->execute([$empresa,$r['id']]);
            }
            $out=['ok'=>true];
        }
        if ($evento !== null) {
            $db->prepare('INSERT INTO ivb_cadastros_eventos (empresa,lote,evento,recibo,em) VALUES(?,?,?,?,UTC_TIMESTAMP())')
                ->execute([$empresa,$r['id'],$evento,$recibo]);
        }
        $db->commit(); return $out;
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
