<?php
require_once __DIR__.'/regras_creditos_recebiveis.php';
require_once __DIR__.'/conciliar_extrato_movimento.php';
require_once __DIR__.'/quitacao_confirmar.php';

function trCentavos($valor): int
{
    if (!preg_match('/^(\d{1,14})(?:\.(\d{1,2})0*)?$/D',(string)$valor,$m)) {
        throw new DomainException('Valor monetário inválido.');
    }
    return 100*(int)$m[1]+(int)str_pad($m[2] ?? '',2,'0');
}

function trIdentifica(array $e, array $r, array $regra): bool
{
    $historico=trim((string)$e['historico']);
    $data=substr($e['data_movimento'],0,10);
    $criterio=$regra['criterio'];
    if ($criterio==='documento') {
        $doc=trim((string)$e['documento']);
        return $data===$r['data_prevista'] && $doc!=='' && $doc===trim((string)$r['id_transacao']);
    }
    foreach (preg_split('/\R/',(string)$regra['padroes']) as $texto) {
        $texto=trim($texto);
        if ($texto==='') continue;
        if ($criterio==='pix_cnpj') {
            if (!preg_match('~^(\d\d/\d\d) ([0-2]\d:[0-5]\d) (\d{14})(?:\s|$)~',$historico,$m)
                || $m[3]!==$texto || !$r['data_venda']) continue;
            // O BB pode escriturar na segunda um PIX de sábado. Comparar os minutos do histórico.
            $captura=new DateTimeImmutable(substr($r['data_venda'],0,16),new DateTimeZone('-03:00'));
            for ($i=(int)$regra['minuto_min'];$i<=min(60,(int)$regra['minuto_max']);$i++) {
                $pix=$captura->modify("+$i minutes");
                if ($pix->format('d/m H:i')===$m[1].' '.$m[2] && $pix->format('Y-m-d')<=$data
                    && $pix->modify('+7 days')->format('Y-m-d')>=$data) return true;
            }
        } elseif ($data===$r['data_prevista']) {
            $pos=mb_stripos($historico,$texto,0,'UTF-8');
            if (($criterio==='inicio' && $pos===0) || ($criterio==='contem' && $pos!==false)
                || ($criterio==='exato' && $pos===0 && strlen($historico)===strlen($texto))) return true;
        }
    }
    return false;
}

// Um grupo incompleto não pode virar uma soma parcial, mesmo se outro crédito tiver esse valor.
function trPlano(array $regras, array $recebimentos, array $extratos): array
{
    $grupos=$indice=$opcoes=$usos=$plano=[];
    foreach ($recebimentos as $r) {
        $regra=$regras[$r['origem']][$r['CMCONTADOR']] ?? null;
        if (!$regra || !$regra['ativa']) continue;
        $modo=$regra['agrupamento'];
        $parte=$modo==='individual' ? $r['recebimento_id'] : ($modo==='data' ? '*' : trim((string)$r['bandeira']));
        $k=implode('|',[$r['origem'],$r['CMCONTADOR'],$r['data_prevista'],$parte]);
        if (!isset($grupos[$k])) {
            $grupos[$k]=['regra'=>$regra,'itens'=>[],'total'=>0,'ok'=>true];
        }
        $g=&$grupos[$k];
        $g['itens'][]=$r;
        $g['total']+=trCentavos($r['liquido']);
        if (!$r['valido'] || $parte==='' || (int)$r['contabaixa']!==(int)$regra['contabaixa']
            || $r['containterm']!==$g['itens'][0]['containterm']
            || (!$r['containterm'] && (count($g['itens'])!==1 || trCentavos($r['taxa'])!==0))) $g['ok']=false;
        unset($g);
    }
    foreach ($grupos as $k=>$g) {
        if ($g['ok']) $indice[$g['regra']['contabaixa']][$g['total']][]=$k;
    }
    foreach ($extratos as $e) {
        $v=trCentavos($e['valor']);
        foreach ($indice[$e['cbcontador']][$v] ?? [] as $k) {
            $g=$grupos[$k];
            if (!trIdentifica($e,$g['itens'][0],$g['regra'])) continue;
            $opcoes[$e['id']][]=$k;
            $usos[$k]=($usos[$k] ?? 0)+1;
        }
    }
    foreach ($extratos as $e) {
        $id=$e['id'];
        if (count($opcoes[$id] ?? [])!==1) continue;
        $k=$opcoes[$id][0];
        if ($usos[$k]!==1) continue;
        $g=$grupos[$k];
        $plano[$id]=['extrato'=>$e,'revisao'=>$g['regra']['revisao'],'itens'=>$g['itens']];
    }
    return $plano;
}

function trLerPlano(PDO $p): array
{
    $hoje=quitacaoHoje();
    $regras=regrasCreditosListar($p,1);
    $min=$p->query("SELECT MIN(data_prevista) FROM armazem_quitacao_recebimentos
        WHERE empresa_id=1 AND estado='CONFIRMADA'")->fetchColumn();
    if (!$min) return [];
    $e=$p->prepare("SELECT id,cbcontador,data_movimento,historico,documento,valor FROM financeiro_extrato_bancario
        WHERE empresa_id=1 AND tipo='C' AND conciliado='N' AND bnc001_movcontador IS NULL
        AND recebimento_id IS NULL AND valor>0 AND data_movimento>=? AND data_movimento<DATE_ADD(?,INTERVAL 1 DAY)
        ORDER BY id");
    $e->execute([$min,$hoje]);
    $extratos=$e->fetchAll(PDO::FETCH_ASSOC);
    $status=quitacaoStatusSql();
    $q=$p->prepare("SELECT r.id recebimento_id,r.origem,r.CMCONTADOR,r.data_prevista,r.data_venda,
        r.bandeira,r.id_transacao,q.id,q.CRCONTADOR,q.containterm,q.contabaixa,q.bruto,q.taxa,q.liquido,
        q.movcontador,q.qtcrcontador,q.taxa_id,t.movcontador taxa_mov,t.valor taxa_total,
        (q.estado='CONFIRMADA' AND q.CRCONTADOR=r.CRCONTADOR AND q.origem=r.origem
         AND q.CMCONTADOR=r.CMCONTADOR AND q.data_prevista=r.data_prevista AND $status
         AND q.bruto=r.valor_bruto AND q.taxa=r.valor_desconto AND q.liquido=r.valor_liquido
         AND q.bruto-q.taxa=q.liquido AND q.liquido>0 AND q.contabaixa=cfg.contabaixa
         AND (q.containterm <=> cfg.containterm) AND q.conta_credito=COALESCE(q.containterm,q.contabaixa)
         AND (q.taxa=0 OR (t.estado='CONFIRMADA' AND t.conta=q.containterm AND t.data_prevista=q.data_prevista
            AND COALESCE(tm.deletado,'N')='N' AND tm.TIPOES=147 AND tm.TIPOMOV='D' AND tm.VALORMOV=t.valor
            AND tm.HISTMOV=CONCAT('SDT:',t.id) AND tm.CBCONTADOR=t.conta))
         AND EXISTS(SELECT 1 FROM armazem_bnc002 a WHERE a.EMPRESA=1 AND a.CBCONTADOR=q.contabaixa
                     AND COALESCE(a.CONTABLOQUEADA,'N')='N' AND COALESCE(a.excluido_firebird,'N')='N')) valido
        FROM armazem_conciliacao_recebimentos r
        JOIN armazem_conciliacao_config_contas cfg ON cfg.empresa_id=1 AND cfg.origem=CONVERT(r.origem USING utf8mb4)
          COLLATE utf8mb4_unicode_ci AND cfg.CMCONTADOR=r.CMCONTADOR
        LEFT JOIN armazem_quitacao_recebimentos q ON q.empresa_id=1 AND q.recebimento_id=r.id
        LEFT JOIN armazem_quitacao_taxas t ON t.empresa_id=1 AND t.id=q.taxa_id
        LEFT JOIN armazem_bnc001 tm ON tm.EMPRESA=1 AND tm.MOVCONTADOR=t.movcontador
        WHERE r.empresa_id=1 AND r.data_prevista BETWEEN ? AND ? AND r.valor_bruto>0
        ORDER BY r.id");
    $q->execute([$min,$hoje]);
    $linhas=$q->fetchAll(PDO::FETCH_ASSOC);
    foreach ($linhas as &$r) {
        if (!$r['valido']) $r['liquido']='0';
    }
    unset($r);
    return trPlano($regras,$linhas,$extratos);
}

function trValidar(PDO $p, array $grupo): bool
{
    $e=$grupo['extrato'];
    $s=$p->prepare("SELECT id,cbcontador,data_movimento,historico,documento,valor FROM financeiro_extrato_bancario
        WHERE empresa_id=1 AND id=? AND tipo='C' AND conciliado='N' AND bnc001_movcontador IS NULL
        AND recebimento_id IS NULL FOR UPDATE");
    $s->execute([$e['id']]);
    if ($s->fetch(PDO::FETCH_ASSOC)!==$e) return false;
    $ids=array_map('intval',array_column($grupo['itens'],'id'));
    $rows=$p->query(quitacaoDivergenciasSql().' AND q.id IN ('.implode(',',$ids).') FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows)!==count($ids)) return false;
    foreach ($rows as $row) {
        if ($row['motivo']!==null || $row['estado']!=='CONFIRMADA') return false;
    }
    return true;
}

function trPixIndividual(array $grupo): bool
{
    $r=$grupo['itens'][0];
    return count($grupo['itens'])===1 && $r['containterm'] && in_array($r['origem'].':'.$r['CMCONTADOR'],
        ['CIELO_API_OUTROS:7','CIELO_API_COMERCIAL:12','BB_PIX_OUTROS:7','BB_PIX_COMERCIAL:12'],true);
}

function trMovimentos(PDO $p, array $grupo, array &$pares=[]): array
{
    $pares=[];
    $e=$grupo['extrato'];
    $r=$grupo['itens'][0];
    $s=$p->prepare("SELECT MOVCONTADOR,CBCONTADOR,TIPOES,TIPOMOV,CONTRAPARTIDA,ORIGEMCPART,HISTMOV,
        VALORMOV,DTMOV,CMCONTADOR FROM armazem_bnc001 WHERE EMPRESA=1 AND COALESCE(deletado,'N')='N'
        AND (HISTMOV=? OR (DTMOV=? AND VALORMOV=? AND
        ((CBCONTADOR=? AND TIPOMOV='C') OR (CBCONTADOR=? AND TIPOMOV='D' AND TIPOES=143))))
        ORDER BY MOVCONTADOR");
    $s->execute(['SDX:'.$e['id'],substr($e['data_movimento'],0,10),$e['valor'],$e['cbcontador'],$r['containterm']]);
    $mov=$s->fetchAll(PDO::FETCH_ASSOC);
    if (!$mov || !trPixIndividual($grupo)) return $mov;

    // Só descontar pares completos de outros PIX já conciliados e ainda vinculados.
    $outros=[];
    foreach ($mov as $m) {
        if ($m['HISTMOV']!=='SDX:'.$e['id'] && preg_match('/^SDX:([1-9][0-9]*)$/D',(string)$m['HISTMOV'],$match)) {
            $outros[$match[1]][]=$m;
        }
    }
    if (!$outros) return $mov;
    $anterior=$p->prepare("SELECT t.composicao,t.movimento_debito,t.movimento_credito
        FROM armazem_transferencias_recebiveis t JOIN financeiro_extrato_bancario b
        ON b.id=t.extrato_id AND b.empresa_id=t.empresa_id
        WHERE t.empresa_id=1 AND t.extrato_id=? AND t.estado='CONCILIADA'
          AND b.conciliado='S' AND b.bnc001_empresa=1 AND b.bnc001_movcontador=t.movimento_credito
          AND b.tipo='C' AND b.cbcontador=? AND DATE(b.data_movimento)=? AND b.valor=?");
    foreach ($outros as $id=>$par) {
        if (count($par)!==2) continue;
        $anterior->execute([$id,$e['cbcontador'],substr($e['data_movimento'],0,10),$e['valor']]);
        $t=$anterior->fetch(PDO::FETCH_ASSOC);
        if (!$t || $t['movimento_debito']!=$par[0]['MOVCONTADOR'] || $t['movimento_credito']!=$par[1]['MOVCONTADOR']) continue;
        $g=json_decode($t['composicao'],true);
        if (!isset($g['itens'][0]['id'],$g['extrato']['id']) || $g['extrato']['id']!=$id
            || $g['itens'][0]['id']==$r['id'] || $g['itens'][0]['CRCONTADOR']==$r['CRCONTADOR']
            || (int)$par[0]['CMCONTADOR']!==(int)$r['CMCONTADOR']
            || !trPixIndividual($g) || !trPar($g,$par)) continue;
        $pares['SDX:'.$id]=[(int)$t['movimento_debito'],(int)$t['movimento_credito'],(int)$par[0]['CMCONTADOR']];
    }
    return array_values(array_filter($mov,function($m) use ($pares) { return !isset($pares[$m['HISTMOV']]); }));
}

function trPar(array $grupo, array $mov): bool
{
    if (count($mov)!==2) return false;
    $e=$grupo['extrato'];
    $r=$grupo['itens'][0];
    foreach ($mov as $m) {
        if ($m['HISTMOV']!=='SDX:'.$e['id'] || (int)$m['CMCONTADOR']!==(int)$r['CMCONTADOR']
            || substr($m['DTMOV'],0,10)!==substr($e['data_movimento'],0,10)
            || trCentavos($m['VALORMOV'])!==trCentavos($e['valor'])) return false;
    }
    list($d,$c)=$mov;
    return $d['TIPOMOV']==='D' && (int)$d['TIPOES']===143 && $d['CONTRAPARTIDA']==='S'
        && (int)$d['CBCONTADOR']===(int)$r['containterm'] && $c['TIPOMOV']==='C'
        && (int)$c['TIPOES']===179 && $c['CONTRAPARTIDA']==='N'
        && (int)$c['CBCONTADOR']===(int)$e['cbcontador'] && (int)$c['ORIGEMCPART']===(int)$d['MOVCONTADOR'];
}

function trConciliar(PDO $p, array $grupo, int $mov, int $usuario, $debito=null): void
{
    $e=$grupo['extrato'];
    if (!conciliarExtratoComMovimento($p,1,1,(int)$e['cbcontador'],$usuario,(int)$e['id'],$mov,'auto_recebiveis')) {
        throw new DomainException('Crédito já utilizado.');
    }
    $p->prepare("UPDATE armazem_transferencias_recebiveis SET estado='CONCILIADA',
        movimento_debito=?,movimento_credito=? WHERE empresa_id=1 AND extrato_id=?")
        ->execute([$debito,$mov,$e['id']]);
}

function trCiclo(PDO $p, int $versao, int $lj, int $usuario): array
{
    $inicio=microtime(true);
    for ($tentativa=1; ; $tentativa++) {
        try {
            return trCicloTransacao($p,$versao,$lj,$usuario);
        } catch (PDOException $e) {
            // InnoDB 1213 desfaz toda a transação. Nunca repetir retorno incerto do banco.
            if ($e->getCode()!=='40001' || (int)($e->errorInfo[1] ?? 0)!==1213
                || $p->inTransaction() || $tentativa>=3 || microtime(true)-$inicio>=15) throw $e;
            error_log('SDX E1 impasse revertido tentativa='.$tentativa);
            usleep(random_int(400000,900000)*$tentativa);
        }
    }
}

function trCicloTransacao(PDO $p, int $versao, int $lj, int $usuario): array
{
    if ($usuario<=0 || $lj<=0 || $p->inTransaction()) throw new DomainException('Transferências desativadas.');
    $p->beginTransaction();
    try {
        $a=$p->query("SELECT * FROM armazem_quitacao_agenda WHERE empresa_id=1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
        if (!$a || $a['ativa']!=='S' || $a['modo']!=='REAL' || (int)$a['versao']!==$versao
            || (int)$a['usuario_lj']!==$lj) throw new DomainException('Agenda indisponível.');
        $plano=trLerPlano($p);
        $reservas=$p->query("SELECT quitacao_id,extrato_id FROM armazem_transferencias_itens")->fetchAll(PDO::FETCH_KEY_PAIR);
        $historico=$p->query("SELECT extrato_id,estado,IF(estado IN ('ENVIANDO','REVISAO'),composicao,NULL) composicao,
            criado_em<NOW()-INTERVAL 1 HOUR atrasado FROM armazem_transferencias_recebiveis WHERE empresa_id=1")
            ->fetchAll(PDO::FETCH_ASSOC);
        $ocupados=$pendentes=[];
        foreach ($historico as $h) {
            $id=$h['extrato_id'];
            $ocupados[$id]=true;
            if ($h['composicao']!==null) $pendentes[$id]=$h['composicao'];
            if ($h['estado']!=='ENVIANDO') continue;
            $grupo=$plano[$id] ?? null;
            if (!$grupo || json_encode($grupo)!==$h['composicao'] || !trValidar($p,$grupo)) {
                $p->prepare("UPDATE armazem_transferencias_recebiveis SET estado='REVISAO',motivo='COMPOSICAO' WHERE extrato_id=?")->execute([$id]);
                continue;
            }
            $mov=trMovimentos($p,$grupo);
            // A incremental pode retornar uma ponta antes da outra. Nunca reenviar por tempo.
            if (count($mov)<2) {
                if ($h['atrasado']) {
                    $p->prepare("UPDATE armazem_transferencias_recebiveis SET estado='REVISAO',motivo='RETORNO_INCOMPLETO'
                        WHERE empresa_id=1 AND extrato_id=?")->execute([$id]);
                }
                continue;
            }
            if (!trPar($grupo,$mov)) {
                $p->prepare("UPDATE armazem_transferencias_recebiveis SET estado='REVISAO',motivo='MOVIMENTOS' WHERE extrato_id=?")->execute([$id]);
                continue;
            }
            trConciliar($p,$grupo,(int)$mov[1]['MOVCONTADOR'],$usuario,$mov[0]['MOVCONTADOR']);
            unset($pendentes[$id]);
        }
        // Serializar valores iguais até a incremental confirmar as duas pontas.
        $chave=function($g) {
            $e=$g['extrato'];
            return implode(':',[$e['cbcontador'],substr($e['data_movimento'],0,10),trCentavos($e['valor'])]);
        };
        $emCurso=[];
        foreach ($pendentes as $json) $emCurso[$chave(json_decode($json,true))]=true;
        $ordens=[];
        foreach ($plano as $id=>$grupo) {
            if (isset($ocupados[$id]) || array_intersect_key($reservas,array_flip(array_column($grupo['itens'],'id')))) continue;
            $r=$grupo['itens'][0];
            if (trPixIndividual($grupo) && isset($emCurso[$chave($grupo)])) continue;
            $pares=[];
            $mov=trMovimentos($p,$grupo,$pares);
            if ($r['containterm'] ? count($mov)>0 : (count($mov)!==1 || (int)$mov[0]['MOVCONTADOR']!==(int)$r['movcontador'])) continue;
            if (!trValidar($p,$grupo)) continue;
            $json=json_encode($grupo);
            if (!$json) throw new RuntimeException('Composição inválida.');
            $p->prepare("INSERT INTO armazem_transferencias_recebiveis (empresa_id,extrato_id,estado,composicao)
                VALUES (1,?,'ENVIANDO',?)")->execute([$id,$json]);
            $s=$p->prepare("INSERT INTO armazem_transferencias_itens (quitacao_id,extrato_id) VALUES (?,?)");
            foreach ($grupo['itens'] as $item) {
                $s->execute([$item['id'],$id]);
                quitacaoEvento($p,(int)$item['id'],'EXTRATO_RESERVADO',['extrato'=>$id,'revisao'=>$grupo['revisao']]);
            }
            if (!$r['containterm']) {
                trConciliar($p,$grupo,(int)$r['movcontador'],$usuario);
                continue;
            }
            unset($grupo['extrato']['historico'],$grupo['extrato']['documento']);
            $emCurso[$chave($grupo)]=true;
            if ($pares) $grupo['pares_confirmados']=$pares;
            $ordens[]=$grupo;
            if (count($ordens)>=10) break;
        }
        $p->commit();
        return $ordens;
    } catch (Throwable $e) {
        if ($p->inTransaction()) $p->rollBack();
        throw $e;
    }
}
