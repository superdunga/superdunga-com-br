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
                if (!preg_match('~(?:^|/)extrato_vendas_vr_[^/]+\.txt$~i', $info['name'])) continue;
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
    if (!$texto || strlen($texto) > $limite) throw new RuntimeException('Selecione o extrato de vendas VR (extrato_sales_vr.zip) com TXT de até 4 MB.');
    $linhas = preg_split('/\r\n?|\n/', rtrim($texto, "\r\n"));
    $cab = array_shift($linhas);
    $loja = array_shift($linhas);
    $fim = array_pop($linhas);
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
    $trava = vrTravarImportacao($pdo);
    try {
        $pdo->beginTransaction();
        foreach ($vendas as $v) {
            $data = $v['data'].' '.$v['hora'].':00';
            $id = 'VR_COMERCIAL:'.VR_COMERCIAL_CNPJ.':'.$data.':'.$v['autorizacao'];
            $existe->execute([$id]);
            if ($existe->fetchColumn() !== false) continue;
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
