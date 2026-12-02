(() => {
    'use strict';

    const labels = {
        EST002: 'Grupos', EST003: 'Subgrupos', EST017: 'Marcas', EST004: 'Produtos',
        EST021: 'Produtos de consumo', EST038: 'Tributação', EST018: 'CFOP',
        CR002: 'Clientes', REP003: 'Formas de pagamento', REP004: 'Cidades',
        CP003: 'Fornecedores', EST001: 'Vendedores', CR004: 'Tipos de recebimento',
        CP002: 'Tipos de pagamento',
    };
    const byId = (name) => document.getElementById('previa-' + name);
    const gerar = byId('gerar');
    const empresa = Number(gerar?.closest('[data-empresa]')?.dataset.empresa);
    const estado = byId('estado');
    const resultado = byId('resultado');
    const tabela = byId('tabela');
    const acao = byId('acao');
    const anterior = byId('anterior');
    const proxima = byId('proxima');
    const paginaTamanho = 50;
    const acoes = {incluir: 'Incluir', atualizar: 'Atualizar'};
    const dataLocal = new Intl.DateTimeFormat('pt-BR', {
        dateStyle: 'short', timeStyle: 'short', timeZone: 'America/Sao_Paulo',
    });
    let registros = [];
    let pagina = 0;

    function listarCadastros(ignoradas) {
        tabela.length = 1;
        for (const [codigo, nome] of Object.entries(labels)) {
            if (!ignoradas.includes(codigo)) tabela.add(new Option(nome + ' (' + codigo + ')', codigo));
        }
    }

    function lerPrevia(dados) {
        if (dados?.formato !== 'superdunga-ivb-cadastros-v1' || dados.empresa !== empresa ||
            typeof dados.gerado_em !== 'string' || !Number.isFinite(Date.parse(dados.gerado_em)) ||
            !dados.tabelas || Object.keys(dados.tabelas).length !== Object.keys(labels).length) {
            throw new Error('Arquivo incompatível com a prévia da empresa.');
        }
        return Object.keys(labels).flatMap((codigo) => {
            if (!Array.isArray(dados.tabelas[codigo])) {
                throw new Error('A prévia está incompleta.');
            }
            return dados.tabelas[codigo].map((r) => {
                if (!r || !Object.hasOwn(acoes, r.acao) || !r.chave ||
                    typeof r.chave !== 'object' || Array.isArray(r.chave) ||
                    !Object.keys(r.chave).length ||
                    !Object.entries(r.chave).every(([campo, valor]) =>
                        /^[A-Z][A-Z0-9_]*$/.test(campo) && typeof valor === 'string' && valor.length > 0) ||
                    ![r.descricao_principal, r.descricao_auxiliar].every((v) => v === null || typeof v === 'string')) {
                    throw new Error('A prévia contém um registro inválido.');
                }
                return {...r, tabela: codigo};
            });
        });
    }

    function renderizar() {
        const filtrados = registros.filter((r) =>
            (!tabela.value || r.tabela === tabela.value) && (!acao.value || r.acao === acao.value));
        const inicio = pagina * paginaTamanho;
        const linhas = byId('registros');
        linhas.replaceChildren();
        for (const r of filtrados.slice(inicio, inicio + paginaTamanho)) {
            const linha = linhas.insertRow();
            const chave = Object.entries(r.chave).map(([campo, valor]) => campo + ': ' + valor).join(' / ');
            for (const valor of [
                labels[r.tabela] + ' (' + r.tabela + ')', chave, r.descricao_principal ?? '—',
                r.acao === 'incluir' ? 'Não existe' : (r.descricao_auxiliar ?? '—'), acoes[r.acao],
            ]) {
                linha.insertCell().textContent = valor;
            }
        }
        if (!filtrados.length) {
            const celula = linhas.insertRow().insertCell();
            celula.colSpan = 5;
            celula.textContent = 'Nenhum cadastro pendente para este filtro.';
        }
        anterior.disabled = pagina === 0;
        proxima.disabled = inicio + paginaTamanho >= filtrados.length;
        byId('paginacao').textContent = filtrados.length
            ? (inicio + 1) + '–' + Math.min(inicio + paginaTamanho, filtrados.length) + ' de ' + filtrados.length
            : '0 registros';
    }

    async function chamarPrevia(id) {
        const url = new URL(window.location.href);
        url.search = id ? new URLSearchParams({previa: '1', id}).toString() : 'previa=1';
        const resposta = await fetch(url, {
            method: id ? 'GET' : 'POST',
            headers: {'X-IVB-CSRF': gerar.dataset.csrf, Accept: 'application/json'},
            cache: 'no-store',
            signal: AbortSignal.timeout(12000),
        });
        if (resposta.redirected || resposta.status === 403) {
            throw new Error('Acesso à prévia indisponível. Confira a sessão do SuperDunga.');
        }
        const dados = await resposta.json();
        if (!resposta.ok) {
            throw new Error(dados.erro || 'Não foi possível consultar a prévia.');
        }
        return dados;
    }

    async function aguardarPrevia(id) {
        const limite = Date.now() + 300000;
        while (Date.now() < limite) {
            const resposta = await chamarPrevia(id);
            switch (resposta.situacao) {
            case 'pronta': return resposta.previa;
            case 'falhou': throw new Error(resposta.erro || 'O conector da empresa não conseguiu gerar a prévia.');
            case 'pendente': estado.textContent = 'Aguardando o conector da empresa…'; break;
            case 'consultando': estado.textContent = 'Consultando os cadastros no Firebird…'; break;
            default: throw new Error('Resposta inesperada do serviço de prévia.');
            }
            await new Promise((resolve) => setTimeout(resolve, 2500));
        }
        throw new Error('A prévia não ficou pronta no prazo. Confira se o conector da empresa está ativo.');
    }

    const chaveUltima = 'ivb-previa:ultimo-pedido:' + (gerar.closest('[data-empresa]')?.dataset.empresa || '1');
    let solicitada = false;

    function mostrar(dados, id) {
        registros = lerPrevia(dados);
        const executar = byId('executar');
        if (executar) {
            executar.value = id;
            executar.disabled = !registros.length || registros.some(r => !r.regstamp_origem);
        }
        const ignoradas = dados.tabelas_ignoradas ?? [];
        listarCadastros(ignoradas);
        const incluir = registros.filter((r) => r.acao === 'incluir').length;
        estado.textContent = 'Prévia gerada em ' + dataLocal.format(new Date(dados.gerado_em)) + '.';
        byId('totais').textContent = registros.length + ' pendentes · ' + incluir + ' a incluir · ' +
            (registros.length - incluir) + ' a atualizar' +
            (ignoradas.length ? ' · ' + ignoradas.length + ' tabelas desativadas na configuração' : '');
        tabela.value = '';
        acao.value = '';
        pagina = 0;
        renderizar();
        resultado.hidden = false;
        const historico = document.getElementById('historico-cadastros-titulo');
        if (historico) {
            historico.textContent = 'Comparação detalhada arquivada';
            historico.closest('section').before(gerar.closest('section'));
        }
    }

    async function restaurar() {
        try {
            const id = localStorage.getItem(chaveUltima);
            if (!/^[a-f0-9]{32}$/.test(id || '')) return;
            const resposta = await chamarPrevia(id);
            if (!solicitada && resposta.situacao === 'pronta') mostrar(resposta.previa, id);
        } catch (_) { /* No visible data without a successful authorized read. */ }
    }
    restaurar();

    gerar.addEventListener('click', async () => {
        if (gerar.disabled) return;
        solicitada = true;
        gerar.disabled = true;
        resultado.hidden = true;
        estado.textContent = 'Solicitando prévia…';
        try {
            const pedido = await chamarPrevia();
            if (!/^[a-f0-9]{32}$/.test(pedido.id)) throw new Error('Pedido de prévia inválido.');
            const dados = await aguardarPrevia(pedido.id);
            mostrar(dados, pedido.id);
            try { localStorage.setItem(chaveUltima, pedido.id); } catch (_) { /* Optional browser storage. */ }
        } catch (erro) {
            estado.textContent = ['SyntaxError', 'TypeError', 'TimeoutError'].includes(erro.name)
                ? 'Não foi possível acessar o serviço de prévia.' : erro.message;
        } finally {
            gerar.disabled = false;
        }
    });

    for (const filtro of [tabela, acao]) {
        filtro.addEventListener('change', () => { pagina = 0; renderizar(); });
    }
    anterior.addEventListener('click', () => { if (pagina > 0) { pagina--; renderizar(); } });
    proxima.addEventListener('click', () => { if (!proxima.disabled) { pagina++; renderizar(); } });
})();
