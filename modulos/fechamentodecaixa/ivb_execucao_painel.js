(() => {
    'use strict';
    const campo = (nome) => document.getElementById('ivb-execucao-' + nome);
    const painel = document.getElementById('ivb-execucao');
    if (!painel) return;
    const data = campo('fim');
    const preparar = campo('preparar');
    const validar = campo('validar');
    const confirmar = campo('confirmar');
    const repetir = campo('repetir');
    const atualizar = campo('atualizar');
    const dialogo = campo('dialogo');
    const dialogoProduto = campo('produto');
    const chave = 'ivb-execucao:' + painel.dataset.csrf;
    const numero = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 8 });
    const escolhas = new Map();
    let rascunho, estado, ocupado, timer, itemAberto;
    try {
        rascunho = JSON.parse(sessionStorage.getItem(chave));
    } catch (_) {
        rascunho = null;
    }

    function guardar(pedido) {
        rascunho = pedido;
        try {
            if (pedido) sessionStorage.setItem(chave, JSON.stringify(pedido));
            else sessionStorage.removeItem(chave);
        } catch (_) {
            // The same request remains available in this tab.
        }
    }

    const ativo = () => ['pendente', 'executando', 'inconclusivo'].includes(estado?.situacao);
    function controles() {
        preparar.disabled = !estado || Boolean(ocupado || rascunho || ativo());
        validar.disabled = preparar.disabled || estado?.revisavel !== true || !escolhas.size;
        confirmar.disabled = preparar.disabled || estado?.confirmavel !== true
            || escolhas.size > 0 || !estado.resultado?.vendas?.some((v) => v.situacao === 'apta');
        for (const botao of campo('vendas').querySelectorAll('button')) botao.disabled = preparar.disabled;
        repetir.hidden = !rascunho;
        repetir.disabled = Boolean(ocupado);
        atualizar.disabled = Boolean(ocupado);
    }

    const situacoes = {sem_pedidos: 'Nenhum lote solicitado.', pendente: 'Aguardando o conector da empresa.',
        executando: 'Lote em execução.', inconclusivo: 'Resultado inconclusivo. Confira o diário do conector.',
        aguardando_confirmacao_das_vendas: 'Lote pronto para revisão.',
        sem_vendas_aptas: 'Nenhuma venda apta. Revise as pendências.',
        sem_vendas_pendentes: 'Nenhuma venda pendente no período.',
        revisao_recusada: 'A escolha ou o lote não está mais disponível. Prepare um novo lote.',
        entradas_pendentes: 'As entradas têm pendências. As vendas não foram analisadas.',
        concluido_em_homologacao: 'Confirmação concluída nas cópias.'};
    const rotulos = {apta: 'Apta', pendente_revisao: 'Pendente', integrada: 'Integrada', ja_integrada: 'Já integrada'};
    const motivos = {saldo_insuficiente: 'Saldo insuficiente', produto_ausente: 'Produto ausente',
        saldo_indisponivel: 'Saldo indisponível', itens_divergentes: 'Itens divergentes',
        referencia_ambigua: 'Referência ambígua'};
    const formatar = (n) => n == null || !Number.isFinite(Number(n)) ? '—' : numero.format(Number(n));
    const chaveItem = (item) => `${item.venda}:${item.produto}`;
    const normalizar = (s) => String(s).normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase();

    function botaoProduto(texto, acao, classe = 'btn-outline-secondary') {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm ' + classe;
        b.textContent = texto;
        b.addEventListener('click', acao);
        return b;
    }

    function listarProdutos() {
        const catalogo = estado.resultado.catalogo || [];
        const termos = normalizar(campo('busca').value).trim().split(/\s+/).filter(Boolean);
        const lista = campo('candidatos');
        lista.replaceChildren();
        const filtros = catalogo.filter(([codigo, descricao, saldo]) => codigo !== itemAberto.produto
            && Number(saldo) >= Number(itemAberto.quantidade)
            && termos.every((termo) => normalizar(codigo + ' ' + descricao).includes(termo)));
        for (const [codigo, descricao, saldo] of filtros.slice(0, 25)) {
            lista.append(botaoProduto(`${codigo} · ${descricao} · Saldo: ${formatar(saldo)}`, () => escolher(codigo)));
        }
        if (!filtros.length) lista.textContent = 'Nenhum produto encontrado com saldo suficiente.';
        else if (filtros.length > 25) {
            const total = document.createElement('small');
            total.textContent = `25 de ${filtros.length} produtos`;
            lista.append(total);
        }
    }

    function escolher(substituto) {
        escolhas.set(chaveItem(itemAberto), {venda: itemAberto.venda, produto: itemAberto.produto, substituto});
        dialogoProduto.close();
        exibir(estado);
        controles();
    }

    function abrirProdutos(item) {
        itemAberto = item;
        campo('produto-titulo').textContent = `Venda ${item.venda} · Produto ${item.produto} · Qtd. ${formatar(item.quantidade)}`;
        const sugestao = campo('sugestao');
        sugestao.replaceChildren();
        if (item.sugestao?.situacao === 'encontrado') {
            const {codigo, descricao, saldo} = item.sugestao;
            sugestao.append(botaoProduto(`Aceitar sugestão IVB: ${codigo} · ${descricao} · Saldo: ${formatar(saldo)}`,
                () => escolher(codigo), 'btn-outline-primary'));
        }
        campo('busca').value = '';
        listarProdutos();
        dialogoProduto.showModal();
        campo('busca').focus();
    }

    function exibir(dados) {
        if (estado?.id !== dados.id) escolhas.clear();
        estado = dados;
        if (rascunho?.id === dados.id) guardar(null);
        const resultado = dados.resultado;
        const vendas = Array.isArray(resultado?.vendas) ? resultado.vendas : [];
        const linhas = campo('vendas');
        linhas.replaceChildren();
        campo('resultado').hidden = !resultado;
        const total = (s) => vendas.filter((v) => v.situacao === s).length;
        const grupos = [
            ['Cadastros gravados', 'cadastros'], ['Compras gravadas', 'compras'], ['CT-e gravados', 'conhecimentos_transporte'],
        ].filter(([, t]) => resultado?.totais_entradas?.[t]).map(([texto, t]) =>
            `${texto}: ${resultado.totais_entradas[t].gravados}`);
        grupos.push(`Aptas: ${total('apta')}`, `Pendentes: ${total('pendente_revisao')}`,
            `Integradas: ${resultado?.totais?.integradas ?? total('integrada')}`);
        if (resultado?.totais?.outras_pendencias) grupos.push(`Outras pendências: ${resultado.totais.outras_pendencias}`);
        campo('resumo').textContent = grupos.join(' · ');
        for (const v of vendas) {
            const linha = linhas.insertRow();
            const situacao = rotulos[v.situacao] || 'Revisar';
            const motivo = v.motivo ? `: ${motivos[v.motivo] || 'revisão necessária'}` : '';
            for (const [i, valor] of [v.venda_origem, situacao + motivo, v.produto || '—', formatar(v.saldo),
                formatar(v.quantidade)].entries()) {
                const celula = linha.insertCell();
                celula.textContent = valor;
                if (i >= 3) celula.className = 'text-end';
            }
            const celula = linha.insertCell();
            for (const [original, substituto] of Object.entries(v.substituicoes || {})) {
                const aceito = document.createElement('div');
                aceito.textContent = `${original} → ${substituto}`;
                celula.append(aceito);
            }
            if (dados.revisavel) {
                for (const item of (resultado.divergencias || []).filter((x) => x.venda === v.venda_origem)) {
                    const r = escolhas.get(chaveItem(item));
                    const acoes = document.createElement('div');
                    acoes.className = 'd-flex flex-wrap gap-1 mb-1';
                    acoes.append(botaoProduto(r ? `${item.produto} → ${r.substituto} (pendente de validação)`
                        : `Escolher para ${item.produto}`, () => abrirProdutos(item)));
                    if (r) acoes.append(botaoProduto('Desfazer', () => {
                        escolhas.delete(chaveItem(item));
                        exibir(estado);
                        controles();
                    }));
                    celula.append(acoes);
                }
            }
            if (!celula.childNodes.length) celula.textContent = '—';
        }
        campo('status').textContent = rascunho ? 'Confirmação de recebimento indisponível. Reenvie o mesmo pedido.'
            : situacoes[resultado?.situacao || dados.situacao] || 'Resultado disponível.';
    }

    async function chamar(pedido) {
        const url = new URL(location.href);
        url.search = 'execucao_ivb=1';
        url.hash = '';
        const resp = await fetch(url, {method: pedido ? 'POST' : 'GET',
            headers: {Accept: 'application/json', 'Content-Type': 'application/json',
                'X-IVB-CSRF': painel.dataset.csrf},
            body: pedido ? JSON.stringify(pedido) : undefined,
            cache: 'no-store', signal: AbortSignal.timeout(12000)});
        const dados = await resp.json();
        if (!resp.ok) {
            if (pedido && [400, 403, 404, 409, 422].includes(resp.status)) guardar(null);
            throw new Error(dados.erro);
        }
        return dados;
    }

    async function atualizarEstado(pedido) {
        if (ocupado) return;
        clearTimeout(timer);
        ocupado = true;
        controles();
        try {
            if (pedido) {
                guardar(pedido);
                await chamar(pedido);
                guardar(null);
                estado = {situacao: 'pendente'};
            }
            exibir(await chamar());
        } catch (e) {
            campo('status').textContent = rascunho ? 'O recebimento não foi confirmado. Reenvie o mesmo pedido.'
                : e.message || 'Não foi possível consultar a execução.';
        } finally {
            ocupado = false;
            controles();
            if (['pendente', 'executando'].includes(estado?.situacao)) timer = setTimeout(atualizarEstado, 3000);
        }
    }

    function abrir(tipo) {
        const porPeriodo = tipo === 'integrar' || tipo === 'preparar';
        if (porPeriodo && !data.reportValidity()) return;
        const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) => n.toString(16).padStart(2, '0')).join('');
        const pedido = porPeriodo ? {id, tipo, fim: data.value} : {id, tipo, preparacao: estado.id};
        campo('dialogo-titulo').textContent = tipo === 'preparar' ? 'Preparar lote nas cópias'
            : tipo === 'integrar' ? 'Integrar vendas nas cópias' : 'Confirmar vendas nas cópias';
        campo('dialogo-texto').textContent = tipo === 'preparar'
            ? 'Cadastros e entradas serão processados nas cópias. Nenhuma venda será gravada nesta etapa.'
            : tipo === 'integrar'
            ? 'As vendas aptas serão gravadas nas cópias. Produtos divergentes ficarão para revisão.'
            : `Confirmar ${estado.resultado.vendas.filter((v) => v.situacao === 'apta').length} venda(s) apta(s). As pendências continuarão fora do lote.`;
        dialogo.returnValue = '';
        dialogo.addEventListener('close', () => {
            if (dialogo.returnValue === 'prosseguir') atualizarEstado(pedido);
        }, {once: true});
        dialogo.showModal();
    }

    preparar.addEventListener('click', () => abrir(painel.dataset.acaoPeriodo === 'integrar' ? 'integrar' : 'preparar'));
    validar.addEventListener('click', () => {
        const id = Array.from(crypto.getRandomValues(new Uint8Array(16)), (n) => n.toString(16).padStart(2, '0')).join('');
        atualizarEstado({id, tipo: 'validar', preparacao: estado.id, trocas: [...escolhas.values()]});
    });
    campo('busca').addEventListener('input', listarProdutos);
    confirmar.addEventListener('click', () => abrir('confirmar'));
    repetir.addEventListener('click', () => atualizarEstado(rascunho));
    atualizar.addEventListener('click', () => atualizarEstado());
    atualizarEstado();
})();
