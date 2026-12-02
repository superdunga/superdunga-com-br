(() => {
    const painel = document.getElementById('ivb-monitor');
    if (!painel) return;
    const rotulos = {
        ok: 'Leitura confirmada', falha: 'Falha na leitura',
        sem_comunicacao: 'Sem resposta recente', aguardando: 'Aguardando primeiro sinal',
        nao_configurado: 'N\u00e3o configurado'
    };
    let consultando = false;
    async function atualizar() {
        if (document.hidden || consultando) return;
        consultando = true;
        let estados = null;
        const controle = new AbortController();
        const prazo = window.setTimeout(() => controle.abort(), 15000);
        try {
            const resposta = await fetch('ivb_monitor.php?empresa=' + encodeURIComponent(painel.dataset.empresa),
                {cache: 'no-store', redirect: 'error', signal: controle.signal});
            if (resposta.ok) estados = await resposta.json();
        } catch (_) {
            // A failure to read the panel is not evidence that Firebird is offline.
        } finally {
            window.clearTimeout(prazo);
            consultando = false;
        }
        for (const linha of painel.querySelectorAll('[data-monitor-lado]')) {
            const item = estados && estados[linha.dataset.monitorLado];
            linha.querySelector('[data-estado]').textContent =
                item && rotulos[item.estado] || 'Monitor indispon\u00edvel';
            if (item) {
                linha.querySelector('[data-sinal]').textContent = item.recebido || 'Nenhum sinal';
                if (item.caminho) linha.querySelector('[data-caminho]').textContent = item.caminho;
            }
        }
    }
    document.addEventListener('visibilitychange', atualizar);
    window.setInterval(atualizar, 60000);
})();
