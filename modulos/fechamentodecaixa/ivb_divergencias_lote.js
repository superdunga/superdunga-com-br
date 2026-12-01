(() => {
    'use strict';

    const busca = document.getElementById('div-ivb-busca');
    const cm = document.getElementById('div-ivb-cm');
    const motivo = document.getElementById('div-ivb-motivo');
    const total = document.getElementById('div-ivb-total');
    const vazio = document.getElementById('div-ivb-vazio');
    const normalizar = (texto) => texto.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    const vendas = Array.from(document.querySelectorAll('#div-ivb-vendas details'), (linha) => ({
        linha,
        busca: normalizar(linha.dataset.busca),
        cm: linha.dataset.cm,
        motivos: linha.dataset.motivos.split(' '),
    }));

    function filtrar() {
        const consulta = normalizar(busca.value).split(/\s+/).filter(Boolean);
        let exibidas = 0;
        for (const venda of vendas) {
            const mostrar = consulta.every((termo) => venda.busca.includes(termo)) &&
                (!cm.value || venda.cm === cm.value) && (!motivo.value || venda.motivos.includes(motivo.value));
            venda.linha.hidden = !mostrar;
            if (mostrar) exibidas++;
        }
        total.textContent = exibidas + (exibidas === 1 ? ' venda exibida' : ' vendas exibidas');
        vazio.hidden = exibidas !== 0;
    }

    if (busca) {
        busca.addEventListener('input', filtrar);
        cm.addEventListener('change', filtrar);
        motivo.addEventListener('change', filtrar);
        filtrar();
    }

    const dados = document.getElementById('div-ivb-catalogo');
    const unidades = 100000000n;
    function quantidadeExata(valor) {
        const decimal = /^(\d+)(?:\.(\d{1,8})0*)?$/.exec(String(valor));
        return decimal ? BigInt(decimal[1]) * unidades + BigInt((decimal[2] || '').padEnd(8, '0')) : null;
    }
    const catalogo = new Map(JSON.parse(dados.textContent).map(([codigo, descricao, saldo]) => [codigo, {
        codigo, descricao, saldo: Number(saldo), saldoExato: quantidadeExata(saldo), busca: normalizar(`${codigo} ${descricao}`),
    }]));
    const chave = `ivb-divergencias:${dados.dataset.lote}`;
    let rascunho = {};
    try {
        rascunho = JSON.parse(sessionStorage.getItem(chave)) || {};
    } catch (_) {
        // Keep an in-memory draft if browser storage is unavailable.
    }
    const numero = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 8 });
    const dialogo = document.getElementById('div-ivb-escolher');
    const botaoValidar = document.getElementById('div-ivb-validar');
    const botaoIntegrar = document.getElementById('div-ivb-integrar');
    const confirmacao = document.getElementById('div-ivb-confirmar-integracao');
    const resultado = document.getElementById('div-ivb-validacao');
    const aviso = document.getElementById('div-ivb-validacao-aviso');
    let itemAberto;
    let vendasAptas = [];
    const elegivel = (item, produto) => produto && produto.codigo !== item.dataset.produto &&
        produto.codigo && produto.saldo >= Number(item.dataset.quantidade);
    const sugere = (item) => ({ codigo: item.dataset.ivbCodigo, descricao: item.dataset.ivbDescricao,
        saldo: Number(item.dataset.ivbSaldo) });
    const descrever = (produto) => `${produto.codigo} · ${produto.descricao} · Saldo: ${numero.format(produto.saldo)}`;

    function exibirRascunho(item) {
        const escolha = rascunho[item.dataset.ivbEscolha];
        const produto = escolha?.origem === 'IVB' ? sugere(item) : catalogo.get(escolha?.codigo);
        const confirmado = produto?.codigo === escolha?.codigo && elegivel(item, produto);
        item.querySelector('[data-ivb-rascunho]').textContent = confirmado
            ? `Rascunho (${escolha.origem}): ${descrever(produto)}` : '';
        item.querySelector('[data-ivb-limpar]').hidden = !confirmado;
    }

    function escolher(item, produto, origem) {
        if (!elegivel(item, produto)) return;
        rascunho[item.dataset.ivbEscolha] = { codigo: produto.codigo, origem };
        atualizar(item);
    }

    function atualizar(item) {
        try {
            sessionStorage.setItem(chave, JSON.stringify(rascunho));
        } catch (_) {
            // The draft remains available until the page is closed or reloaded.
        }
        exibirRascunho(item);
        vendasAptas = [];
        botaoIntegrar.disabled = true;
        if (!resultado.hidden) {
            resultado.hidden = true;
            aviso.textContent = 'As escolhas mudaram. Valide o lote novamente.';
        }
    }

    for (const item of document.querySelectorAll('[data-ivb-escolha]')) {
        item.querySelector('[data-ivb-aceitar]')?.addEventListener('click', () => escolher(item, sugere(item), 'IVB'));
        item.querySelector('[data-ivb-limpar]').addEventListener('click', () => {
            delete rascunho[item.dataset.ivbEscolha];
            atualizar(item);
        });
        item.querySelector('[data-ivb-outro]')?.addEventListener('click', () => {
            itemAberto = item;
            document.getElementById('div-ivb-escolher-item').textContent =
                `Produto original: ${item.dataset.produto} · Quantidade necessária: ${numero.format(item.dataset.quantidade)}`;
            document.getElementById('div-ivb-escolher-busca').value = '';
            mostrarProdutos();
            dialogo.showModal();
        });
        exibirRascunho(item);
    }

    function mostrarProdutos() {
        const termos = normalizar(document.getElementById('div-ivb-escolher-busca').value).split(/\s+/).filter(Boolean);
        const produtos = Array.from(catalogo.values()).filter((produto) =>
            elegivel(itemAberto, produto) && produto.codigo !== itemAberto.dataset.ivbCodigo &&
            termos.every((termo) => produto.busca.includes(termo)));
        const resultados = document.getElementById('div-ivb-escolher-resultados');
        resultados.replaceChildren();
        for (const produto of produtos.slice(0, 25)) {
            const botao = document.createElement('button');
            botao.type = 'button';
            botao.className = 'list-group-item list-group-item-action';
            botao.textContent = descrever(produto);
            botao.addEventListener('click', () => {
                escolher(itemAberto, produto, 'Manual');
                dialogo.close();
            });
            resultados.append(botao);
        }
        document.getElementById('div-ivb-escolher-total').textContent = produtos.length > 25
            ? `Exibindo 25 de ${produtos.length} produtos. Refine a busca por código ou descrição.`
            : produtos.length ? `${produtos.length} produto(s)` : 'Nenhum outro produto com saldo suficiente.';
    }

    document.getElementById('div-ivb-escolher-busca')?.addEventListener('input', mostrarProdutos);

    function somar(mapa, codigo, quantidade) {
        mapa.set(codigo, (mapa.get(codigo) ?? 0n) + quantidade);
    }

    function simularLote(lote) {
        const saldos = new Map(Array.from(catalogo, ([codigo, produto]) => [codigo, produto.saldoExato]));
        return lote.map((venda) => {
            const resposta = (situacao, detalhe) => ({ venda: venda.venda, situacao, detalhe });
            if (venda.venda_auxiliar != null) return resposta('Já integrada', `Venda no auxiliar: ${venda.venda_auxiliar}.`);
            if (venda.vendas_auxiliares_sem_vinculo?.length) {
                const ids = venda.vendas_auxiliares_sem_vinculo.map((item) => `#${item.venda_auxiliar}`).join(', ');
                return resposta('Pendente', `Possível venda direta no auxiliar: ${ids}. Sem vínculo IVB.`);
            }
            if (!venda.itens_lote?.length) return resposta('Pendente', 'Venda fora dos critérios do lote ou sem itens ativos.');
            const originais = new Map();
            for (const [codigo, quantidade] of venda.itens_lote) {
                const exata = quantidadeExata(quantidade);
                if (!codigo || exata === null || exata <= 0n) return resposta('Pendente', 'Item com código ou quantidade inválida.');
                somar(originais, codigo, exata);
            }
            const finais = new Map();
            const destinos = new Map();
            const problemas = [];
            for (const [indice, item] of (venda.divergencias || []).entries()) {
                const original = item.produto;
                const exata = quantidadeExata(item.quantidade_venda);
                if (!original || exata === null || exata !== originais.get(original) || destinos.has(original)) {
                    problemas.push('Os itens mudaram desde a prévia ou não podem ser vinculados à escolha.');
                    continue;
                }
                const escolha = rascunho[`${venda.venda}:${indice}:${original}`];
                const codigo = escolha?.codigo;
                const origemValida = escolha?.origem === 'Manual' ||
                    (escolha?.origem === 'IVB' && item.substituto_ivb?.codigo === codigo);
                if (!origemValida || !codigo || codigo === original) {
                    problemas.push(`Produto ${original}: falta um substituto escolhido.`);
                    continue;
                }
                destinos.set(original, codigo);
            }
            if (problemas.length) return resposta('Pendente', problemas.join(' '));
            for (const [original, exata] of originais) somar(finais, destinos.get(original) || original, exata);
            for (const [codigo, exata] of finais) {
                const saldo = saldos.get(codigo) ?? 0n;
                if (saldo < exata) {
                    const fmt = (valor) => numero.format(Number(valor) / Number(unidades));
                    problemas.push(`${codigo}: necessário ${fmt(exata)}, disponível no lote ${fmt(saldo)}.`);
                }
            }
            if (problemas.length) return resposta('Pendente', problemas.join(' '));
            for (const [codigo, exata] of finais) saldos.set(codigo, saldos.get(codigo) - exata);
            const trocas = Array.from(destinos, ([origem, destino]) => `${origem} → ${destino}`);
            return resposta('Apta na simulação', trocas.length ? trocas.join('; ') : 'Sem substituições.');
        });
    }

    function inserirLinha(tabela, valores) {
        const linha = tabela.insertRow();
        for (const valor of valores) linha.insertCell().textContent = valor;
    }

    botaoValidar.addEventListener('click', () => {
        const lote = JSON.parse(document.getElementById('div-ivb-itens-lote').textContent);
        const linhas = document.getElementById('div-ivb-validacao-linhas');
        linhas.replaceChildren();
        vendasAptas = [];
        const contagem = { 'Apta na simulação': 0, Pendente: 0, 'Já integrada': 0 };
        for (const venda of simularLote(lote)) {
            contagem[venda.situacao]++;
            if (venda.situacao === 'Apta na simulação') vendasAptas.push(venda);
            inserirLinha(linhas, [venda.venda, venda.situacao, venda.detalhe]);
        }
        botaoIntegrar.disabled = vendasAptas.length === 0;
        aviso.textContent = `${contagem['Apta na simulação']} aptas · ${contagem.Pendente} pendentes · ${contagem['Já integrada']} já integradas`;
        resultado.hidden = false;
    });

    botaoIntegrar.addEventListener('click', () => {
        if (!vendasAptas.length) return;
        const linhas = document.getElementById('div-ivb-confirmar-linhas');
        linhas.replaceChildren();
        for (const venda of vendasAptas) inserirLinha(linhas, [venda.venda, venda.detalhe]);
        document.getElementById('div-ivb-confirmar-total').textContent =
            `${vendasAptas.length} venda(s) apta(s) para o auxiliar do Armazém. Vendas pendentes ou já integradas ficam de fora.`;
        confirmacao.showModal();
    });
})();
