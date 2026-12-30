<?php
if (PHP_SAPI!=='cli') exit;
require __DIR__.'/../config/quitacao_confirmar.php';
$db=getenv('SD_TESTE_BANCO');
if (!preg_match('/^teste_quitacao_[0-9a-f]{12}$/D',$db)) exit(2);
$p=new PDO("mysql:host=127.0.0.1;port=33791;dbname=$db;charset=utf8mb4",'root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if ($argv[1]==='estornar') {
    echo json_encode(quitacaoEstorno($p,(int)$argv[2],'solicitar',1,'Teste controlado'));
} elseif ($argv[1]==='pendencias') {
    echo json_encode(quitacaoPendencias($p));
} elseif ($argv[1]==='proteger') {
    $p->beginTransaction();
    try {
        quitacaoProtegerVinculo($p,0,(int)$argv[2]);
        echo 'false';
    } catch (DomainException $e) {
        echo 'true';
    } finally {
        $p->rollBack();
    }
} elseif ($argv[1]==='preparar') {
    $id=quitacaoPreparar($p,(int)$argv[2]);
    if (!$id) throw new RuntimeException('Sem reserva');
    echo json_encode($id);
} else {
    echo quitacaoConferirIncremental($p);
}
