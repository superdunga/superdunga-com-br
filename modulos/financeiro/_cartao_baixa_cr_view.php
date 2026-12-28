<?php
$crPorCredito=[];
$gruposCr=[];
$abertaCr=$fatura['status']==='IMPORTADA';
$opcoesCr=$abertaCr && ($creditosSemClassificacao || $estornos) ? cccCrTitulos($pdo_master,$empresa,(int)$fatura['cartao_id']) : [];
$ajustesCr=array_column(cccCrRows($pdo_master,"SELECT grupo,ajuste_centavos FROM financeiro_cc_cr_ajustes WHERE empresa_id=? AND fatura_id=?",[$empresa,$faturaId]),'ajuste_centavos','grupo');
foreach (cccCrRows($pdo_master,"SELECT grupo,crcontador,credito_id,centavos FROM financeiro_cc_baixas_cr
    WHERE empresa_id=? AND fatura_id=? AND desfeito_em IS NULL ORDER BY id DESC",[$empresa,$faturaId]) as $linhaCr) {
    $crPorCredito[$linhaCr['credito_id']]=(int)$linhaCr['crcontador'];
    $gruposCr[$linhaCr['grupo']][]=$linhaCr;
}
if ($opcoesCr || $gruposCr || in_array($_GET['ok']??'',['baixar_cr','desfazer_cr'],true)):
?>
<section class="card mb-3" id="baixa-cr">
<div class="card-header fw-semibold">Conciliar créditos com contas a receber</div>
<div class="card-body">
<?php if (($_GET['ok']??'')==='desfazer_cr'): ?><p role="status">Baixa desfeita. Créditos liberados.</p><?php endif; ?>
<?php foreach ($gruposCr as $grupoCr=>$linhasCr): ?>
<form method="post" class="d-flex align-items-center gap-2 flex-wrap mb-2" onsubmit="return confirm('Reabrir o saldo do CR e cancelar os movimentos deste grupo na conta 39?')">
<strong>CR #<?=(int)$linhasCr[0]['crcontador']?> · <?=moedaCartaoCredito(array_sum(array_column($linhasCr,'centavos'))/100)?></strong>
<span>Créditos #<?=implode(', #',array_map('intval',array_column($linhasCr,'credito_id')))?></span>
<?php if (!empty($ajustesCr[$grupoCr])): ?><span>Arredondamento: R$ 0,01 · Baixa no CR: <?=moedaCartaoCredito((array_sum(array_column($linhasCr,'centavos'))-1)/100)?></span><?php endif; ?>
<?php if ($abertaCr): ?>
<input type="hidden" name="token" value="<?=htmlspecialchars($_SESSION['cc_fechamento_token'])?>">
<input type="hidden" name="acao" value="desfazer_cr">
<input type="hidden" name="fatura_id" value="<?=$faturaId?>">
<input type="hidden" name="grupo" value="<?=htmlspecialchars($grupoCr)?>">
<input type="hidden" name="cr" value="<?=(int)$linhasCr[0]['crcontador']?>">
<button class="btn btn-sm btn-outline-danger">Desfazer baixa</button>
<?php endif; ?>
</form>
<?php endforeach; ?>
<?php if ($opcoesCr): ?>
<form method="post" id="form-baixa-cr">
<input type="hidden" name="token" value="<?=htmlspecialchars($_SESSION['cc_fechamento_token'])?>">
<input type="hidden" name="acao" value="baixar_cr">
<input type="hidden" name="fatura_id" value="<?=$faturaId?>">
<input type="hidden" name="saldo">
<input type="hidden" name="par">
<label for="cr-fatura" class="form-label">Reembolso em aberto deste cartão</label>
<select class="form-select mb-3" name="cr" id="cr-fatura" required>
<option value="">Selecione o contas a receber</option>
<?php foreach ($opcoesCr as $rCr): ?>
<option value="<?=(int)$rCr['CRCONTADOR']?>" data-saldo="<?=(int)round($rCr['VLRRESTANTE']*100)?>">CR #<?=(int)$rCr['CRCONTADOR']?> · <?=moedaCartaoCredito($rCr['VLRRESTANTE'])?> · <?=htmlspecialchars($rCr['descricao'].' · '.$rCr['OBSERVACAO'])?> · <?=dataCartaoCredito($rCr['data_compra'])?></option>
<?php endforeach; ?>
</select>
<div style="max-height:310px;overflow:auto">
<?php foreach ($creditosSemClassificacao as $itemCr): ?>
<label class="d-flex gap-2 border-bottom py-2 align-items-center">
<input type="checkbox" class="form-check-input m-0" name="creditos[]" value="<?=(int)$itemCr['id']?>" data-valor="<?=(int)round($itemCr['valor']*100)?>">
<span>#<?=(int)$itemCr['id']?> · <?=dataCartaoCredito($itemCr['data_compra'])?> · <?=htmlspecialchars($itemCr['descricao'])?></span>
<strong class="ms-auto text-nowrap"><?=moedaCartaoCredito($itemCr['valor'])?></strong>
</label>
<?php endforeach; ?>
<?php foreach ($estornos as $parCr): ?>
<label class="d-flex gap-2 border-bottom py-2 align-items-center">
<input type="checkbox" name="creditos[]" value="<?=(int)$parCr['credito_id']?>" data-par="<?=(int)$parCr['debito_id']?>" data-valor="<?=(int)round($parCr['valor']*100)?>">
Desfazer estorno do débito #<?=(int)$parCr['debito_id']?> e aplicar crédito #<?=(int)$parCr['credito_id']?> · <?=moedaCartaoCredito($parCr['valor'])?>
</label>
<?php endforeach; ?>
</div>
<label hidden><input type="checkbox" name="ajuste" value="1"> Registrar R$ 0,01 excedente como arredondamento</label>
<div class="d-flex align-items-center flex-wrap mt-3 gap-3">
<output class="fw-semibold me-auto" aria-live="polite"></output>
<button class="btn btn-primary" disabled>Confirmar baixa</button>
</div>
</form>
<script>
(function(){
    const form=document.getElementById('form-baixa-cr');
    const fmt=new Intl.NumberFormat('pt-BR',{style:'currency',currency:'BRL'});
    const btn=form.querySelector('button'), out=form.querySelector('output');
    function atualizar(){
        const opt=form.elements.cr.selectedOptions[0];
        const marcados=Array.from(form.querySelectorAll('input[data-valor]:checked'));
        const valor=marcados.reduce((v,c)=>v+Number(c.dataset.valor),0);
        const saldo=Number(opt.dataset.saldo||0);
        form.elements.saldo.value=saldo;
        const par=marcados.find(c=>c.dataset.par);
        form.elements.par.value=par?par.dataset.par:'';
        const ajuste=form.elements.ajuste;
        ajuste.parentElement.hidden=!(saldo>0 && valor===saldo+1);
        if(ajuste.parentElement.hidden) ajuste.checked=false;
        const diferenca=saldo-valor+(ajuste.checked?1:0);
        btn.disabled=!valor || diferenca<0 || !!(par && marcados.length!==1);
        out.classList.toggle('text-danger',!!saldo && diferenca<0);
        out.textContent=marcados.length+' selecionado(s) · '+fmt.format(valor/100)+(saldo?
            (diferenca<0?' · Excede o saldo em '+fmt.format(-diferenca/100):
            diferenca===0?' · Baixa integral · Saldo R$ 0,00':' · Saldo restante '+fmt.format(diferenca/100)):'');
        if(par) out.textContent+=marcados.length!==1?' · Selecione o estorno isoladamente.':' · Débito #'+par.dataset.par+' voltará a pendente.';
        if(ajuste.checked) out.textContent+=' · Arredondamento R$ 0,01 · Baixa '+fmt.format(saldo/100);
    }
    form.addEventListener('change',function(e){
        if(e.target!==form.elements.ajuste) form.elements.ajuste.checked=false;
        atualizar();
    });
    form.addEventListener('submit',function(e){
        atualizar();
        if(btn.disabled || !confirm('Confirmar baixa no CR #'+form.elements.cr.value+' pela conta 39?\n'+out.textContent)) e.preventDefault();
    });
    atualizar();
})();
</script>
<?php endif; ?>
</div></section>
<?php endif; ?>
