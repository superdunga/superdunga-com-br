<?php
const VR_COMERCIAL_CNPJ = '58742902000183';

function vrExtratoComercial(string $arquivo, string $ext): array
{
    $limite = 4 * 1024 * 1024;
    if ($ext === 'zip') {
        $zip = new ZipArchive();
        if ($zip->open($arquivo) !== true) throw new RuntimeException('ZIP inválido.');
        try {
            $texto = null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $info = $zip->statIndex($i);
                if (!preg_match('~(?:^|/)extrato_(?:vendas|reembolsos)_vr_[^/]+\.txt$~i', $info['name'])) continue;
                if ($texto !== null || $info['size'] > $limite) throw new RuntimeException('Envie um único extrato VR de até 4 MB.');
                $texto = $zip->getFromIndex($i, $limite + 1);
            }
        } finally {
            $zip->close();
        }
    } elseif ($ext === 'txt') {
        $texto = file_get_contents($arquivo, false, null, 0, $limite + 1);
    } else {
        throw new RuntimeException('Selecione o ZIP ou TXT da VR.');
    }
    if (!$texto || strlen($texto) > $limite) throw new RuntimeException('TXT da VR ausente, vazio ou maior que 4 MB.');
    $linhas = preg_split('/\r\n?|\n/', rtrim($texto, "\r\n"));
    $cab = array_shift($linhas);
    $loja = array_shift($linhas);
    $fim = array_pop($linhas);
    if (substr($fim ?? '', 0, 1) === '9') {
        return ['tipo' => 'reembolsos', 'linhas' => vrGuias($cab, $loja, $linhas, $fim)];
    }
    if (!preg_match('/^0\d{14}01 +000000$/D', $cab) || !preg_match('/^1(\d{14})(\d{8})(\d{8}) +0+1$/D', $loja ?? '', $m)
        || !preg_match('/^3(\d{6}) +\d{6}$/D', $fim ?? '', $f) || (int)$f[1] !== count($linhas)) {
        throw new RuntimeException('Formato ou quantidade de vendas do extrato VR inválidos.');
    }
    if ($m[1] !== VR_COMERCIAL_CNPJ) throw new RuntimeException('CNPJ diferente do Comercial da empresa 1.');
    $data = static function (string $valor): DateTimeImmutable {
        $d = DateTimeImmutable::createFromFormat('!dmY', $valor);
        if (!$d || $d->format('dmY') !== $valor) throw new RuntimeException('Data inválida no extrato VR.');
        return $d;
    };
    $inicio = $data($m[2]);
    $final = $data($m[3]);
    $vendas = [];
    foreach ($linhas as $i => $linha) {
        // Registro fixo do TXT VR Alimentação PAT. Não interpretar outros tipos como vendas.
        if (strlen($linha) !== 200 || !preg_match('/^21(\d{8})([01]\d|2[0-3])([0-5]\d)08(\d{12})\d{6}\*{6}\d{4}   (\d{20})0 +(\d{6})$/D', $linha, $v)
            || (int)$v[6] !== $i + 2 || (int)$v[4] <= 0) {
            throw new RuntimeException('Venda VR não reconhecida na linha ' . ($i + 3) . '.');
        }
        $dia = $data($v[1]);
        if ($dia < $inicio || $dia > $final) throw new RuntimeException('Venda fora do período do extrato.');
        $vendas[] = ['data' => $dia->format('Y-m-d'), 'hora' => $v[2].':'.$v[3],
            'autorizacao' => str_pad(ltrim($v[5], '0'), 6, '0', STR_PAD_LEFT), 'centavos' => (int)$v[4]];
    }
    foreach ($vendas as $i => $v) {
        $vendas[$i]['prevista'] = (new DateTimeImmutable($v['data']))->modify('+15 days')->format('Y-m-d');
        $vendas[$i]['taxa'] = intdiv($v['centavos'] * 36 + 500, 1000);
    }
    return ['tipo' => 'vendas', 'linhas' => $vendas];
}

// Os dois arquivos têm identificadores diferentes para o mesmo movimento.
function vrTravarImportacao(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return false;
    if ((int)$pdo->query("SELECT GET_LOCK('superdunga_vr_comercial_e1', 5)")->fetchColumn() !== 1) {
        throw new RuntimeException('Outra importação VR está em andamento. Tente novamente.');
    }
    return true;
}

function vrImportarComercial(PDO $pdo, array $vendas, string $arquivo): array
{
    $existe = $pdo->prepare('SELECT id FROM armazem_conciliacao_recebimentos WHERE empresa_id=1 AND identificador=?');
    $inserir = $pdo->prepare("INSERT INTO armazem_conciliacao_recebimentos
        (empresa_id, origem, CMCONTADOR, data_venda, data_prevista, valor_bruto,
         valor_desconto, valor_liquido, identificador, autorizacao, numero_estabelecimento,
         id_transacao, arquivo_origem, descricao, pagador, parcela, total_parcelas, status, tipo_operacao, bandeira)
        VALUES (1,'VR_COMERCIAL',15,?,?,?,?,?,?,?,?,?,?,
          'VR Alimentacao PAT','VR',1,1,'APROVADA','D','VR')");
    $novos = 0;
    $guia = $pdo->prepare("SELECT id FROM armazem_conciliacao_recebimentos
        WHERE empresa_id=1 AND origem='VR_COMERCIAL' AND CMCONTADOR=15 AND numero_estabelecimento=?
        AND data_venda >= ? AND data_venda < ? AND descricao LIKE 'VR Alimentacao PAT - Guia %' LIMIT 1");
    $cortes = [];
    $trava = vrTravarImportacao($pdo);
    try {
        $pdo->beginTransaction();
        foreach ($vendas as $v) {
            $data = $v['data'].' '.$v['hora'].':00';
            $id = 'VR_COMERCIAL:'.VR_COMERCIAL_CNPJ.':'.$data.':'.$v['autorizacao'];
            $existe->execute([$id]);
            if ($existe->fetchColumn() !== false) continue;
            if (!isset($cortes[$v['data']])) {
                $amanha = (new DateTimeImmutable($v['data']))->modify('+1 day')->format('Y-m-d');
                $guia->execute([VR_COMERCIAL_CNPJ, $v['data'], $amanha]);
                if ($guia->fetchColumn() !== false) {
                    throw new RuntimeException('Já existe guia VR no corte de '.date('d/m/Y', strtotime($v['data'])).'. Nenhuma venda importada para evitar duplicidade.');
                }
                $cortes[$v['data']] = true;
            }
            $inserir->execute([$data, $v['prevista'], vrDecimal($v['centavos']), vrDecimal($v['taxa']),
                vrDecimal($v['centavos'] - $v['taxa']), $id,
                $v['autorizacao'], VR_COMERCIAL_CNPJ, $v['autorizacao'], $arquivo]);
            $novos++;
        }
        $pdo->commit();
        return [$novos, count($vendas) - $novos];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($trava) $pdo->query("SELECT RELEASE_LOCK('superdunga_vr_comercial_e1')");
    }
}

function vrDecimal(int $centavos): string
{
    return number_format($centavos / 100, 2, '.', '');
}

function vrDataGuia(string $texto): string
{
    $data = DateTimeImmutable::createFromFormat('!d/m/Y', $texto);
    if (!$data || $data->format('d/m/Y') !== $texto) throw new RuntimeException('Data inválida na guia VR.');
    return $data->format('Y-m-d');
}

function vrGuias(string $cab, string $loja, array $linhas, string $fim): array
{
    if (!preg_match('/^0\d{14}01 +000001$/D', $cab)
        || !preg_match('~^1([\d./-]{18})([\d/]{10})([\d/]{10}) +0+2$~D', $loja, $m)
        || preg_replace('/\D/', '', $m[1]) !== VR_COMERCIAL_CNPJ
        || !preg_match('/^9(\d{6}) +(\d{6})$/D', $fim, $rodape)
        || (int)$rodape[2] !== count($linhas) + 3) {
        throw new RuntimeException('Reembolso inválido ou CNPJ diferente do Comercial.');
    }
    $inicio = vrDataGuia($m[2]);
    $final = vrDataGuia($m[3]);
    $guias = [];
    $guia = null;
    foreach ($linhas as $i => $linha) {
        if ((int)substr($linha, -6) !== $i + 3) throw new RuntimeException('Sequência inválida no reembolso.');
        $texto = rtrim(substr($linha, 0, -6));
        if (!$guia && preg_match('~^2(\d{10})Alimentação PAT\s*0*266313400269\s*([^\d]+?)(\d{2}/\d{2}/\d{4})(\d{2}/\d{2}/\d{4})0*R\$ ([0-9]+)[.,](\d\d)0*R\$ ([0-9]+)[.,](\d\d)$~uD', $texto, $m)) {
            $guia = ['numero' => ltrim($m[1], '0'), 'status' => trim($m[2]), 'data' => vrDataGuia($m[3]),
                'prevista' => vrDataGuia($m[4]), 'centavos' => (int)($m[5].$m[6]), 'liquido' => (int)($m[7].$m[8])];
            $vendas = $taxa = 0;
            if (!$guia['numero'] || !in_array($guia['status'], ['Em processamento', 'Pago', 'Efetuado', 'Programado'], true)
                || $guia['data'] < $inicio || $guia['data'] > $final || $guia['prevista'] < $guia['data']) {
                throw new RuntimeException('Situação ou período da guia VR não reconhecido.');
            }
        } elseif ($guia && preg_match('/^3Vendas Alimentação PAT +(\d+)$/uD', $texto, $m)) {
            $vendas += (int)$m[1];
        } elseif ($guia && preg_match('/^3Taxa de Serviços +0*-(\d+)$/uD', $texto, $m)) {
            $taxa += (int)$m[1];
        } elseif ($guia && preg_match('/^4VALOR LIQUIDO +(\d+)$/D', $texto, $m)) {
            if (!$vendas || $vendas !== $guia['centavos'] || $vendas - $taxa !== $guia['liquido']
                || $guia['liquido'] !== (int)$m[1] || isset($guias[$guia['numero']])) {
                throw new RuntimeException('Guia repetida ou valores divergentes no reembolso VR.');
            }
            $guia['taxa'] = $taxa;
            $guias[$guia['numero']] = $guia;
            $guia = null;
        } else {
            throw new RuntimeException('Detalhe de reembolso não reconhecido na linha '.($i + 3).'.');
        }
    }
    if ($guia || count($guias) !== (int)$rodape[1]) throw new RuntimeException('Extrato de reembolsos incompleto.');
    return array_values($guias);
}

// Uma guia não identifica autorizações individuais. Só vincular o corte completo.
function vrConferirGuias(PDO $pdo, array $guias, bool $travar = false): array
{
    $consulta = $pdo->prepare("SELECT id, data_venda, data_prevista, valor_bruto, valor_desconto, valor_liquido,
        descricao, data_recebimento FROM armazem_conciliacao_recebimentos
        WHERE empresa_id=1 AND origem='VR_COMERCIAL' AND CMCONTADOR=15 AND numero_estabelecimento=?
        AND ((data_venda >= ? AND data_venda < ?) OR descricao=?) ORDER BY id".
        ($travar && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : ''));
    $cortes = array_count_values(array_column($guias, 'data'));
    foreach ($guias as $i => $g) {
        $descricao = 'VR Alimentacao PAT - Guia '.$g['numero'];
        $amanha = (new DateTimeImmutable($g['data']))->modify('+1 day')->format('Y-m-d');
        $consulta->execute([VR_COMERCIAL_CNPJ, $g['data'], $amanha, $descricao]);
        $rows = $consulta->fetchAll(PDO::FETCH_ASSOC);
        $soma = 0;
        $motivo = '';
        foreach ($rows as $r) {
            $soma += (int)round($r['valor_bruto'] * 100);
            if (substr($r['data_venda'], 0, 10) !== $g['data']
                || !in_array($r['descricao'], ['VR Alimentacao PAT', $descricao], true)) {
                $motivo = 'Vínculo de guia conflitante';
            }
        }
        if ($cortes[$g['data']] !== 1) $motivo = 'Mais de uma guia no corte';
        elseif ($rows && $soma !== $g['centavos']) $motivo = 'Bruto do corte divergente';
        $guias[$i]['criar'] = !$rows && !$motivo;
        $alteracoes = [];
        if (!$motivo) {
            // Rateio cumulativo em centavos: a soma sempre fecha com a guia.
            $acumulado = $distribuido = 0;
            foreach ($rows as $r) {
                $bruto = (int)round($r['valor_bruto'] * 100);
                $acumulado += $bruto;
                $parcial = (int)round($acumulado / $soma * $g['taxa']);
                $taxa = $parcial - $distribuido;
                $distribuido = $parcial;
                if ($r['descricao'] === $descricao && $r['data_prevista'] === $g['prevista']
                    && (int)round($r['valor_desconto'] * 100) === $taxa
                    && (int)round($r['valor_liquido'] * 100) === $bruto - $taxa) continue;
                if ($r['data_recebimento']) {
                    $motivo = 'Recebível já liquidado';
                    $alteracoes = [];
                    break;
                }
                $alteracoes[] = [$g['prevista'], vrDecimal($taxa), vrDecimal($bruto - $taxa), $descricao, $r['id']];
            }
        }
        $guias[$i]['motivo'] = $motivo;
        $guias[$i]['alteracoes'] = $alteracoes;
    }
    return $guias;
}

function vrAplicarGuias(PDO $pdo, array $previa, string $arquivo): array
{
    $trava = vrTravarImportacao($pdo);
    try {
        $pdo->beginTransaction();
        $guias = vrConferirGuias($pdo, $previa, true);
        if ($guias !== $previa) throw new RuntimeException('O corte mudou. Gere outra prévia.');
        $stmt = $pdo->prepare("UPDATE armazem_conciliacao_recebimentos SET data_prevista=?, valor_desconto=?,
            valor_liquido=?, descricao=? WHERE id=? AND empresa_id=1 AND origem='VR_COMERCIAL' AND CMCONTADOR=15");
        $inserir = $pdo->prepare("INSERT INTO armazem_conciliacao_recebimentos
            (empresa_id, origem, CMCONTADOR, data_venda, data_prevista, valor_bruto, valor_desconto,
            valor_liquido, identificador, numero_estabelecimento, id_transacao, arquivo_origem, descricao,
            pagador, parcela, total_parcelas, status, tipo_operacao, bandeira)
            VALUES (1,'VR_COMERCIAL',15,?,?,?,?,?,?,?,?,?,?,'VR',1,1,'APROVADA','D','VR')");
        $novos = $total = 0;
        foreach ($guias as $guia) {
            if ($guia['motivo']) throw new RuntimeException($guia['motivo']);
            if ($guia['criar']) {
                $numero = $guia['numero'];
                $inserir->execute([$guia['data'].' 00:00:00', $guia['prevista'], vrDecimal($guia['centavos']),
                    vrDecimal($guia['taxa']), vrDecimal($guia['liquido']), 'VR_COMERCIAL:GUIA:'.VR_COMERCIAL_CNPJ.':'.$numero,
                    VR_COMERCIAL_CNPJ, $numero, $arquivo, 'VR Alimentacao PAT - Guia '.$numero]);
                $novos++;
            }
            foreach ($guia['alteracoes'] as $dados) {
                $stmt->execute($dados);
                $total++;
            }
        }
        $pdo->commit();
        return [$novos, $total];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($trava) $pdo->query("SELECT RELEASE_LOCK('superdunga_vr_comercial_e1')");
    }
}
