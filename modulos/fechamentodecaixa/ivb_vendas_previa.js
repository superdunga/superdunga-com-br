document.querySelectorAll('[data-ivb-revisao]').forEach(function (painel) {
    const filtros = painel.querySelector('[data-ivb-filtros]');
    const botoes = filtros.querySelectorAll('[data-ivb-filtro]');
    const vendas = painel.querySelectorAll('[data-ivb-venda]');
    const envio = painel.querySelector('[data-ivb-envio]');
    const sugestoes = painel.querySelector('[data-ivb-sugestoes]');
    const aceitar = sugestoes && sugestoes.querySelector('button');
    const contagens = sugestoes && JSON.parse(sugestoes.dataset.contagens || '{}');
    const tipo = painel.querySelector('[data-ivb-tipo]');
    const porTipo = sugestoes && JSON.parse(sugestoes.dataset.porTipo || '{}');
    function quantidadeSugestoes(id) {
        const mapa = tipo && tipo.value ? porTipo[tipo.value] : contagens;
        return mapa && mapa[id] || 0;
    }
    const tabela = painel.querySelector('[data-ivb-tabela]');
    const vazio = painel.querySelector('[data-ivb-vazio]');
    const marcadas = painel.querySelectorAll('input[name="vendas[]"]');
    const cm = painel.querySelector('[data-ivb-cm]');
    const exclusao = painel.querySelector('[data-ivb-exclusao]');
    const todas = painel.querySelector('[data-ivb-todas]');
    const excluir = painel.querySelector('[data-ivb-excluir-marcadas]');
    const caixas = Array.from(painel.querySelectorAll('[data-ivb-selecionar]'));
    const exclusoes = new Map();
    const resumo = painel.closest('article');
    const filtrado = resumo && resumo.querySelector('[data-ivb-total-filtrado]');
    const selecionado = resumo && resumo.querySelector('[data-ivb-total-selecionado]');
    const moeda = new Intl.NumberFormat('pt-BR', {style: 'currency', currency: 'BRL'});
    let modoAtual;

    function totalVendas(linhas) {
        const somadas = new Set();
        let soma = 0;
        for (const linha of linhas) {
            const {origem, centavos} = linha.dataset;
            if (somadas.has(origem)) continue;
            if (!/^-?\d+$/.test(centavos)) return 'Não informado nesta prévia';
            soma += Number(centavos);
            somadas.add(origem);
        }
        return moeda.format(soma / 100);
    }

    function atualizarSelecao() {
        const disponiveis = caixas.filter(c => !c.disabled);
        const escolhidas = disponiveis.filter(c => c.checked);
        if (todas) {
            todas.disabled = !disponiveis.length;
            todas.checked = !!disponiveis.length && escolhidas.length === disponiveis.length;
            todas.indeterminate = !!escolhidas.length && !todas.checked;
            excluir.disabled = !escolhidas.length;
            excluir.textContent = 'Excluir da prévia (' + escolhidas.length + ')';
        }
        if (sugestoes) {
            const ids = escolhidas.filter(c => quantidadeSugestoes(c.value)).map(c => Number(c.value));
            const total = ids.reduce((soma, id) => soma + quantidadeSugestoes(id), 0);
            sugestoes.querySelector('[name="vendas_sugestoes"]').value = JSON.stringify(ids);
            aceitar.disabled = !total;
            aceitar.textContent = 'Aceitar sugestões das selecionadas (' + total + ')' +
                (cm && cm.value ? ' · CM ' + cm.value : '');
        }
        if (!envio) return;
        const selecionadas = Array.from(marcadas).filter(function (campo) { return campo.checked && !campo.disabled; });
        const quantidade = selecionadas.length;
        const valor = totalVendas(selecionadas.map(campo => campo.closest('tbody')));
        if (selecionado) selecionado.textContent = valor;
        envio.querySelector('[data-ivb-enviar]').disabled = quantidade < 1 || quantidade > 100;
        envio.querySelector('[data-ivb-marcadas]').textContent = quantidade + (quantidade === 1 ? ' apta selecionada' : ' aptas selecionadas') +
            ' · Total selecionado: ' + valor + (quantidade > 100 ? ' · limite: 100 por envio' : '');
    }

    function filtrar(modo) {
        modoAtual = modo;
        let visiveis = 0;
        let total = 0;
        const filtro = exclusao ? exclusao.value : '';
        const contadores = { pendente: 0, apta: 0, todas: 0 };
        vendas.forEach(function (venda) {
            const foraDoCm = cm && cm.value && !venda.dataset.cms.split(',').includes(cm.value);
            const excluida = venda.dataset.excluida === '1';
            const foraDoTipo = tipo && tipo.value && !venda.dataset.tipos.split(',').includes(tipo.value);
            const corresponde = !foraDoCm && !foraDoTipo && (!filtro || venda.dataset.excluida === filtro);
            if (corresponde) {
                contadores.todas++;
                contadores[venda.dataset.ivbVenda]++;
            }
            const campo = venda.querySelector('[data-ivb-selecionar]');
            venda.hidden = !corresponde || (modo !== 'todas' && venda.dataset.ivbVenda !== modo);
            if (!venda.hidden && !excluida && contagens) total += quantidadeSugestoes(venda.dataset.origem);
            venda.querySelectorAll('[data-ivb-aceite-tipo]').forEach(botao => {
                botao.hidden = !!(tipo && tipo.value && tipo.value !== botao.dataset.ivbAceiteTipo);
            });
            if (campo) {
                campo.disabled = venda.hidden || excluida;
                if (campo.disabled) campo.checked = false;
            }
            if (!venda.hidden) visiveis += 1;
        });
        botoes.forEach(function (botao) {
            const ativo = botao.dataset.ivbFiltro === modo;
            botao.textContent = botao.textContent.replace(/\(\d+\)$/, '(' + contadores[botao.dataset.ivbFiltro] + ')');
            botao.classList.toggle('active', ativo);
            botao.setAttribute('aria-pressed', String(ativo));
        });
        if (filtrado) filtrado.textContent = totalVendas(Array.from(vendas).filter(venda => !venda.hidden));
        vazio.hidden = visiveis !== 0;
        tabela.hidden = visiveis === 0;
        if (!visiveis) vazio.textContent = 'Nenhuma venda corresponde aos filtros selecionados.';
        if (envio) envio.hidden = modo === 'pendente' || filtro === '1' || !visiveis;
        if (todas) painel.querySelector('[data-ivb-acoes]').hidden = filtro === '1' || !visiveis;
        if (sugestoes) {
            sugestoes.hidden = modo === 'apta' || !total;
        }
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
        exclusoes.set(venda, definirExclusao);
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
    if (tipo) tipo.addEventListener('change', function () { filtrar(modoAtual); });
    if (exclusao) exclusao.addEventListener('change', function () { filtrar(modoAtual); });
    if (todas) {
        painel.querySelector('[data-ivb-acoes]').hidden = false;
        todas.addEventListener('change', function () {
            caixas.forEach(c => { if (!c.disabled) c.checked = todas.checked; });
            atualizarSelecao();
        });
        excluir.addEventListener('click', function () {
            caixas.filter(c => c.checked && !c.disabled).forEach(c => exclusoes.get(c.closest('tbody'))(true));
            filtrar(modoAtual);
        });
    }
    botoes.forEach(function (botao) {
        botao.addEventListener('click', function () { filtrar(botao.dataset.ivbFiltro); });
    });
    caixas.forEach(function (campo) { campo.addEventListener('change', atualizarSelecao); });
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
