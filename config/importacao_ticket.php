<?php
require_once __DIR__ . '/importacao_ton.php';

function ticketRegistrosComercial(string $arquivo): array
{
    $cnpj = '58742902000183';
    $titulos = ['Data da Transação', 'Nº Transação', 'Produto', 'Vl Transação', 'Nº Reembolso', 'Código Cliente', 'CNPJ'];
    $mapa = [];
    $empresaOk = false;
    $registros = [];
    foreach (tonLerXlsx($arquivo) as $linha) {
        $linha = array_map('trim', $linha);
        if (!$mapa) {
            if (($linha[0] ?? '') === 'CNPJ:') $empresaOk = preg_replace('/\D/', '', $linha[1] ?? '') === $cnpj;
            if (($linha[0] ?? '') !== $titulos[0]) continue;
            foreach ($titulos as $titulo) {
                $i = array_search($titulo, $linha, true);
                if ($i === false) throw new RuntimeException('Layout Ticket não reconhecido.');
                $mapa[] = $i;
            }
            if (!$empresaOk) throw new RuntimeException('CNPJ do relatório diferente da Comercial.');
            continue;
        }
        if (!array_filter($linha, 'strlen')) continue;
        [$data, $numero, $produto, $valor, $reembolso, $cliente, $doc] = array_map(function ($i) use ($linha) { return $linha[$i] ?? ''; }, $mapa);
        $dt = DateTimeImmutable::createFromFormat('!d/m/Y H:i', $data);
        if (!$dt || $dt->format('d/m/Y H:i') !== $data || !ctype_digit($numero) || $produto !== 'TAE'
            || preg_replace('/\D/', '', $doc) !== $cnpj || !preg_match('/^(?:R\$\s*)?(?:\d+|\d{1,3}(?:\.\d{3})+),\d{2}$/u', $valor)) {
            throw new RuntimeException('Transação Ticket inválida ou de outro produto/CNPJ. Nenhuma linha importada.');
        }
        $centavos = (int)preg_replace('/\D/', '', $valor);
        if ($centavos <= 0) throw new RuntimeException('Valor Ticket inválido.');
        $taxa = (int)round($centavos * 0.036);
        $registros[] = [$dt->format('Y-m-d H:i:s'), $dt->modify('+15 days')->format('Y-m-d'),
            $centavos / 100, $taxa / 100, ($centavos - $taxa) / 100,
            'TICKET-' . $dt->format('Ymd') . '-' . $numero, $numero, $cliente];
    }
    if (!$mapa || !$registros) throw new RuntimeException('Nenhuma transação Ticket encontrada.');
    return $registros;
}
