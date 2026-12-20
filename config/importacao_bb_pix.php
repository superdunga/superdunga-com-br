<?php

const BB_PIX_CONTAS = [
    'comercial' => ['grupo'=>'Comercial', 'conta'=>'149747-2', 'cm'=>12, 'origem'=>'BB_PIX_COMERCIAL'],
    'outros' => ['grupo'=>'Outros', 'conta'=>'149745-6', 'cm'=>7, 'origem'=>'BB_PIX_OUTROS'],
];

function bbPixLer(string $ofx, string $grupo): array
{
    if (!isset(BB_PIX_CONTAS[$grupo])) throw new DomainException('Grupo inválido.');
    $esperada = BB_PIX_CONTAS[$grupo]['conta'];
    $inicio = strpos($ofx, '<OFX>');
    if ($inicio === false || $inicio > 1024 || strlen($ofx) > 5242880
        || strpos(substr($ofx, 0, $inicio), '<') !== false || strpos($ofx, '<!') !== false) {
        throw new DomainException('OFX inválido ou maior que 5 MB.');
    }
    $xml = substr($ofx, $inicio);
    if (!preg_match('//u', $xml)) $xml = iconv('Windows-1252', 'UTF-8', $xml);
    $doc = @simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NONET);
    if (!$doc || count($doc->xpath('//STMTRS')) !== 1 || count($doc->xpath('//BANKACCTFROM')) !== 1) {
        throw new DomainException('Envie um OFX do BB com uma única conta.');
    }
    $extrato = $doc->BANKMSGSRSV1->STMTTRNRS->STMTRS;
    $conta = $extrato->BANKACCTFROM;
    if (count($conta->BANKID) !== 1 || count($conta->BRANCHID) !== 1 || count($conta->ACCTID) !== 1
        || !preg_match('/^0*1$/D', trim($conta->BANKID))
        || !preg_match('/^0*372-?7$/D', trim($conta->BRANCHID))
        || !preg_match('/^0*' . str_replace('-', '-?', $esperada) . '$/D', trim($conta->ACCTID))
        || (string)$extrato->CURDEF !== 'BRL' || count($extrato->BANKTRANLIST) !== 1) {
        throw new DomainException("Conta incompatível. Use BB, agência 372-7, conta $esperada, em reais.");
    }
    $dados = ['grupo'=>$grupo, 'itens' => [], 'ignorados' => 0, 'repetidos' => 0, 'devolucoes'=>[]];
    $porValor = $pessoas = [];
    foreach ($extrato->BANKTRANLIST->STMTTRN as $t) {
        $valor = trim($t->TRNAMT);
        $devolucao = preg_match('/^Pix\s*-\s*Recebimento devolvido$/iD', trim($t->NAME));
        if ($devolucao) {
            if (trim($t->TRNTYPE) !== 'DEBIT' || !preg_match('/^-\d{1,10}\.\d{2}$/D', $valor)) {
                throw new DomainException('Devolução Pix com sinal ou valor inválido.');
            }
            $valor = substr($valor, 1);
        } elseif (!preg_match('/^Pix\s*-\s*Recebido QR Code$/iD', trim($t->NAME))
            || trim($t->TRNTYPE) !== 'CREDIT' || !preg_match('/^\d{1,10}\.\d{2}$/D', $valor)
            || (float)$valor <= 0) {
            $dados['ignorados']++;
            continue;
        }
        $dia = substr(trim($t->DTPOSTED), 0, 8);
        $numero = trim($t->CHECKNUM);
        if (!preg_match('/^\d{8}$/D', $dia) || !preg_match('/^\d{1,50}$/D', $numero)
            || !preg_match('/^(\d{2}\/\d{2}) ([01]\d|2[0-3]):([0-5]\d)\b/', trim($t->MEMO), $hora)) {
            throw new DomainException('Pix QR Code sem data, hora ou documento válido. Confira o OFX.');
        }
        $data = DateTimeImmutable::createFromFormat('!Ymd', $dia);
        if (!$data || $data->format('Ymd') !== $dia) {
            throw new DomainException('Data bancária inválida.');
        }
        // O BB pode contabilizar no próximo dia útil. O MEMO traz a data real, sem ano.
        $venda = $data;
        for ($i = 0; $i < 7 && $venda->format('d/m') !== $hora[1]; $i++) {
            $venda = $venda->modify('-1 day');
        }
        if ($venda->format('d/m') !== $hora[1] || (!$devolucao && $venda != $data && substr($numero, 0, 6) !== $venda->format('d') . $hora[2] . $hora[3])) {
            throw new DomainException('Data do Pix divergente do lançamento. Confira o OFX.');
        }
        // O FITID do BB pode variar com a ordem de lançamentos do mesmo valor.
        $id = 'BBPIX:001:3727:' . str_replace('-', '', $esperada) . ':' . $venda->format('Ymd') . ':' . $numero;
        $item = ['data' => $venda->format('Y-m-d') . " $hora[2]:$hora[3]:00", 'credito'=>$data->format('Y-m-d'), 'valor' => $valor, 'doc' => $numero];
        $pessoa = preg_match('/^\s*(\d{11}|\d{14})\b/', substr(trim($t->MEMO), 11), $m) ? $m[1] : '';
        if ($devolucao) {
            $dados['devolucoes'][$id] = $item;
            $pessoas['debito'][$id] = $pessoa;
            continue;
        }
        $porValor[$venda->format('Y-m-d')][$valor][$id] = true;
        $pessoas['credito'][$id] = $pessoa;
        if (isset($dados['itens'][$id])) {
            if ($dados['itens'][$id] !== $item) throw new DomainException('Documento Pix repetido com dados divergentes.');
            $dados['repetidos']++;
        }
        $dados['itens'][$id] = $item;
    }
    // Crédito e devolução devem ocorrer no mesmo dia real, não no dia contábil.
    foreach ($dados['devolucoes'] as $chave => $debito) {
        $possiveis = $mesmaPessoa = [];
        $diaReal = substr($debito['data'], 0, 10);
        foreach ($porValor[$diaReal][$debito['valor']] ?? [] as $id => $_) {
            if ($dados['itens'][$id]['data'] > $debito['data']) continue;
            $origem = $pessoas['credito'][$id];
            $destino = $pessoas['debito'][$chave];
            if ($origem !== '' && $destino !== '') {
                if ($origem !== $destino) continue;
                $mesmaPessoa[] = $id;
            }
            $possiveis[] = $id;
        }
        $candidatos = $mesmaPessoa ?: $possiveis;
        $seguro = count($mesmaPessoa) === 1;
        foreach ($candidatos as $id) {
            $dados['itens'][$id]['devolucao'] = $seguro ? 'Devolvido' : 'Conferir: possível devolução';
        }
        $dados['devolucoes'][$chave]['status'] = !$candidatos ? 'Sem crédito correspondente no mesmo dia'
            : ($seguro ? 'Crédito bloqueado' : 'Conferir vínculo');
    }
    return $dados;
}

function bbPixPrevia(PDO $pdo, array $dados): array
{
    $regra = BB_PIX_CONTAS[$dados['grupo']];
    $consulta = $pdo->prepare("SELECT identificador, data_venda, valor_liquido, valor_bruto, origem
        FROM armazem_conciliacao_recebimentos WHERE empresa_id=1 AND data_venda>=? AND data_venda<?
        AND (origem=? OR (CMCONTADOR={$regra['cm']} AND origem LIKE 'CIELO%' AND bandeira='PIX'))");
    $dias = [];
    $resultado = ['novos'=>[], 'duplicados'=>$dados['repetidos'], 'conferir'=>0, 'total'=>0, 'devolvidos'=>0];
    foreach ($dados['itens'] as $id => $item) {
        $dia = substr($item['data'], 0, 10);
        if (!isset($dias[$dia])) {
            $consulta->execute([$dia, (new DateTimeImmutable($dia))->modify('+1 day')->format('Y-m-d'), $regra['origem']]);
            $dias[$dia] = ['ids'=>[], 'valores'=>[]];
            foreach ($consulta as $r) {
                $dias[$dia]['ids'][$r['identificador']] = true;
                if ($r['origem'] === $regra['origem']) continue;
                foreach ([$r['valor_liquido'], $r['valor_bruto']] as $v) {
                    $dias[$dia]['valores'][number_format($v, 2, '.', '')][substr($r['data_venda'], 11, 5)] = true;
                }
            }
        }
        $minutos = $dias[$dia]['valores'][$item['valor']] ?? [];
        if (isset($item['devolucao'])) {
            $status = $item['devolucao'];
            if (isset($dias[$dia]['ids'][$id])) $status .= ' · já importado, revisar';
            if ($status === 'Devolvido') $resultado['devolvidos']++;
            else $resultado['conferir']++;
        } elseif (isset($dias[$dia]['ids'][$id])) {
            $status = 'Já importado';
            $resultado['duplicados']++;
        } elseif ($minutos) {
            $status = isset($minutos[substr($item['data'], 11, 5)]) ? 'Conferir: Cielo no mesmo minuto' : 'Conferir: mesmo valor na Cielo';
            $resultado['conferir']++;
        } else {
            $status = 'Novo';
            $resultado['novos'][$id] = $item;
            $resultado['total'] += (int)str_replace('.', '', $item['valor']);
        }
        $dados['itens'][$id]['status'] = $status;
    }
    return $resultado + $dados;
}

function bbPixConfirmar(PDO $pdo, array $dados, array $aprovados): int
{
    $pdo->beginTransaction();
    try {
        $novos = bbPixPrevia($pdo, $dados)['novos'];
        $regra = BB_PIX_CONTAS[$dados['grupo']];
        $ins = $pdo->prepare("INSERT INTO armazem_conciliacao_recebimentos
            (empresa_id,origem,CMCONTADOR,data_venda,data_prevista,data_recebimento,valor_bruto,valor_desconto,
             valor_liquido,identificador,id_transacao,arquivo_origem,descricao,pagador,parcela,total_parcelas,status,tipo_operacao,bandeira)
            VALUES (1,?,{$regra['cm']},?,?,?,?,0,?,?,?,?,'BB PIX - QR Code','BANCO DO BRASIL',1,1,'PAGO','P','PIX')");
        $n = 0;
        foreach (array_intersect_key($novos, $aprovados) as $id => $item) {
            $dia = $item['credito'];
            $ins->execute([$regra['origem'], $item['data'], $dia, $dia, $item['valor'], $item['valor'], $id, $item['doc'], $dados['arquivo']]);
            $n++;
        }
        $pdo->commit();
        return $n;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
