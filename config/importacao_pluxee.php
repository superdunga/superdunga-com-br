<?php
require_once __DIR__ . '/importacao_ton.php';

const PLUXEE_COMERCIAL_CNPJ = '58742902000183';
const PLUXEE_HORA_PADRAO = '10:00:00';

function pluxeeLerXlsx(string $arquivo): array
{
    $zip = new ZipArchive();
    if ($zip->open($arquivo) !== true) throw new RuntimeException('XLSX inválido.');
    try {
        $bytes = 0;
        $planilhas = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $item = $zip->statIndex($i);
            if (!$item || ($bytes += $item['size']) > 16 * 1024 * 1024) {
                throw new RuntimeException('Extrato muito grande. Reduza o período.');
            }
            if (preg_match('#^xl/worksheets/sheet[0-9]+\.xml$#', $item['name'])) $planilhas++;
        }
        if ($planilhas !== 1) throw new RuntimeException('Envie o extrato Pluxee com uma única planilha.');
    } finally {
        $zip->close();
    }
    return tonLerXlsx($arquivo);
}

function pluxeeCentavos(string $valor): int
{
    if (!preg_match('/^R\$\s*(?:\d{1,10}|\d{1,3}(?:\.\d{3}){1,3}),\d{2}$/uD', $valor)) {
        throw new RuntimeException('Valor inválido no extrato Pluxee.');
    }
    return (int)preg_replace('/\D/', '', $valor);
}

function pluxeeData(string $valor): string
{
    $data = DateTimeImmutable::createFromFormat('!d/m/Y', $valor);
    if (!$data || $data->format('d/m/Y') !== $valor) throw new RuntimeException('Data inválida no extrato Pluxee.');
    return $data->format('Y-m-d');
}

function pluxeeHora(string $hora): string
{
    if ($hora === '') return PLUXEE_HORA_PADRAO;
    if (!preg_match('/^(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D', $hora)) {
        throw new RuntimeException('Horário de venda inválido no extrato Pluxee.');
    }
    if (substr_count($hora, ':') === 1) $hora .= ':00';
    return str_pad($hora, 8, '0', STR_PAD_LEFT);
}

function pluxeeVendas(array $linhas): array
{
    $titulos = ['Data do processamento', 'Data da transação', 'Rede de captura', 'Descrição',
        'Número do cartão', 'Número da autorização', 'Valor bruto', 'Origem', 'Data de pagamento'];
    $cnpj = $produto = $cabecalho = false;
    $colHora = null;
    $total = null;
    $vendas = [];
    foreach ($linhas as $i => $linha) {
        $linha = array_map('trim', array_pad($linha, 9, ''));
        if (!array_filter($linha, 'strlen')) continue;
        if (!$cabecalho) {
            if ($linha[0] === 'CNPJ:') {
                if (preg_replace('/\D/', '', $linha[1]) !== PLUXEE_COMERCIAL_CNPJ) {
                    throw new RuntimeException('O CNPJ não corresponde à Comercial da empresa 1.');
                }
                $cnpj = true;
            }
            if ($linha[0] === 'Produto:') {
                if ($linha[1] !== 'PLUXEE ALIMENTACAO') throw new RuntimeException('Produto Pluxee não suportado.');
                $produto = true;
            }
            if ($linha[0] !== $titulos[0]) continue;
            foreach ($linha as $col => $titulo) {
                if (preg_match('/^(hora|horário)( da (transação|venda))?$/iuD', $titulo)) {
                    if ($colHora !== null) throw new RuntimeException('Colunas de horário ambíguas.');
                    $colHora = $col;
                }
            }
            if ($colHora !== null) array_splice($linha, $colHora, 1);
            if (array_slice($linha, 0, 9) !== $titulos) throw new RuntimeException('Layout Pluxee inválido.');
            $cabecalho = true;
            continue;
        }
        $horaColuna = '';
        if ($colHora !== null) {
            $horaColuna = $linha[$colHora] ?? '';
            array_splice($linha, $colHora, 1);
        }
        if ($total !== null && strpos($linha[0], 'OBS.:') === 0) continue;
        if ($total !== null) throw new RuntimeException('Há dados inesperados após o total.');
        if ($linha[5] === 'TOTAL VALOR BRUTO' && $linha[0] === '') {
            $total = pluxeeCentavos($linha[6]);
            continue;
        }
        $partes = preg_split('/\s+/u', $linha[1], 2);
        $data = pluxeeData($partes[0]);
        $hora = pluxeeHora($partes[1] ?? $horaColuna);
        if ($horaColuna !== '' && pluxeeHora($horaColuna) !== $hora) {
            throw new RuntimeException('Horários divergentes na mesma venda Pluxee.');
        }
        $prevista = pluxeeData($linha[8]);
        $centavos = pluxeeCentavos($linha[6]);
        $autorizacao = $linha[5];
        if ($linha[3] !== 'COMPRAS' || !preg_match('/^\d{1,20}$/D', $autorizacao)
            || $centavos <= 0 || $prevista < $data) {
            throw new RuntimeException('Transação Pluxee não reconhecida na linha ' . ($i + 1) . '.');
        }
        $chave = $data . ':' . $autorizacao;
        if (isset($vendas[$chave])) throw new RuntimeException('Autorização repetida no mesmo dia. Confira o extrato.');
        $vendas[$chave] = compact('data', 'hora', 'prevista', 'centavos', 'autorizacao')
            + ['taxa' => intdiv($centavos * 36 + 500, 1000)];
    }
    if (!$cnpj || !$produto || !$cabecalho || !$vendas) throw new RuntimeException('Extrato Pluxee Alimentação incompleto.');
    if ($total !== array_sum(array_column($vendas, 'centavos'))) throw new RuntimeException('Total bruto não confere com as vendas.');
    return array_values($vendas);
}

function pluxeeTravarImportacao(PDO $pdo): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return false;
    if ((int)$pdo->query("SELECT GET_LOCK('superdunga_pluxee_comercial_e1', 5)")->fetchColumn() !== 1) {
        throw new RuntimeException('Outra importação Pluxee está em andamento. Tente novamente.');
    }
    return true;
}

function pluxeeImportarComercial(PDO $pdo, array $vendas, string $arquivo): array
{
    $existe = $pdo->prepare('SELECT valor_bruto, data_prevista FROM armazem_conciliacao_recebimentos WHERE empresa_id=1 AND identificador=?');
    $inserir = $pdo->prepare("INSERT INTO armazem_conciliacao_recebimentos
        (empresa_id, origem, CMCONTADOR, data_venda, data_prevista, valor_bruto,
         valor_desconto, valor_liquido, identificador, autorizacao, numero_estabelecimento,
         id_transacao, arquivo_origem, descricao, pagador, parcela, total_parcelas, status, tipo_operacao, bandeira)
        VALUES (1,'PLUXEE_COMERCIAL',15,?,?,?,?,?,?,?,?,?,?,
          'Pluxee Alimentacao','Pluxee',1,1,'APROVADA','D','Pluxee')");
    $novos = 0;
    $trava = pluxeeTravarImportacao($pdo);
    try {
        $pdo->beginTransaction();
        foreach ($vendas as $v) {
            $data = $v['data'].' '.($v['hora'] ?? PLUXEE_HORA_PADRAO);
            // A chave histórica representa o dia e a autorização, independentemente da hora.
            $id = 'PLUXEE_COMERCIAL:'.PLUXEE_COMERCIAL_CNPJ.':'.$v['data'].' 00:00:00:'.$v['autorizacao'];
            $existe->execute([$id]);
            $anterior = $existe->fetch(PDO::FETCH_ASSOC);
            if ($anterior) {
                if ((int)round($anterior['valor_bruto'] * 100) !== $v['centavos']
                    || substr($anterior['data_prevista'], 0, 10) !== $v['prevista']) {
                    throw new RuntimeException('Autorização já importada com valor ou previsão diferente. Confira a venda.');
                }
                continue;
            }
            $inserir->execute([$data, $v['prevista'], pluxeeDecimal($v['centavos']), pluxeeDecimal($v['taxa']),
                pluxeeDecimal($v['centavos'] - $v['taxa']), $id,
                $v['autorizacao'], PLUXEE_COMERCIAL_CNPJ, $v['autorizacao'], $arquivo]);
            $novos++;
        }
        $pdo->commit();
        return [$novos, count($vendas) - $novos];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    } finally {
        if ($trava) $pdo->query("SELECT RELEASE_LOCK('superdunga_pluxee_comercial_e1')");
    }
}

function pluxeeDecimal(int $centavos): string
{
    return number_format($centavos / 100, 2, '.', '');
}
