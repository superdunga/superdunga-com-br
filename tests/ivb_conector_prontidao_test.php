<?php
declare(strict_types=1);
require __DIR__ . '/../modulos/fechamentodecaixa/ivb_conector_prontidao.php';

function exigir(bool $teste, string $mensagem): void
{
    if (!$teste) {
        throw new RuntimeException($mensagem);
    }
}

$tokenP = bin2hex(random_bytes(32));
$tokenA = bin2hex(random_bytes(32));
$p = hash('sha256', $tokenP);
$a = hash('sha256', $tokenA);
exigir(ivbConectorLado($tokenP, $p, $a) === 'principal', 'Token principal.');
exigir(ivbConectorLado($tokenA, $p, $a) === 'auxiliar', 'Token auxiliar.');
exigir(ivbConectorLado(bin2hex(random_bytes(32)), $p, $a) === null, 'Token desconhecido.');
exigir(ivbConectorLado($tokenP, $p, $p) === null, 'Tokens repetidos.');

$dir = sys_get_temp_dir() . '/sd-ivb-conector-' . bin2hex(random_bytes(8));
if (!mkdir($dir, 0700)) {
    throw new RuntimeException('Pasta temporaria indisponivel.');
}
$dir = realpath($dir);
try {
    $dados = ['identidade' => str_repeat('a', 64), 'somente_leitura' => true];
    exigir(ivbConectorRegistrar($dir, 'principal', $dados + ['lado' => 'auxiliar']) === null, 'Lado declarado proibido.');
    exigir(ivbConectorRegistrar($dir, 'principal', $dados + ['acao' => 'integrar']) === null, 'Acao proibida.');
    exigir(ivbConectorRegistrar($dir, 'principal', array_replace($dados, ['somente_leitura' => false])) === null, 'Escrita proibida.');
    exigir(count(scandir($dir)) === 2, 'Nenhum registro invalido persistido.');

    ivbConectorRegistrar($dir, 'principal', $dados);
    $principal = file_get_contents($dir . '/prontidao-principal.json');
    $dados['identidade'] = str_repeat('b', 64);
    ivbConectorRegistrar($dir, 'auxiliar', $dados);
    exigir(file_get_contents($dir . '/prontidao-principal.json') === $principal, 'Auxiliar nao altera o principal.');
    exigir(json_decode(file_get_contents($dir . '/prontidao-auxiliar.json'), true)['identidade'] === $dados['identidade'], 'Auxiliar registrado.');
    $dados['identidade'] = str_repeat('c', 64);
    ivbConectorRegistrar($dir, 'auxiliar', $dados);
    exigir(json_decode(file_get_contents($dir . '/prontidao-auxiliar.json'), true)['identidade'] === $dados['identidade'], 'Atualizacao atomica.');

    $recibo = $dir . '/prontidao-principal.json';
    $agoraRecibos = strtotime('2026-12-01T17:03:00+00:00');
    $reciboTeste = json_decode($principal, true);
    $reciboTeste['recebido_em_utc'] = '2026-12-01T16:43:00+00:00';
    file_put_contents($recibo, json_encode($reciboTeste));
    $hora = ivbConectorUltimoRecibo($dir, 'principal', $agoraRecibos);
    exigir($hora instanceof DateTimeImmutable, 'Recibo valido lido.');
    exigir($hora->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('H:i:s') === '13:43:00', 'Horario de Brasilia.');
    foreach ([
        ['empresa' => 2],
        ['lado' => 'auxiliar'],
        ['somente_leitura' => false],
        ['identidade' => 'invalida'],
        ['recebido_em_utc' => '2026-12-01T18:43:00+00:00'],
        ['recebido_em_utc' => '2026-11-31T16:43:00+00:00'],
    ] as $alteracao) {
        file_put_contents($recibo, json_encode(array_replace($reciboTeste, $alteracao)));
        exigir(ivbConectorUltimoRecibo($dir, 'principal', $agoraRecibos) === null, 'Recibo invalido rejeitado.');
    }
    exigir(ivbConectorUltimoRecibo($dir, '../piloto', $agoraRecibos) === null, 'Lado fora do escopo.');
    file_put_contents($recibo, json_encode($reciboTeste));
    exigir(ivbConectorLerRecibo($dir, 'principal', $agoraRecibos)['caminho'] === null, 'Recibo legado nao confirma caminho.');
    foreach (['ESTOQUE.FDB', 'localhost:C:/Dados/ESTOQUE.FDB', "C:/Dados/\nESTOQUE.FDB"] as $invalido) {
        exigir(ivbConectorRegistrar($dir, 'principal', $dados + ['caminho_banco' => $invalido]) === null,
            'Nao aceitar DSN ou caminho invalido.');
    }
    $caminho5 = 'C:\\Dados CMX\\ESTOQUE.FDB';
    ivbConectorRegistrar($dir, 'principal', $dados + ['caminho_banco' => $caminho5], 5);
    exigir(ivbConectorLerRecibo($dir, 'principal', time(), 1) === null, 'Nao mostrar caminho de outra empresa.');
    exigir(ivbConectorLerRecibo($dir, 'principal', time(), 5)['caminho'] === $caminho5, 'Mostrar caminho confirmado.');

    $config = $dir . '/piloto.json';
    $agora = 100000;
    $piloto = ['ativo' => true, 'valido_ate' => $agora + 60, 'principal_sha256' => $p, 'auxiliar_sha256' => $a];
    file_put_contents($config, json_encode($piloto, JSON_THROW_ON_ERROR));
    exigir(ivbConectorConfigPrivada($dir, $agora) === [$dir, $p, $a], 'Configuracao privada valida.');
    exigir(ivbConectorConfigPrivada($dir, $agora + 60) === null, 'Validade expirada.');
    file_put_contents($config, json_encode(array_replace($piloto, ['ativo' => false]), JSON_THROW_ON_ERROR));
    exigir(ivbConectorConfigPrivada($dir, $agora) === null, 'Piloto desativado.');
} finally {
    if (isset($config) && is_file($config)) {
        unlink($config);
    }
    foreach (['principal', 'auxiliar'] as $lado) {
        $arquivo = $dir . '/prontidao-' . $lado . '.json';
        if (is_file($arquivo)) {
            unlink($arquivo);
        }
    }
    rmdir($dir);
}
echo "OK: conectores independentes e somente leitura.\n";
