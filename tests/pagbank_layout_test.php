<?php
require dirname(__DIR__) . '/config/importacao_pagbank.php';

function conferirPagbank($esperado, $obtido): void
{
    if ($esperado !== $obtido) {
        throw new RuntimeException(var_export([$esperado, $obtido], true));
    }
}

$regra = ['empresa_id' => 5, 'estabelecimento' => 'COMERCIAL CMX LTDA', 'cm_debito' => 3, 'cm_credito' => 2, 'cm_pix' => 12];
$novo = [
    ['Data da Transacao', 'Adquirente', 'Estabelecimento', 'Codigo da Transacao', 'Codigo NSU',
        'Tipo de Transacao', 'Status', 'Valor bruto (R$)', 'Taxa (R$)', 'Valor liquido (R$)'],
    ['02/12/2026 13:15:09', 'Pagbank', '-', 'deb-01', '0101', 'Debito Mastercard', 'Aprovada', '50,00', '-1,20', '48,80'],
    ['02/12/2026 13:20:00', 'Pagbank', 'COMERCIAL CMX LTDA', 'cred-01', '0102', 'Credito Visa Parcelado 2x', 'Aprovada', 15, 1, 14],
    ['02/12/2026 14:10:00', 'Pagbank', '', 'pix-01', '', 'Pix', 'Aprovada', 8, 0, 8],
    ['02/12/2026 14:11:00', 'Pagbank', '-', 'pix-02', '', 'Pix', 'Cancelada', 8, 0, 8],
];
$resultado = pagbankInterpretarLinhas($novo, $regra);
$vendas = array_values($resultado['registros']);
conferirPagbank(1, $resultado['ignorados_status']);
conferirPagbank([3, 2, 12], array_column($vendas, 'cm'));
conferirPagbank(['D', 'C', 'P'], array_column($vendas, 'tipo_operacao'));
conferirPagbank(['MASTERCARD', 'VISA', ''], array_column($vendas, 'bandeira'));
conferirPagbank([1, 2, 1], array_column($vendas, 'total_parcelas'));
conferirPagbank(['2026-12-03', '2026-12-03', '2026-12-02'], array_column($vendas, 'data_prevista'));
conferirPagbank(1.2, $vendas[0]['valor_desconto']);
conferirPagbank('0101', $vendas[0]['nsu']);
conferirPagbank('pix-01', $vendas[2]['nsu']);

$antigo = [
    ['Nome cliente', 'Codigo da transacao', 'Data da transacao', 'Data prevista de liberacao', 'Bandeira',
        'Forma de pagamento', 'Parcela', 'Valor bruto', 'Valor taxa', 'Valor liquido', 'Status', 'Codigo NSU', 'Identificacao da maquininha'],
    ['COMERCIAL CMX LTDA', 'cred-01', '02/12/2026 13:20:00', '17/12/2026', 'VISA', 'Credito', '2x', 15, 1, 14, 'Aprovada', '0102', 'ABC'],
];
$legado = array_values(pagbankInterpretarLinhas($antigo, $regra)['registros'])[0];
conferirPagbank('2026-12-17', $legado['data_prevista']);
conferirPagbank('ABC', $legado['terminal']);
conferirPagbank($legado['identificador'], $vendas[1]['identificador']);

foreach ([[array_replace($regra, ['empresa_id' => 4]), 1, 'Pagbank', 'somente para a empresa 5'],
          [$regra, 1, 'Outra', 'adquirente nao e PagBank'], [$regra, 2, 'OUTRA EMPRESA', 'nao pertence']] as $caso) {
    [$regraTeste, $coluna, $valor, $mensagem] = $caso;
    $arquivoErrado = $novo;
    $arquivoErrado[1][$coluna] = $valor;
    try {
        pagbankInterpretarLinhas($arquivoErrado, $regraTeste);
        throw new LogicException('Layout invalido foi aceito.');
    } catch (RuntimeException $erro) {
        conferirPagbank(true, strpos($erro->getMessage(), $mensagem) !== false);
    }
}

echo "PagBank: ambos os layouts, classificacao e chave de deduplicacao conferidos.\n";
