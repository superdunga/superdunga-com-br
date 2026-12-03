<?php

require dirname(__DIR__) . '/config/alelo_edi.php';

function linhaAlelo(array $campos): string
{
    $linha = str_repeat(' ', 500);
    foreach ($campos as $campo) {
        $inicio = (int)$campo[0];
        $tamanho = (int)$campo[1];
        $valor = substr(str_pad((string)$campo[2], $tamanho, ' ', STR_PAD_RIGHT), 0, $tamanho);
        $linha = substr_replace($linha, $valor, $inicio - 1, $tamanho);
    }
    return $linha;
}

function conferirAlelo($condicao, string $mensagem): void
{
    if (!$condicao) {
        throw new RuntimeException($mensagem);
    }
}

$headerVenda = linhaAlelo([
    [1, 2, '00'], [3, 15, '6000317874'], [18, 8, '20261106'],
    [26, 8, '20261105'], [34, 8, '20261105'], [43, 7, '0000002'],
    [50, 5, 'ALELO'], [55, 2, '01'], [107, 5, '0021'], [112, 14, '58742902000183'],
]);
$venda = linhaAlelo([
    [1, 2, '01'], [3, 30, 'CHAVE-PAGAMENTO-TESTE'], [48, 15, '123456789012345'],
    [71, 3, '01'], [111, 8, '20261105'], [119, 6, '134500'], [125, 8, '20261106'],
    [133, 1, '+'], [134, 13, '0000004990000'], [147, 1, '+'], [148, 13, '0000004840300'],
    [201, 4, '0048'], [209, 3, '007'], [234, 8, 'TERM0001'], [242, 8, 'AUT00001'],
    [250, 6, '123456'], [279, 18, 'MOVIMENTO-00000001'],
]);
$trailerVenda = linhaAlelo([[1, 2, '99']]);
$arquivoVenda = aleloLerArquivo(implode("\r\n", [$headerVenda, $venda, $trailerVenda]), [
    'origem' => 'ALELO_EDI_COMERCIAL', 'cm_debito' => 15,
]);

conferirAlelo(count($arquivoVenda['registros']) === 1, 'A venda ALELO nao foi interpretada.');
$registro = $arquivoVenda['registros'][0];
conferirAlelo($registro['data_venda'] === '2026-11-05 13:45:00', 'Data da venda incorreta.');
conferirAlelo($registro['data_prevista'] === '2026-11-06', 'Data prevista incorreta.');
conferirAlelo(abs($registro['valor_bruto'] - 4.99) < 0.001, 'Valor bruto incorreto.');
conferirAlelo(abs($registro['valor_liquido'] - 4.84) < 0.001, 'Valor liquido incorreto.');
conferirAlelo($registro['cm'] === 15, 'CM incorreto.');
conferirAlelo($registro['descricao'] === 'ALELO - ALIMENTACAO PAT', 'Descricao incorreta.');

$nomeNaip = '20261203_0419_NAIP_04_TESTE.txt';
$nomes = aleloFiltrarNomesArquivos([
    $nomeNaip, '20261203_0419_ALELO_01_TESTE.txt', '20261203_0322_ALELO_02_TESTE.txt',
    '20261203_0419_ALELO_04_TESTE.txt', '20261203_0419_NAIP_05_TESTE.txt',
    '20261203_0419_NAIP_01_TESTE.txt', '20261204_0419_NAIP_04_TESTE.txt',
], '2026-12-03', '2026-12-03');
conferirAlelo($nomes === ['20261203_0322_ALELO_02_TESTE.txt', '20261203_0419_ALELO_01_TESTE.txt', $nomeNaip],
    'Selecao por nome ou data de processamento incorreta.');
$headerNaip = substr_replace($headerVenda, 'NAIP 04', 49, 7);
$vendaNaip = linhaAlelo([
    [1, 2, '01'], [3, 30, 'CHAVE-NAIP-TESTE'], [48, 15, '123456789012345'],
    [71, 3, '01'], [111, 8, '20261202'], [119, 6, '131509'], [125, 8, '20261204'],
    [133, 1, '+'], [134, 13, '0000011310000'], [147, 1, '+'], [148, 13, '0000010630000'],
    [201, 4, '0057'], [242, 8, '00123456'], [250, 6, '963214'], [279, 18, 'MOV-NAIP-TESTE-001'],
]);
$regraTeste = ['origem' => 'ALELO_EDI_COMERCIAL', 'cm_debito' => 15];
$arquivoNaip = aleloLerArquivo(implode("\r\n", [$headerNaip, $vendaNaip, $vendaNaip,
    substr_replace($vendaNaip, '04', 70, 2), linhaAlelo([[1, 2, '05']]), $trailerVenda]), $regraTeste);
conferirAlelo(count($arquivoNaip['registros']) === 1 && $arquivoNaip['ignorados'] === 1 && !$arquivoNaip['pagamentos'],
    'NAIP deve deduplicar a venda e nao importar ajuste nem resumo.');
$naip = $arquivoNaip['registros'][0];
conferirAlelo($naip['data_venda'] === '2026-12-02 13:15:09' && $naip['data_prevista'] === '2026-12-04'
    && $naip['valor_bruto'] === 11.31 && $naip['valor_liquido'] === 10.63
    && $naip['cm'] === 15 && $naip['descricao'] === 'ALELO - MULTIBENEFICIOS SALDO', 'Campos da venda NAIP incorretos.');
$reemitido = aleloLerArquivo(implode("\r\n", [substr_replace($headerNaip, '0000003', 42, 7), $vendaNaip, $trailerVenda]), $regraTeste);
conferirAlelo($reemitido['registros'][0]['identificador'] === $naip['identificador'], 'Reemissao mudou a chave da venda.');

$headerPagamento = linhaAlelo([
    [1, 2, '00'], [3, 15, '6000317874'], [18, 8, '20261106'],
    [26, 8, '20261105'], [34, 8, '20261105'], [43, 7, '0000002'],
    [50, 5, 'ALELO'], [55, 2, '02'], [107, 5, '0021'], [112, 14, '58742902000183'],
]);
$pagamento = linhaAlelo([
    [1, 2, '02'], [3, 15, '123456789012345'], [26, 15, '6000317874'],
    [41, 30, 'CHAVE-PAGAMENTO-TESTE'], [71, 1, 'R'], [72, 3, '003'],
    [81, 8, '20261106'], [89, 8, '20261106'], [97, 8, '20261106'],
    [105, 1, '+'], [106, 18, '000000000004990000'],
]);
$arquivoPagamento = aleloLerArquivo(implode("\n", [$headerPagamento, $pagamento, $trailerVenda]), [
    'origem' => 'ALELO_EDI_COMERCIAL', 'cm_debito' => 15,
]);
conferirAlelo(count($arquivoPagamento['pagamentos']) === 1, 'O pagamento ALELO nao foi interpretado.');
conferirAlelo(abs($arquivoPagamento['pagamentos'][0]['valor'] - 4.99) < 0.001, 'Valor do pagamento incorreto.');

echo "ALELO EDI: testes concluidos com sucesso.\n";
