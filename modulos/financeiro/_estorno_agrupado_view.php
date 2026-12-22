<?php
if (!isset($fatura)) return;
$livresGrupo = array_filter($debitosEstornaveis, static function($d) {
    return $d['status']==='PENDENTE' && $d['valor']>0;
});
$opcoesGrupo = array_filter($creditosEstornaveis, static function($c) {
    return $c['status']==='INFORMATIVO' && $c['valor']>0;
});
$abertaGrupo = $fatura['status']==='IMPORTADA';
if (!$gruposEstorno && (!$abertaGrupo || !$opcoesGrupo || count($livresGrupo)<2)) return;
?>
<section class="card mb-3" id="estornos-grupo">
<h2 class="card-header h6 mb-0">Estorno agrupado</h2>
<?php foreach ($gruposEstorno as $g): ?>
<div class="p-3 border-bottom d-flex align-items-center flex-wrap gap-2">
    <strong>Crédito #<?=(int)$g['credito_id']?> · <?=moedaCartaoCredito($g['valor'])?></strong>
    <span>Débitos #<?=implode(', #',array_map('intval',json_decode($g['debitos'],true)))?></span>
    <?php if ($abertaGrupo): ?>
    <form method="post" class="ms-auto" onsubmit="return confirm('Desfazer o estorno e liberar todos os itens do grupo?')">
        <input type="hidden" name="acao" value="desfazer_grupo">
        <input type="hidden" name="grupo_id" value="<?=(int)$g['id']?>">
        <input type="hidden" name="fatura_id" value="<?=(int)$faturaId?>">
        <input type="hidden" name="token" value="<?=htmlspecialchars($_SESSION['cc_fechamento_token'])?>">
        <button class="btn btn-sm btn-outline-danger">Desfazer estorno agrupado</button>
    </form>
    <?php endif; ?>
</div>
<?php endforeach; ?>
<?php if ($abertaGrupo && $opcoesGrupo && count($livresGrupo)>=2): ?>
<form method="post" class="p-3" id="form-grupo" onsubmit="return confirm('Confirmar o estorno do crédito e de todos os débitos selecionados?')">
    <input type="hidden" name="acao" value="estornar_grupo">
    <input type="hidden" name="fatura_id" value="<?=(int)$faturaId?>">
    <input type="hidden" name="token" value="<?=htmlspecialchars($_SESSION['cc_fechamento_token'])?>">
    <label for="credito-grupo" class="form-label">Crédito da fatura</label>
    <select name="credito_id" id="credito-grupo" class="form-select" required>
        <option value="">Selecione o crédito</option>
        <?php foreach ($opcoesGrupo as $c): ?>
        <option value="<?=(int)$c['id']?>" data-valor="<?=round($c['valor']*100)?>" data-nome="<?=htmlspecialchars($c['descricao'])?>">#<?=(int)$c['id']?> | <?=htmlspecialchars($c['descricao'])?> | <?=moedaCartaoCredito($c['valor'])?></option>
        <?php endforeach; ?>
    </select>
    <div id="parcelas-grupo" hidden>
        <div class="my-2 d-flex gap-3 align-items-center flex-wrap">
            <strong>Débitos (mínimo 2)</strong>
            <input class="form-control form-control-sm w-auto" type="search" placeholder="Buscar por ID ou descrição" aria-label="Buscar débitos">
        </div>
        <div class="border rounded overflow-auto" style="max-height:18rem">
        <?php foreach ($livresGrupo as $d): ?>
            <label class="d-flex gap-2 align-items-center p-2 border-bottom">
                <input class="form-check-input m-0" type="checkbox" name="debitos[]" value="<?=(int)$d['id']?>" data-valor="<?=round($d['valor']*100)?>" data-nome="<?=htmlspecialchars($d['descricao'])?>">
                <span>#<?=(int)$d['id']?> · <?=dataCartaoCredito($d['data_compra'])?> · <?=htmlspecialchars($d['descricao'])?> <?=htmlspecialchars($d['tipo_lancamento']??'')?></span>
                <strong class="ms-auto text-nowrap"><?=moedaCartaoCredito($d['valor'])?></strong>
            </label>
        <?php endforeach; ?>
        </div>
        <div class="mt-3 d-flex gap-3 align-items-center flex-wrap">
            <output aria-live="polite"></output>
            <button type="submit" class="btn btn-primary btn-sm ms-auto" disabled>Confirmar estorno agrupado</button>
        </div>
    </div>
</form>
<script>
(function(){
    const form = document.getElementById('form-grupo');
    const credito = form.querySelector('select'), busca = form.querySelector('[type=search]');
    const itens = Array.from(form.querySelectorAll('[type=checkbox]'));
    const painel = form.querySelector('#parcelas-grupo'), caixa = itens[0].parentElement.parentElement;
    const moeda = new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'});
    function atualizar(){
        const marcados = itens.filter(i=>i.checked);
        const soma = marcados.reduce((n,i)=>n+Number(i.dataset.valor),0);
        const falta = Number(credito.selectedOptions[0].dataset.valor || 0)-soma;
        form.querySelector('output').textContent = marcados.length+' selecionados · Total: '+moeda.format(soma/100)+' · Diferença: '+moeda.format(falta/100);
        form.querySelector('button').disabled = !credito.value || marcados.length<2 || falta!==0;
        itens.forEach(i=>i.parentElement.classList.toggle('d-none',!i.checked && !i.parentElement.textContent.toLowerCase().includes(busca.value.trim().toLowerCase())));
    }
    function trocar(){
        painel.hidden = !credito.value;
        busca.value = '';
        const nome = credito.selectedOptions[0].dataset.nome;
        itens.forEach(i=>{i.checked=false; if(i.dataset.nome===nome) caixa.prepend(i.parentElement);});
        caixa.scrollTop=0;
        atualizar();
    }
    credito.addEventListener('change',trocar);
    busca.addEventListener('input',atualizar);
    caixa.addEventListener('change',atualizar);
    trocar();
})();
</script>
<?php endif; ?>
</section>
