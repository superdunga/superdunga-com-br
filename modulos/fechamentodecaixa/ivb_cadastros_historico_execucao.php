<?php
if (!isset($pdo_master,$empresaId,$secoesIvb['cadastros']) || $secaoIvb !== 'cadastros') { return; }
$escCad = static function ($s) { return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8'); };
$avisoCad = $_SESSION['ivb_empresas'][$empresaId]['aviso_cad'] ?? '';
unset($_SESSION['ivb_empresas'][$empresaId]['aviso_cad']);
?>
<h2 class="h6">Histórico de execução de cadastros</h2>
<p>Automático: <?= ivbEmpresaEnv($empresaId,'IVB_CADASTROS_AUTO') === 'S' ? 'a cada 30 minutos' : 'desligado' ?></p>
<?php if ($avisoCad): ?><p role="status"><?= $escCad($avisoCad) ?></p><?php endif; ?>
<?php try {
    $qCad=$pdo_master->prepare('SELECT inicio,alterado,modo,operador,etapa,quantidade,tabelas,detalhe FROM ivb_cadastros_execucoes WHERE empresa=? ORDER BY inicio DESC,id DESC LIMIT 100');
    $qCad->execute([$empresaId]);
    $horaCad=static function($s) { return (new DateTimeImmutable($s,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m/Y H:i:s'); };
?>
<div class="table-responsive"><table class="table table-sm">
<thead><tr><th>Início</th><th>Última atualização</th><th>Modo</th><th>Operador</th><th>Situação</th><th>Registros no lote</th></tr></thead><tbody>
<?php foreach ($qCad as $linhaCad): ?>
<tr><td><?= $horaCad($linhaCad['inicio']) ?></td><td><?= $horaCad($linhaCad['alterado']) ?></td>
<td><?= $escCad($linhaCad['modo']) ?></td><td><?= $escCad($linhaCad['operador'] ?? 'Sistema') ?></td>
<td><?= $escCad(str_replace('_',' ',$linhaCad['etapa']).' '.$linhaCad['detalhe']) ?></td><td><?= (int)$linhaCad['quantidade'] ?>
<?php foreach ((json_decode($linhaCad['tabelas'] ?? '',true) ?: []) as $tabCad=>$numCad): ?>
<small><?= $escCad($tabCad) ?>: <?= (int)$numCad ?></small>
<?php endforeach; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php } catch (Throwable $e) { ?><p role="alert">Histórico de cadastros indisponível.</p><?php } ?>
