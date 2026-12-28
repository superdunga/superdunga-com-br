<?php
function cccEstruturaCr(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS financeiro_cc_cr_ajustes (
        grupo CHAR(32) PRIMARY KEY, empresa_id INT NOT NULL, fatura_id INT NOT NULL,
        usuario_id INT NOT NULL, ajuste_centavos INT NOT NULL, estorno_original TEXT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS financeiro_cc_baixas_cr (
        id BIGINT AUTO_INCREMENT PRIMARY KEY, empresa_id INT NOT NULL, fatura_id INT NOT NULL,
        crcontador INT NOT NULL, cpcontador INT NOT NULL, grupo CHAR(32) NOT NULL,
        credito_id INT NOT NULL, movcontador INT NOT NULL, centavos BIGINT NOT NULL,
        pago_antes BIGINT NOT NULL, conta_antes INT NULL, usuario_id INT NOT NULL,
        criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, desfeito_em DATETIME NULL, desfeito_por INT NULL,
        KEY por_cr (empresa_id,crcontador,desfeito_em,id), KEY por_fatura (empresa_id,fatura_id,desfeito_em),
        KEY por_credito (empresa_id,credito_id,desfeito_em), KEY por_cp (empresa_id,cpcontador,desfeito_em)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function cccCrRows(PDO $db, string $sql, array $params): array
{
    $s=$db->prepare($sql);
    $s->execute($params);
    return $s->fetchAll(PDO::FETCH_ASSOC);
}

function cccCrTitulos(PDO $db, int $empresa, int $cartao, int $cr=0): array
{
    // Somente reembolsos do proprio cartao, com o CP ja liquidado na conta 39.
    $sql="SELECT r.CRCONTADOR,r.CLICONTADOR,r.TIPOES,r.CBCONTADOR,r.OBSERVACAO,r.VLRPARCELA,
        r.VLRRESTANTE,r.VLRPAGO,r.STATUS,r.DTPAGTO,v.cpcontador,i.descricao,i.data_compra
        FROM movimentacao_baixa_cp_cr_vinculos v
        JOIN armazem_cr001 r ON r.EMPRESA=v.empresa_id AND r.CRCONTADOR=v.crcontador
        JOIN armazem_cp001 p ON p.EMPRESA=v.empresa_id AND p.CPCONTADOR=v.cpcontador
        JOIN financeiro_cc_itens i ON i.empresa_id=v.empresa_id AND i.cpcontador=v.cpcontador
        JOIN financeiro_cc_faturas f ON f.empresa_id=i.empresa_id AND f.id=i.fatura_id
        JOIN armazem_bnc005 t ON t.EMPRESA=r.EMPRESA AND t.ESCONTADOR=r.TIPOES
        WHERE v.empresa_id=? AND f.cartao_id=? AND v.status='ATIVO' AND f.status='ENCERRADA'
        AND i.natureza='D' AND i.status='CONCILIADO' AND p.STATUS='QT' AND p.CBCONTADOR=39
        AND COALESCE(p.excluido_firebird,'N')<>'S' AND COALESCE(r.excluido_firebird,'N')<>'S'
        AND t.TIPOMOV='C' AND t.CONTRAP_TIPOES=p.TIPOES AND COALESCE(t.REGDISAB,'N')<>'S'
        AND COALESCE(t.excluido_firebird,'N')<>'S'
        AND NOT EXISTS (SELECT 1 FROM financeiro_cc_creditos_esperados e WHERE e.empresa_id=i.empresa_id AND e.debito_id=i.id)";
    return $cr ? cccCrRows($db,$sql." AND r.CRCONTADOR=? FOR UPDATE",[$empresa,$cartao,$cr])
        : cccCrRows($db,$sql." AND r.STATUS='AB' AND r.VLRRESTANTE>0 ORDER BY i.data_compra DESC",[$empresa,$cartao]);
}

function cccCrPlano(array $titulo, array $itens, bool $ajustar=false): array
{
    $saldo=(int)round($titulo['VLRRESTANTE']*100);
    $total=0;
    foreach ($itens as $item) {
        $valor=(int)round($item['valor']*100);
        if ($valor<=0 || $item['natureza']!=='C' || $item['status']!=='INFORMATIVO'
            || $item['avulso'] || $item['aplicado']) {
            throw new RuntimeException('Crédito indisponível ou já utilizado.');
        }
        $total+=$valor;
    }
    if ($ajustar && $saldo>0 && $total===$saldo+1) $total=$saldo;
    if (!$total || $total>$saldo || $titulo['STATUS']!=='AB' || $titulo['DTPAGTO']) {
        throw new RuntimeException('Confira os créditos e o saldo aberto do CR.');
    }
    return [$total,$saldo-$total];
}

function cccCrExecutar(PDO $db,int $empresa,int $fatura,int $usuario,array $dados,bool $desfazer): void
{
    $cr=(int)($dados['cr']??0);
    if ($cr<=0 || !$usuario) throw new RuntimeException('Selecione o CR.');
    $db->beginTransaction();
    try {
        $fat=cccCrRows($db,"SELECT cartao_id FROM financeiro_cc_faturas WHERE empresa_id=? AND id=? AND status='IMPORTADA' FOR UPDATE",[$empresa,$fatura]);
        if (!$fat || (!$desfazer && !cccContaCartao($db,$empresa))) throw new RuntimeException('Fatura encerrada ou conta 39 indisponível.');
        $titulos=cccCrTitulos($db,$empresa,(int)$fat[0]['cartao_id'],$cr);
        if (count($titulos)!==1) throw new RuntimeException('Vínculo CP/CR inválido ou com outro estorno previsto.');
        $r=$titulos[0];
        $ativos=cccCrRows($db,"SELECT b.*,COALESCE(j.ajuste_centavos,0) ajuste FROM financeiro_cc_baixas_cr b
            LEFT JOIN financeiro_cc_cr_ajustes j ON j.grupo=b.grupo AND j.empresa_id=b.empresa_id
            WHERE b.empresa_id=? AND b.crcontador=? AND b.desfeito_em IS NULL ORDER BY b.id DESC FOR UPDATE",[$empresa,$cr]);
        $ajustes=array_column($ativos,'ajuste','grupo');
        $pago=(int)round($r['VLRPAGO']*100);
        $saldo=(int)round($r['VLRRESTANTE']*100);
        if ($pago!==array_sum(array_column($ativos,'centavos'))-array_sum($ajustes) || $pago+$saldo!==(int)round($r['VLRPARCELA']*100)) {
            throw new RuntimeException('O CR possui outra baixa ou saldo divergente.');
        }
        $conta=39;
        $data=null;
        if (!$desfazer) {
            $ids=array_map('intval',(array)($dados['creditos']??[]));
            if (!$ids || min($ids)<=0 || count($ids)!==count(array_unique($ids))) throw new RuntimeException('Seleção de créditos inválida.');
            $marcas=implode(',',array_fill(0,count($ids),'?'));
            $original=null;
            if (!empty($dados['par'])) {
                if (count($ids)!==1) throw new RuntimeException('Selecione somente o crédito estornado.');
                $par=cccCrRows($db,"SELECT * FROM financeiro_cc_estornos WHERE empresa_id=? AND fatura_id=? AND credito_id=? AND debito_id=? FOR UPDATE",
                    [$empresa,$fatura,$ids[0],(int)$dados['par']]);
                if (count($par)!==1) throw new RuntimeException('Estorno alterado. Atualize a fatura.');
                $original=json_encode($par[0]);
                if (!$original) throw new RuntimeException('Falha ao registrar estorno.');
                $params=[$empresa,$fatura,$ids[0],(int)$dados['par']];
                $up=$db->prepare("UPDATE financeiro_cc_itens SET status=IF(natureza='C','INFORMATIVO','PENDENTE'),usuario_id=?
                    WHERE empresa_id=? AND fatura_id=? AND ((id=? AND natureza='C') OR (id=? AND natureza='D'))
                    AND status='ESTORNADO' AND COALESCE(cpcontador,0)=0 AND valor=?");
                $up->execute(array_merge([$usuario],$params,[$par[0]['valor']]));
                if ($up->rowCount()!==2) throw new RuntimeException('Par de estorno divergente.');
                $db->prepare("DELETE FROM financeiro_cc_estornos WHERE empresa_id=? AND fatura_id=? AND credito_id=? AND debito_id=?")->execute($params);
            }
            $itens=cccCrRows($db,"SELECT i.*,a.credito_id avulso,p.credito_id aplicado FROM financeiro_cc_itens i
                LEFT JOIN financeiro_cc_creditos_avulsos a ON a.credito_id=i.id
                LEFT JOIN financeiro_cc_creditos_aplicados p ON p.credito_id=i.id
                WHERE i.empresa_id=? AND i.fatura_id=? AND i.id IN ($marcas) ORDER BY i.id FOR UPDATE",array_merge([$empresa,$fatura],$ids));
            if (count($itens)!==count($ids) || $saldo!==(int)($dados['saldo']??-1)) throw new RuntimeException('Seleção ou saldo alterado. Atualize a fatura.');
            list($total,$saldo)=cccCrPlano($r,$itens,($dados['ajuste']??'')==='1');
            $ajuste=array_sum(array_map(static function($i){return (int)round($i['valor']*100);},$itens))-$total;
            $grupo=bin2hex(random_bytes(16));
            if ($original || $ajuste) {
                $db->prepare("INSERT INTO financeiro_cc_cr_ajustes(grupo,empresa_id,fatura_id,usuario_id,ajuste_centavos,estorno_original) VALUES(?,?,?,?,?,?)")
                    ->execute([$grupo,$empresa,$fatura,$usuario,$ajuste,$original]);
            }
            // Reutiliza o registro unico por credito que o fechamento e os estornos consultam.
            $classificar=$db->prepare("INSERT INTO financeiro_cc_creditos_avulsos (credito_id,empresa_id,valor,tipoes_credito,mov_credito_39,usuario_id) VALUES (?,?,?,?,?,?)");
            $log=$db->prepare("INSERT INTO financeiro_cc_baixas_cr (empresa_id,fatura_id,crcontador,cpcontador,grupo,credito_id,movcontador,centavos,pago_antes,conta_antes,usuario_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
            foreach ($itens as $item) {
                $valor=(int)round($item['valor']*100);
                $mov=cccInserirMovimentoFatura($db,$empresa,39,(int)$r['TIPOES'],'C',$item['data_compra'],
                    "BAIXA CR #$cr - FATURA #$fatura - CREDITO #".$item['id'],$fatura,$usuario,$valor,'CR_CARTAO',$cr);
                $db->prepare("UPDATE armazem_bnc001 SET CLICONTADOR=? WHERE EMPRESA=? AND MOVCONTADOR=?")->execute([$r['CLICONTADOR'],$empresa,$mov]);
                $classificar->execute([$item['id'],$empresa,$valor/100,$r['TIPOES'],$mov,$usuario]);
                $log->execute([$empresa,$fatura,$cr,$r['cpcontador'],$grupo,$item['id'],$mov,$valor,$pago,$r['CBCONTADOR'],$usuario]);
            }
            $pago+=$total;
            if (!$saldo) {
                $data=cccCrRows($db,"SELECT MAX(i.data_compra) dt FROM financeiro_cc_baixas_cr b JOIN financeiro_cc_itens i ON i.id=b.credito_id WHERE b.empresa_id=? AND b.crcontador=? AND b.desfeito_em IS NULL",[$empresa,$cr])[0]['dt'];
            }
        } else {
            $grupo=(string)($dados['grupo']??'');
            if (!$ativos || $ativos[0]['grupo']!==$grupo || (int)$ativos[0]['fatura_id']!==$fatura
                || $r['STATUS']!==($saldo?'AB':'QT') || (int)$r['CBCONTADOR']!==39) {
                throw new RuntimeException('Desfaça primeiro a última baixa do CR na fatura de origem.');
            }
            $conta=$ativos[0]['conta_antes'];
            $pago+=(int)$ajustes[$grupo];
            $saldo-=(int)$ajustes[$grupo];
            foreach ($ativos as $b) {
                if ($b['grupo']!==$grupo) continue;
                $mov=$b['movcontador'];
                if (cccCrRows($db,"SELECT id FROM financeiro_extrato_bancario WHERE bnc001_movcontador=? LIMIT 1 FOR UPDATE",[$mov])) {
                    throw new RuntimeException('Movimento conciliado em extrato. Desfaça o vínculo bancário primeiro.');
                }
                $up=$db->prepare("UPDATE armazem_bnc001 SET deletado='S',motivo_sync='DESFEITO_CR_CARTAO',REGSTAMP=NOW()
                    WHERE EMPRESA=? AND MOVCONTADOR=? AND TIPODOCORIGEM='CR_CARTAO' AND NUMDOCORIGEM=? AND CBCONTADOR=39 AND TIPOMOV='C' AND VALORMOV=? AND deletado='N'");
                $up->execute([$empresa,$mov,$cr,$b['centavos']/100]);
                $del=$db->prepare("DELETE FROM financeiro_cc_creditos_avulsos WHERE empresa_id=? AND credito_id=? AND mov_credito_39=?");
                $del->execute([$empresa,$b['credito_id'],$mov]);
                if ($up->rowCount()!==1 || $del->rowCount()!==1) throw new RuntimeException('Movimento ou vínculo divergente.');
                $saldo+=(int)$b['centavos'];
                $pago-=(int)$b['centavos'];
            }
            if ($pago!==(int)$ativos[0]['pago_antes']) throw new RuntimeException('Saldo anterior divergente.');
            $db->prepare("UPDATE financeiro_cc_baixas_cr SET desfeito_em=NOW(),desfeito_por=? WHERE empresa_id=? AND fatura_id=? AND grupo=? AND desfeito_em IS NULL")->execute([$usuario,$empresa,$fatura,$grupo]);
        }
        $up=$db->prepare("UPDATE armazem_cr001 SET VLRPAGO=?,VLRRESTANTE=?,STATUS=?,DTPAGTO=?,CBCONTADOR=?,USERALT=?,DTALT=NOW(),REGSTAMP=NOW() WHERE EMPRESA=? AND CRCONTADOR=?");
        $up->execute([$pago/100,$saldo/100,$saldo?'AB':'QT',$data,$conta,$usuario,$empresa,$cr]);
        if ($up->rowCount()!==1) throw new RuntimeException('Não foi possível atualizar o CR.');
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
