document.querySelectorAll('[data-ivb-revisao]').forEach(function (painel) {
    const filtros = painel.querySelector('[data-ivb-filtros]');
    const botoes = filtros.querySelectorAll('[data-ivb-filtro]');
    const vendas = painel.querySelectorAll('[data-ivb-venda]');
    const envio = painel.querySelector('[data-ivb-envio]');
    const vazio = painel.querySelector('[data-ivb-vazio]');
    const marcadas = painel.querySelectorAll('input[name="vendas[]"]');

    function atualizarSelecao() {
        if (!envio) return;
        const quantidade = Array.from(marcadas).filter(function (campo) { return campo.checked; }).length;
        envio.querySelector('[data-ivb-enviar]').disabled = quantidade < 1 || quantidade > 100;
        envio.querySelector('[data-ivb-marcadas]').textContent = quantidade + ' selecionada(s)' +
            (quantidade > 100 ? ' · limite: 100 por envio' : '');
    }

    function filtrar(modo, manterRevisada) {
        let visiveis = 0;
        vendas.forEach(function (venda) {
            venda.hidden = modo !== 'todas' && venda.dataset.ivbVenda !== modo &&
                !(manterRevisada && venda.hasAttribute('data-ivb-revisada'));
            if (!venda.hidden) visiveis += 1;
        });
        botoes.forEach(function (botao) {
            const ativo = botao.dataset.ivbFiltro === modo;
            botao.classList.toggle('active', ativo);
            botao.setAttribute('aria-pressed', String(ativo));
        });
        vazio.hidden = visiveis !== 0;
        if (envio) envio.hidden = modo === 'pendente';
    }

    botoes.forEach(function (botao) {
        botao.addEventListener('click', function () { filtrar(botao.dataset.ivbFiltro); });
    });
    marcadas.forEach(function (campo) { campo.addEventListener('change', atualizarSelecao); });
    filtros.hidden = false;
    filtrar('pendente', true);
    atualizarSelecao();
});

if (window.location.hash === '#ivb-venda-revisada') {
    const venda = document.getElementById('ivb-venda-revisada');
    if (venda) venda.scrollIntoView({block: 'start'});
}

const acompanhamentoIvb = document.querySelector('[data-ivb-estado-revisao]');
if (acompanhamentoIvb) {
    let tentativasIvb = 0;
    function conferirRevisaoIvb() {
        tentativasIvb += 1;
        fetch(acompanhamentoIvb.dataset.ivbEstadoRevisao, {cache: 'no-store', credentials: 'same-origin'})
            .then(function (r) { return r.ok && !r.redirected ? r.json() : null; })
            .catch(function () { return null; })
            .then(function (estado) {
                if (estado && estado.aguardando === false) {
                    window.location.reload();
                } else if (tentativasIvb < 30) {
                    window.setTimeout(conferirRevisaoIvb, 4000);
                }
            });
    }
    window.setTimeout(conferirRevisaoIvb, 4000);
}
