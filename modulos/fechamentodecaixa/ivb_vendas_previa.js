document.querySelectorAll('[data-ivb-revisao]').forEach(function (painel) {
    const filtros = painel.querySelector('[data-ivb-filtros]');
    const botoes = filtros.querySelectorAll('[data-ivb-filtro]');
    const vendas = painel.querySelectorAll('[data-ivb-venda]');
    const envio = painel.querySelector('[data-ivb-envio]');
    const sugestoes = painel.querySelector('[data-ivb-sugestoes]');
    const aceitar = sugestoes && sugestoes.querySelector('button');
    const contagens = sugestoes && JSON.parse(sugestoes.dataset.contagens || '{}');
    const tabela = painel.querySelector('[data-ivb-tabela]');
    const vazio = painel.querySelector('[data-ivb-vazio]');
    const marcadas = painel.querySelectorAll('input[name="vendas[]"]');
    const cm = painel.querySelector('[data-ivb-cm]');
    let modoAtual;

    function atualizarSelecao() {
        if (!envio) return;
        const selecionadas = Array.from(marcadas).filter(function (campo) { return campo.checked && !campo.disabled; });
        const quantidade = selecionadas.length;
        const valor = selecionadas.every(campo => /^-?\d+$/.test(campo.dataset.centavos))
            ? (selecionadas.reduce((soma, campo) => soma + Number(campo.dataset.centavos), 0) / 100)
                .toLocaleString('pt-BR', {style: 'currency', currency: 'BRL'})
            : 'não informado nesta prévia';
        envio.querySelector('[data-ivb-enviar]').disabled = quantidade < 1 || quantidade > 100;
        envio.querySelector('[data-ivb-marcadas]').textContent = quantidade + (quantidade === 1 ? ' venda selecionada' : ' vendas selecionadas') +
            ' · Total selecionado: ' + valor + (quantidade > 100 ? ' · limite: 100 por envio' : '');
    }

    function filtrar(modo) {
        modoAtual = modo;
        let visiveis = 0;
        let total = 0;
        vendas.forEach(function (venda) {
            const foraDoCm = cm && cm.value && !venda.dataset.cms.split(',').includes(cm.value);
            const excluida = venda.dataset.excluida === '1';
            if (!foraDoCm && !excluida && contagens) total += contagens[venda.dataset.origem] || 0;
            const campo = venda.querySelector('input[name="vendas[]"]');
            if (campo) campo.disabled = Boolean(foraDoCm || excluida);
            venda.hidden = Boolean(foraDoCm) || (modo !== 'todas' && venda.dataset.ivbVenda !== modo);
            if (!venda.hidden) visiveis += 1;
        });
        botoes.forEach(function (botao) {
            const ativo = botao.dataset.ivbFiltro === modo;
            botao.classList.toggle('active', ativo);
            botao.setAttribute('aria-pressed', String(ativo));
        });
        vazio.hidden = visiveis !== 0;
        tabela.hidden = visiveis === 0;
        if (!vazio.hidden) vazio.textContent = modo === 'pendente' ? 'Nenhuma venda pendente nesta prévia.' : 'Nenhuma venda apta para envio.';
        if (envio) envio.hidden = modo === 'pendente';
        if (sugestoes) {
            const filtro = cm && cm.value;
            sugestoes.hidden = modo === 'apta' || !total;
            aceitar.disabled = sugestoes.hidden;
            aceitar.textContent = filtro ? 'Aceitar ' + total +
                (total === 1 ? ' sugestão' : ' sugestões') + ' do CM ' + filtro :
                'Aceitar todas as sugestões (' + total + ')';
        }
        if (!visiveis && cm && cm.value) vazio.textContent = 'Nenhuma venda nesta situação para o CM selecionado.';
        atualizarSelecao();
    }

    vendas.forEach(function (venda) {
        const botao = venda.querySelector('[data-ivb-excluir]');
        if (!botao) return;
        function definirExclusao(excluida) {
            venda.dataset.excluida = excluida ? '1' : '0';
            venda.classList.toggle('table-secondary', excluida);
            venda.querySelector('[data-ivb-excluida]').hidden = !excluida;
            venda.querySelectorAll('form').forEach(form => {
                if (excluida) form.style.setProperty('display', 'none', 'important');
                else form.style.removeProperty('display');
            });
            botao.textContent = excluida ? 'Reincluir' : 'Excluir da prévia';
            botao.hidden = false;
        }
        definirExclusao(venda.dataset.excluida === '1');
        botao.addEventListener('click', function () {
            definirExclusao(venda.dataset.excluida !== '1');
            filtrar(modoAtual);
        });
    });
    painel.addEventListener('submit', function (evento) {
        const ids = Array.from(vendas).filter(v => v.dataset.excluida === '1').map(v => Number(v.dataset.origem));
        const campo = evento.target.querySelector('[name="excluidas"]') || document.createElement('input');
        campo.type = 'hidden';
        campo.name = 'excluidas';
        campo.value = JSON.stringify(ids);
        evento.target.appendChild(campo);
    });
    if (cm) cm.addEventListener('change', function () { filtrar(modoAtual); });
    painel.querySelectorAll('[data-ivb-marcar]').forEach(function (botao) {
        botao.addEventListener('click', function () {
            marcadas.forEach(function (campo) {
                if (!campo.disabled && !campo.closest('tbody').hidden) campo.checked = botao.dataset.ivbMarcar === '1';
            });
            atualizarSelecao();
        });
    });
    botoes.forEach(function (botao) {
        botao.addEventListener('click', function () { filtrar(botao.dataset.ivbFiltro); });
    });
    marcadas.forEach(function (campo) { campo.addEventListener('change', atualizarSelecao); });
    filtros.hidden = false;
    const revisada = painel.querySelector('[data-ivb-revisada]');
    const primeiraAba = revisada ? revisada.dataset.ivbVenda :
        (painel.querySelector('[data-ivb-venda="pendente"]') ? 'pendente' : 'apta');
    filtrar(primeiraAba);
    atualizarSelecao();
});

if (window.location.hash === '#ivb-venda-revisada') {
    const venda = document.getElementById('ivb-venda-revisada');
    if (venda) venda.scrollIntoView({block: 'start'});
}

const acompanhamentoIvb = document.querySelector('[data-ivb-estado-previa], [data-ivb-estado-revisao]');
function destacarSituacaoIvb(selo) {
    const chave = 'ivb:vendas:situacao:' + selo.dataset.ivbSituacao;
    const atual = selo.textContent.trim();
    try {
        const anterior = sessionStorage.getItem(chave);
        sessionStorage.setItem(chave, atual);
        if (anterior && anterior !== atual) {
            selo.classList.add('ivb-mudou');
            const aviso = document.createElement('small');
            aviso.setAttribute('role', 'status');
            aviso.textContent = 'Situação alterada: ' + anterior + ' → ' + atual;
            selo.after(aviso);
            window.setTimeout(function () { selo.classList.remove('ivb-mudou'); aviso.remove(); }, 15000);
        }
    } catch (_) { /* Storage may be unavailable in private sessions. */ }
}
document.querySelectorAll('[data-ivb-situacao]').forEach(destacarSituacaoIvb);
if (acompanhamentoIvb) {
    let tentativasIvb = 0;
    const etapaPreviaIvb = acompanhamentoIvb.querySelector('[data-ivb-etapa-previa]');
    const seloPreviaIvb = acompanhamentoIvb.querySelector('[data-ivb-selo-previa]');
    function conferirPreviaIvb() {
        if (document.hidden) {
            window.setTimeout(conferirPreviaIvb, 15000);
            return;
        }
        tentativasIvb += 1;
        const url = acompanhamentoIvb.dataset.ivbEstadoPrevia || acompanhamentoIvb.dataset.ivbEstadoRevisao;
        const controle = new AbortController();
        const prazo = window.setTimeout(function () { controle.abort(); }, 10000);
        fetch(url, {method: 'GET', cache: 'no-store', credentials: 'same-origin', signal: controle.signal})
            .then(function (r) {
                if (r.redirected || [401, 403, 404].includes(r.status)) return {parar: true};
                return r.ok ? r.json() : null;
            })
            .catch(function () { return null; })
            .then(function (estado) {
                window.clearTimeout(prazo);
                if (estado && estado.parar) return;
                if (estado && estado.aguardando === false) {
                    if (new URL(url, window.location.href).searchParams.has('estado_envio_venda')) {
                        window.location.replace('?secao=vendas');
                    } else {
                        window.location.reload();
                    }
                } else {
                    if (seloPreviaIvb && estado && typeof estado.selo === 'string'
                        && seloPreviaIvb.textContent !== estado.selo) {
                        seloPreviaIvb.textContent = estado.selo;
                        seloPreviaIvb.dataset.tom = 'consulta';
                        destacarSituacaoIvb(seloPreviaIvb);
                    }
                    if (etapaPreviaIvb && estado && typeof estado.etapa === 'string'
                        && etapaPreviaIvb.textContent !== estado.etapa) {
                        etapaPreviaIvb.textContent = estado.etapa;
                    }
                    window.setTimeout(conferirPreviaIvb, tentativasIvb < 10 ? 4000 : 15000);
                }
            });
    }
    window.setTimeout(conferirPreviaIvb, 4000);
}
