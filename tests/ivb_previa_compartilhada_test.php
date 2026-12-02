<?php
declare(strict_types=1);
require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_previa_fila.php';
require_once __DIR__ . '/../modulos/fechamentodecaixa/ivb_previa_compartilhada.php';
function checarFila($ok) { if (!$ok) { throw new RuntimeException('Falha no fluxo de previa.'); } }
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE ivb_previa_fila_leitura(empresa_id INTEGER PRIMARY KEY, situacao TEXT DEFAULT 'livre', estado BLOB)");
$db->exec('INSERT INTO ivb_previa_fila_leitura(empresa_id) VALUES(1)');
$pedir = static function (&$e, $agora, &$alterar) { return ivbPreviaPedir($e,$agora,$alterar,7,['CR002']); };
$retirar = static function (&$e, $agora, &$alterar) { return ivbPreviaRetirar($e,$alterar,true); };
checarFila(ivbPreviaCanalSql($db,4,$pedir) === null && ivbPreviaCanalSql($db,1,$retirar,'pendente') === null);
$id = ivbPreviaCanalSql($db,1,$pedir)[1]['id'];
checarFila(ivbPreviaCanalSql($db,1,$pedir)[1]['id'] === $id);
checarFila(ivbPreviaCanalSql($db,1,$retirar,'pendente')[1] === ['pedido'=>$id,'ignorar'=>['CR002']]);
checarFila(ivbPreviaCanalSql($db,1,$retirar,'pendente') === null);
$res = ['empresa'=>1, 'formato'=>'superdunga-ivb-cadastros-v1', 'tabelas_ignoradas'=>['CR002']];
$concluir = static function (&$e,$agora,&$alterar) use ($res,$id) {
    return ivbPreviaConcluir($e,$agora,$alterar,['id'=>$id,'previa'=>$res]);
};
checarFila(ivbPreviaCanalSql($db,1,$concluir,'consultando')[0] === 200);
foreach ([7=>200,9=>404] as $usu=>$http) {
    checarFila(ivbPreviaCanalSql($db,1,static function ($e) use ($usu,$id) {return ivbPreviaStatus($e,$usu,$id);})[0] === $http);
}
try {
    ivbPreviaCanalSql($db,1,static function () { throw new LogicException('teste'); });
} catch (LogicException $erro) {}
checarFila(!$db->inTransaction() && $db->query('SELECT situacao FROM ivb_previa_fila_leitura')->fetchColumn() === 'pronta');
echo "OK: fila opt-in, filtros, entrega unica, confirmacao, isolamento e rollback.\n";
if (getenv('IVB_TESTE_MYSQL_TEMPORARIO') === '1') {
    require __DIR__ . '/../config/conexao.php';
    $pdo_master->exec('CREATE TEMPORARY TABLE ivb_previa_ultima_leitura (
        empresa_id INT, usuario_id INT, pedido_id CHAR(32), gerada_unix BIGINT, resultado LONGBLOB,
        PRIMARY KEY(empresa_id,usuario_id))');
    $p = ['empresa'=>1,'gerado_em'=>'2026-12-02T01:00:00Z'];
    $pronta = [200,['situacao'=>'pronta','previa'=>$p]];
    $expirada = [404,[]];
    ivbPreviaMemoriaOperador($pdo_master,1,7,$id,$pronta);
    checarFila(ivbPreviaMemoriaOperador($pdo_master,1,7,$id,$expirada) === $pronta);
    checarFila(ivbPreviaMemoriaOperador($pdo_master,1,9,$id,$expirada) === $expirada);
    checarFila(ivbPreviaMemoriaOperador($pdo_master,4,7,$id,$expirada) === $expirada);
    $velha = $pronta;
    $velha[1]['previa']['gerado_em']='2026-12-01T00:00:00Z';
    ivbPreviaMemoriaOperador($pdo_master,1,7,str_repeat('c',32),$velha);
    checarFila(ivbPreviaMemoriaOperador($pdo_master,1,7,$id,$expirada) === $pronta);
    echo "OK: memoria MySQL temporaria, dono, empresa e ordem dos resultados.\n";
}
