(() => {
    const aviso = document.querySelector('[data-ivb-cad-versao]');
    if (!aviso) return;

    async function conferir() {
        if (!document.hidden) {
            const controle = new AbortController();
            const prazo = window.setTimeout(() => controle.abort(), 10000);
            try {
                const resposta = await fetch('?secao=cadastros&estado_cadastros=1', {
                    cache: 'no-store', credentials: 'same-origin', signal: controle.signal
                });
                if (resposta.redirected || [401, 403].includes(resposta.status)) return;
                if (resposta.ok) {
                    const estado = await resposta.json();
                    if (estado.versao && estado.versao !== aviso.dataset.ivbCadVersao) {
                        window.location.reload();
                        return;
                    }
                }
            } catch (_) {
                // A temporary connection failure does not change the displayed job state.
            } finally {
                window.clearTimeout(prazo);
            }
        }
        window.setTimeout(conferir, 5000);
    }

    window.setTimeout(conferir, 5000);
})();
