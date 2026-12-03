<?php
$hojeExecucaoIvb = (new DateTimeImmutable('today', new DateTimeZone('America/Sao_Paulo')))->format('Y-m-d');
$integrarDiretoIvb = ivbExecucaoIntegrarDisponivel($empresaId);
?>
<section id="ivb-execucao" class="mb-4" aria-labelledby="ivb-execucao-titulo"
         data-acao-periodo="<?= $integrarDiretoIvb ? 'integrar' : 'preparar' ?>"
         data-csrf="<?= htmlspecialchars($_SESSION['ivb_previa_csrf'], ENT_QUOTES, 'UTF-8') ?>">
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <h2 id="ivb-execucao-titulo" class="h5 mb-0">Execução do IVB</h2>
        <span class="badge text-bg-warning">Homologação</span>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-end mb-2">
        <div>
            <label for="ivb-execucao-fim" class="form-label">Vendas até</label>
            <input id="ivb-execucao-fim" class="form-control" type="date"
                   value="<?= $hojeExecucaoIvb ?>" max="<?= $hojeExecucaoIvb ?>" required>
        </div>
        <button type="button" id="ivb-execucao-preparar" class="btn btn-primary" disabled><?= $integrarDiretoIvb ? 'Integrar vendas' : 'Preparar lote' ?></button>
        <button type="button" id="ivb-execucao-validar" class="btn btn-outline-primary" disabled>Validar substituições</button>
        <button type="button" id="ivb-execucao-confirmar" class="btn btn-outline-primary" disabled>Confirmar vendas aptas</button>
        <button type="button" id="ivb-execucao-repetir" class="btn btn-outline-secondary" hidden>Reenviar pedido</button>
        <button type="button" id="ivb-execucao-atualizar" class="btn btn-outline-secondary">Atualizar situação</button>
    </div>
    <p id="ivb-execucao-status" class="small mb-2" role="status"></p>
    <div id="ivb-execucao-resultado" hidden>
        <p id="ivb-execucao-resumo" class="small mb-2"></p>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th scope="col">Venda</th><th scope="col">Situação</th><th scope="col">Produto</th>
                    <th scope="col" class="text-end">Saldo</th><th scope="col" class="text-end">Qtd. necessária</th>
                    <th scope="col">Substituição</th></tr></thead>
                <tbody id="ivb-execucao-vendas"></tbody>
            </table>
        </div>
    </div>
    <dialog id="ivb-execucao-dialogo" class="border rounded p-3" aria-labelledby="ivb-execucao-dialogo-titulo">
        <h3 id="ivb-execucao-dialogo-titulo" class="h6"></h3>
        <p id="ivb-execucao-dialogo-texto" class="small"></p>
        <form method="dialog" class="d-flex flex-wrap justify-content-end gap-2">
            <button class="btn btn-outline-secondary" value="cancelar" autofocus>Cancelar</button>
            <button class="btn btn-primary" value="prosseguir">Prosseguir na cópia</button>
        </form>
    </dialog>
    <dialog id="ivb-execucao-produto" class="border rounded p-3" aria-labelledby="ivb-execucao-produto-titulo"
            style="width:min(36rem, 94vw);max-height:85vh">
        <h3 id="ivb-execucao-produto-titulo" class="h6"></h3>
        <div id="ivb-execucao-sugestao" class="mb-2"></div>
        <label for="ivb-execucao-busca" class="form-label">Buscar outro produto com saldo</label>
        <input id="ivb-execucao-busca" type="search" class="form-control mb-2" autocomplete="off">
        <div id="ivb-execucao-candidatos" class="d-grid gap-1 mb-2"></div>
        <form method="dialog" class="d-flex justify-content-end">
            <button class="btn btn-outline-secondary">Fechar</button>
        </form>
    </dialog>
</section>
<script src="ivb_execucao_painel.js?v=4" defer></script>
