<?php
declare(strict_types=1);
require __DIR__ . '/../modulos/fechamentodecaixa/ivb_cadastros_https.php';

function verificar(bool $ok, string $mensagem): void
{
    if (!$ok) {
        throw new RuntimeException($mensagem);
    }
}

$estado = null;
$ids = ['principal' => str_repeat('a', 64), 'auxiliar' => str_repeat('b', 64)];
$ignorar = array_diff(array_keys(IVB_CADASTROS_TABELAS), ['EST003', 'EST004']);
verificar(ivbCadastrosAbrir($estado, 100, $ignorar, [])[0] === 422, 'Sem identidades.');
verificar(ivbCadastrosAbrir($estado, 100, $ignorar, $ids)[0] === 201, 'Lote aberto.');
verificar(ivbCadastrosAbrir($estado, 100, $ignorar, $ids)[0] === 409, 'Segundo lote bloqueado.');
$p = ['id' => $estado['id'], 'identidade' => $ids['principal'], 'somente_leitura' => true,
      'tabelas' => ['EST003' => ['1|2', '1|3'], 'EST004' => ['000001', '000002']]];
$a = array_replace($p, ['identidade' => $ids['auxiliar'],
    'tabelas' => ['EST003' => ['1|3', '2|4'], 'EST004' => ['000002', '000003']]]);
verificar(ivbCadastrosAceitar($estado, 'auxiliar', $p)[0] === 422, 'Identidade do outro lado bloqueada.');
verificar(ivbCadastrosAceitar($estado, 'principal', array_replace($p, ['id' => 'antigo']))[0] === 409, 'Lote antigo bloqueado.');
verificar(ivbCadastrosAceitar($estado, 'principal', array_replace($p, ['somente_leitura' => false]))[0] === 422, 'Escrita fora do contrato.');
verificar(ivbCadastrosAceitar($estado, 'principal', $p)[0] === 200, 'Principal registrado.');
verificar(ivbCadastrosAceitar($estado, 'principal', $p)[0] === 200, 'Repeticao identica.');
verificar(ivbCadastrosManifesto($estado, 'principal')[1]['lote'] === null, 'Lado ja entregue.');
verificar(ivbCadastrosResumo($estado)['situacao'] === 'aguardando', 'Sem relatorio parcial.');
verificar(ivbCadastrosAceitar($estado, 'auxiliar', $a)[0] === 200, 'Auxiliar registrado.');
$resumo = ivbCadastrosResumo($estado);
verificar($resumo['situacao'] === 'concluido', 'Relatorio concluido.');
foreach ($resumo['tabelas'] as $tabela) {
    verificar($tabela['incluir'] === 1 && $tabela['atualizar'] === 1 && $tabela['sem_acao'] === 1, 'Comparacao por chave.');
}
verificar(strpos(json_encode($resumo), $ids['principal']) === false, 'Sem identidade no painel.');
$hist = ivbHistoricoMontar($estado, 1, 100);
verificar($hist['tabelas']['EST004']['novos'] === ['000001'] && $hist['tabelas']['EST004']['existentes'] === 1
    && !$hist['comparado'] && !isset($hist['identidades']), 'Historico sem inventar diferencas de campos.');
$coletas = [];
foreach ($ids as $lado => $hash) {
    $coletas[$lado] = ['lote'=>$estado['id'], 'empresa'=>1, 'lado'=>$lado, 'somente_leitura'=>true,
        'tabelas'=>['EST003'=>['1|3'=>['DESCRICAO'=>$ids['principal']]], 'EST004'=>['000002'=>['PRECO'=>$hash]]]];
}
$detalhe = ivbHistoricoMontar($estado, 1, 100, $coletas);
verificar($detalhe['tabelas']['EST003']['diferentes'] === [] && $detalhe['tabelas']['EST004']['diferentes'] === [
    ['chave'=>'000002','campos'=>['PRECO']]], 'Comparacao por tabela, codigo e campo.');
$recusou = false;
try { ivbHistoricoMontar($estado, 5, 100, $coletas); } catch (RuntimeException $e) { $recusou = true; }
verificar($recusou, 'Nao guardar historico de outra empresa.');

$dir = sys_get_temp_dir() . '/sd-ivb-previa-piloto-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$dir = realpath($dir);
try {
    ivbCadastrosFila($dir, static function (&$fila) use ($estado) {
        $fila = $estado;
        return [200, []];
    });
    $arq = $dir . '/cadastros-ultima-concluida.json';
    $copia = file_get_contents($arq);
    verificar(json_decode($copia, true)['lote'] === $estado['id'], 'Preserva lote concluido.');
    $ret = ivbCadastrosFila($dir, 'ivbCadastrosResumo');
    verificar($ret['situacao'] === 'sem_lote' && file_get_contents($arq) === $copia,
        'A expiracao da fila nao apaga nem reativa a previa arquivada.');
    $piloto = ['ativo' => true, 'valido_ate' => 150, 'principal_sha256' => str_repeat('c', 64),
        'auxiliar_sha256' => str_repeat('d', 64),
        'recibos_utc' => ['principal' => '2026-12-01T16:43:00+00:00', 'auxiliar' => '2026-12-01T17:02:55+00:00']];
    file_put_contents($dir . '/cadastros-piloto.json', json_encode($piloto));
    foreach ($ids as $lado => $identidade) {
        file_put_contents($dir . '/prontidao-' . $lado . '.json', json_encode(['empresa' => 1, 'lado' => $lado,
            'somente_leitura' => true, 'identidade' => $identidade, 'recebido_em_utc' => $piloto['recibos_utc'][$lado]]));
    }
    verificar(ivbCadastrosConfigPrivada($dir, 100) === [$dir, str_repeat('c', 64), str_repeat('d', 64), $ids],
        'Apenas recibos aprovados liberam as credenciais proprias.');
    verificar(ivbCadastrosConfigPrivada($dir, 151) === null, 'Expiracao do piloto.');
    $piloto['recibos_utc']['principal'] = '2026-12-01T16:44:00+00:00';
    file_put_contents($dir . '/cadastros-piloto.json', json_encode($piloto));
    verificar(ivbCadastrosConfigPrivada($dir, 100) === null, 'Recibo substituido nao libera o piloto.');
} finally {
    foreach (['cadastros-piloto', 'prontidao-principal', 'prontidao-auxiliar', 'cadastros-ultima-concluida', 'cadastros-v1'] as $nome) {
        $f = $dir . '/' . $nome . '.json';
        if (is_file($f)) {
            unlink($f);
        }
    }
    if (is_file($dir . '/cadastros-v1.lock')) { unlink($dir . '/cadastros-v1.lock'); }
    rmdir($dir);
}
echo "Previa de cadastros HTTPS: OK.\n";
