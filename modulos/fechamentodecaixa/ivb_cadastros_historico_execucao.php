<?php
if (!isset($pdo_master,$empresaId,$secoesIvb['cadastros']) || $secaoIvb !== 'cadastros') { return; }
$escCad = static function ($s) { return htmlspecialchars((string)$s,ENT_QUOTES,'UTF-8'); };
$avisoCad = $_SESSION['ivb_empresas'][$empresaId]['aviso_cad'] ?? '';
unset($_SESSION['ivb_empresas'][$empresaId]['aviso_cad']);
?>
<h2 class="h6">Histórico de execução de cadastros</h2>
<?php if ($avisoCad): ?><p role="status"><?= $escCad($avisoCad) ?></p><?php endif; ?>
<?php try {
    $linhasCad = ivbCadExecHistorico($pdo_master, $empresaId);
    $estadoCad = ivbCadExecEstadoHistorico($linhasCad[0] ?? []);
    $etapasCad = [
        'preparar' => 'Aguardando o servidor principal', 'preparar_retirado' => 'Preparando cadastros',
        'aplicar' => 'Aguardando o servidor auxiliar', 'aplicar_retirado' => 'Aplicando no auxiliar',
        'marcar' => 'Aguardando confirmação no principal', 'marcar_retirado' => 'Confirmando no principal',
        'concluido' => 'Concluído', 'sem_pendencias' => 'Sem pendências', 'falhou' => 'Falhou',
        'conferencia' => 'Aguardando conferência', 'cancelado' => 'Cancelado',
    ];
?>
<?php if ($estadoCad['em_andamento']): ?>
<p class="small text-muted" role="status" data-ivb-cad-versao="<?= $escCad($estadoCad['versao']) ?>">
    Execução em andamento. <a href="?secao=cadastros">Atualizar status</a>
</p>
<script src="ivb_cadastros_historico.js?v=<?= (int)filemtime(__DIR__ . '/ivb_cadastros_historico.js') ?>" defer></script>
<?php endif; ?>
<div class="table-responsive"><table class="table table-sm">
<thead><tr><th>Início (Brasília)</th><th>Última atualização (Brasília)</th><th>Modo</th><th>Operador</th><th>Situação</th><th>Registros no lote</th></tr></thead><tbody>
<?php foreach ($linhasCad as $linhaCad): ?>
<tr><td><?= ivbCadExecHoraBrasilia($linhaCad['inicio']) ?></td><td><?= ivbCadExecHoraBrasilia($linhaCad['alterado']) ?></td>
<td><?= $escCad($linhaCad['modo']) ?></td><td><?= $escCad($linhaCad['operador'] ?? 'Sistema') ?></td>
<td><?= $escCad($etapasCad[$linhaCad['etapa']] ?? str_replace('_', ' ', $linhaCad['etapa'])) ?>
<?php if (!empty($linhaCad['detalhe'])): ?><small class="d-block"><?= $escCad($linhaCad['detalhe']) ?></small><?php endif; ?>
</td><td><?= (int)$linhaCad['quantidade'] ?>
<?php foreach ((json_decode($linhaCad['tabelas'] ?? '',true) ?: []) as $tabCad=>$numCad): ?>
<small class="d-block"><?= $escCad($tabCad) ?>: <?= (int)$numCad ?></small>
<?php endforeach; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php } catch (Throwable $e) { ?><p role="alert">Histórico de cadastros indisponível.</p><?php } ?>
