<?php
if (!isset($painel,$h,$empresaId)) exit;
$moeda = static function ($v) { return 'R$ '.number_format((float)$v,2,',','.'); };
$nomeConta = static function ($id) use ($painel) {
    return $id.' · '.($painel['contas'][$id] ?? 'Indisponível');
};
$f = $painel['filtros'];
?>
<form method="get" class="row g-2 mb-3 align-items-end">
<?php foreach (['origem'=>['Origem','origens'],'cm'=>['CM','cms'],'estado'=>['Situação da baixa','estados']] as $key=>$op): ?>
<label class="<?= $key==='cm'?'col-4 col-lg-1':($key==='origem'?'col-8 col-lg-3':'col-12 col-lg-2') ?>">
    <?= $op[0] ?>
    <select name="<?= $key ?>" class="form-select form-select-sm">
        <option value="">Todos</option>
        <?php foreach ($painel[$op[1]] as $valor): ?>
        <option value="<?= $h($valor) ?>" <?= (string)$valor===$f[$key]?'selected':'' ?>><?= $h($valor) ?></option>
        <?php endforeach; ?>
    </select>
</label>
<?php endforeach; ?>
<?php foreach (['de'=>'Previsão de','ate'=>'Até'] as $key=>$rotulo): ?>
<label class="col-6 col-lg-2"><?= $rotulo ?>
    <input type="date" class="form-control form-control-sm" name="<?= $key ?>" value="<?= $h($f[$key]) ?>">
</label>
<?php endforeach; ?>
<div class="col-lg-2"><button class="btn btn-sm btn-primary">Filtrar</button>
<a class="btn btn-sm btn-outline-secondary" href="quitacao_automatica.php">Limpar</a></div>
</form>
<?php if (!$instalado): ?><div class="alert alert-warning">Histórico de quitação indisponível.</div><?php endif; ?>
<?php if (!$painel['config']): ?><div class="alert alert-warning">Configuração de contas indisponível.</div><?php endif; ?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
    <h2 class="h5 mb-0">Contas por origem e CM · Empresa <?= $empresaId ?></h2>
    <?php if ($painel['config'] && moduloPermitido($pdo_master,$empresaId,'financeiro_config_recebiveis')): ?>
    <a class="btn btn-sm btn-outline-primary" href="config_recebiveis.php">Configurar contas</a>
    <?php endif; ?>
</div>
<div class="table-responsive mb-3">
<table class="table table-sm table-hover align-middle bg-white">
<thead><tr><th>Origem</th><th>CM</th><th>Intermediária</th><th>Baixa</th><th>Automação</th><th></th></tr></thead>
<tbody>
<?php foreach ($painel['pares'] as $par):
    $piloto = $empresaId===1 && !empty($par['versao']) && !empty($par['contabaixa']) && $painel['agendaResumo'];
    $resumo = $painel['agendaResumo'];
    $status = 'Não habilitada';
    if ($piloto) {
        $individual=$resumo['individual'] ?? [];
        $doPar=($individual['origem'] ?? '')===$par['origem'] && ($individual['CMCONTADOR'] ?? 0)==$par['CMCONTADOR'];
        $status = $resumo['ativa']!=='S' ? 'Pausada' : (['INDIVIDUAL'=>$doPar?'Individual · CR '.(int)$resumo['cr_piloto']:'Sem autorização',
            'REAL'=>'Geral','PREVIA'=>'Prévia'][$resumo['modo'] ?? 'PREVIA'] ?? 'Verificar');
    }
    $url = '?'.http_build_query(['origem'=>$par['origem'],'cm'=>$par['CMCONTADOR']]);
?>
<tr>
    <td><?= $h($par['origem']) ?></td><td><?= (int)$par['CMCONTADOR'] ?></td>
    <td><?= !empty($par['containterm'])?$h($nomeConta($par['containterm'])):(!empty($par['contabaixa'])?'Direta':'-') ?></td>
    <td><?= !empty($par['contabaixa'])?$h($nomeConta($par['contabaixa'])):'Não configurada' ?></td>
    <td><span class="badge <?= $piloto?'text-bg-primary':'text-bg-secondary' ?>"><?= $h($status) ?></span></td>
    <td class="text-end"><a href="<?= $piloto?'?#agenda':$h($url).'#ordens' ?>"><?= $piloto?'Ver agenda':'Ver ordens' ?></a></td>
</tr>
<?php endforeach; ?>
<?php if (!$painel['pares']): ?><tr><td colspan="6">Nenhuma origem encontrada.</td></tr><?php endif; ?>
</tbody></table></div>
<h2 id="ordens" class="h5">Histórico de ordens</h2>
<?php if ($painel['erroFiltro']): ?><div class="alert alert-warning"><?= $h($painel['erroFiltro']) ?></div>
<?php elseif (!$painel['ordens']): ?><p class="text-muted">Nenhuma ordem encontrada.</p>
<?php else: ?>
<dl class="d-flex flex-wrap gap-4 mb-2">
<?php foreach (['quantidade'=>'Ordens','bruto'=>'Bruto','taxa'=>'Taxas','liquido'=>'Líquido','pendentes'=>'Baixas pendentes','revisao'=>'Em revisão'] as $key=>$rotulo): ?>
<div><dt class="small text-muted"><?= $rotulo ?></dt><dd><?= in_array($key,['bruto','taxa','liquido'],true)?$moeda($painel['totais'][$key]):(int)$painel['totais'][$key] ?></dd></div>
<?php endforeach; ?>
</dl>
<div class="table-responsive">
<table class="table table-sm table-hover bg-white">
<thead><tr><th>Prevista</th><th>Origem</th><th>CM</th><th>CR</th><th>Conta</th><th>Bruto</th><th>Taxa</th><th>Líquido</th><th>Baixa</th><th>Despesa</th></tr></thead>
<tbody>
<?php foreach ($painel['ordens'] as $ordem): ?>
<tr><td><?= date('d/m/Y',strtotime($ordem['data_prevista'])) ?></td><td><?= $h($ordem['origem']) ?></td>
<td><?= (int)$ordem['CMCONTADOR'] ?></td><td><?= (int)$ordem['CRCONTADOR'] ?></td><td><?= (int)$ordem['conta_credito'] ?></td>
<?php foreach (['bruto','taxa','liquido'] as $key): ?><td class="text-nowrap"><?= $moeda($ordem[$key]) ?></td><?php endforeach; ?>
<td><?= $h($ordem['estado']) ?></td><td><?= $h($ordem['taxa_estado'] ?? '-') ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php if ($painel['paginas']>1): ?>
<nav class="d-flex gap-3 mb-3">
<?php foreach ([-1=>'Anterior',1=>'Próxima'] as $passo=>$nome):
    $n = $painel['pagina']+$passo;
    if ($n>=1 && $n<=$painel['paginas']): ?>
<a href="?<?= $h(http_build_query($f+['pagina'=>$n])) ?>#ordens"><?= $nome ?></a>
<?php endif; endforeach; ?>
<span><?= $painel['pagina'] ?> / <?= $painel['paginas'] ?></span></nav>
<?php endif; endif; ?>
<div id="agenda"></div>
