<?php if (empty($temRegras) || !isset($token)) exit; ?>
<div class="modal fade" id="editarRegra" tabindex="-1" aria-labelledby="tituloRegra" aria-hidden="true">
<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
<form class="modal-content" method="post" id="formRegra">
    <div class="modal-header">
        <h2 class="modal-title fs-5" id="tituloRegra">Identificação de créditos</h2>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
    </div>
    <div class="modal-body">
        <input type="hidden" name="token" value="<?= $h($token) ?>">
        <input type="hidden" name="acao" value="regras">
        <input type="hidden" name="origem"><input type="hidden" name="cm">
        <input type="hidden" name="versao"><input type="hidden" name="revisao">
        <p id="dadosRegra" class="fw-semibold"></p>
        <p id="revisarRegra" class="alert alert-warning" hidden></p>
        <label class="d-block mb-3">Identificar por
            <select name="criterio" class="form-select">
                <?php foreach (RECEBIVEIS_CRITERIOS as $valor=>$nome): ?>
                <option value="<?= $h($valor) ?>"><?= $h($nome) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="d-block mb-3" id="listaPadroes"><span></span>
            <textarea rows="4" name="padroes" class="form-control" maxlength="7680"></textarea>
        </label>
        <fieldset id="intervaloPix" class="mb-3">
            <legend class="fs-6">Minutos após a captura</legend>
            <div class="row g-2">
            <label class="col">Mínimo<input type="number" min="0" max="60" name="minuto_min" class="form-control"></label>
            <label class="col">Máximo<input type="number" min="0" max="60" name="minuto_max" class="form-control"></label>
            </div>
        </fieldset>
        <label class="d-block mb-3">Agrupamento
            <select name="agrupamento" class="form-select">
                <?php foreach (RECEBIVEIS_GRUPOS as $valor=>$nome): ?>
                <option value="<?= $h($valor) ?>"><?= $h($nome) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="form-check form-switch">
            <input class="form-check-input" type="checkbox" name="ativa" value="1">
            Identificação ativa
        </label>
        <small class="text-muted" id="ultimaRegra"></small>
    </div>
    <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
        <button type="submit" class="btn btn-primary">Salvar regras</button>
    </div>
</form>
</div>
</div>
<script>
(function () {
    const f = document.getElementById('formRegra').elements;
    const lista = document.getElementById('listaPadroes');
    const intervalo = document.getElementById('intervaloPix');
    function atualizar() {
        const pix = f.criterio.value === 'pix_cnpj';
        const documento = f.criterio.value === 'documento';
        lista.classList.toggle('d-block', !documento);
        lista.hidden = documento;
        lista.querySelector('span').textContent = pix ? 'CNPJs (um por linha)' : 'Históricos alternativos (um por linha)';
        f.padroes.disabled = documento;
        f.padroes.required = !documento && f.ativa.checked;
        intervalo.hidden = intervalo.disabled = !pix;
        f.minuto_min.required = f.minuto_max.required = pix;
        if (pix || documento) f.agrupamento.value = 'individual';
        Array.from(f.agrupamento.options).forEach(function (op) {
            op.disabled = (pix || documento) && op.value !== 'individual';
        });
    }
    f.criterio.onchange = f.ativa.onchange = atualizar;
    document.getElementById('editarRegra').addEventListener('show.bs.modal', function (evento) {
        const l = JSON.parse(evento.relatedTarget.dataset.registro);
        const r = JSON.parse(evento.relatedTarget.dataset.regra);
        const mudou = r.revisao && Number(l.contabaixa) !== Number(r.contabaixa);
        document.getElementById('dadosRegra').textContent = l.origem + ' · CM ' + l.CMCONTADOR + ' · Conta ' + l.contabaixa;
        const aviso = document.getElementById('revisarRegra');
        aviso.hidden = !mudou;
        aviso.textContent = 'Regra cadastrada para a conta ' + r.contabaixa + '. Revise antes de reativar.';
        f.origem.value = l.origem;
        f.cm.value = l.CMCONTADOR;
        f.versao.value = l.versao;
        f.revisao.value = r.revisao || 0;
        f.criterio.value = r.criterio || 'exato';
        f.agrupamento.value = r.agrupamento || 'individual';
        f.padroes.value = r.padroes || '';
        f.minuto_min.value = r.minuto_min || 0;
        f.minuto_max.value = r.minuto_max || 0;
        f.ativa.checked = !mudou && Number(r.ativa) === 1;
        document.getElementById('ultimaRegra').textContent = !r.revisao ? '' :
            'Revisão ' + r.revisao + ' · ' + (r.usuario_id ? 'Usuário #' + r.usuario_id : 'Configuração inicial') + ' · ' + r.alterado_em;
        atualizar();
    });
})();
</script>
