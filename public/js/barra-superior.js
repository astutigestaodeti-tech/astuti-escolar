// Barra superior: menus em cascata no padrão "disclosure" (WAI-ARIA APG),
// o mesmo comportamento do Astuti Primeira Infância e do Astuti Contábil.
(() => {
    'use strict';
    const gatilhos = Array.from(document.querySelectorAll('[data-barra-gatilho]'));
    if (!gatilhos.length) return;
    const lista = (gatilho) => document.getElementById(gatilho.getAttribute('aria-controls'));
    const itens = (painel) => Array.from(painel.querySelectorAll('a, button')).filter((el) => !el.disabled);
    const fechar = (exceto = null) => {
        for (const gatilho of gatilhos) {
            if (gatilho === exceto || gatilho.getAttribute('aria-expanded') !== 'true') continue;
            gatilho.setAttribute('aria-expanded', 'false');
            const painel = lista(gatilho);
            if (painel) painel.hidden = true;
        }
    };
    const abrir = (gatilho, focarPrimeiro = false) => {
        const painel = lista(gatilho);
        if (!painel) return;
        fechar(gatilho);
        gatilho.setAttribute('aria-expanded', 'true');
        painel.hidden = false;
        if (focarPrimeiro) itens(painel)[0]?.focus();
    };
    for (const gatilho of gatilhos) {
        const painel = lista(gatilho);
        if (!painel) continue;
        gatilho.addEventListener('click', () => {
            if (gatilho.getAttribute('aria-expanded') === 'true') fechar();
            else abrir(gatilho);
        });
        gatilho.addEventListener('keydown', (evento) => {
            if (evento.key === 'ArrowDown') {
                evento.preventDefault();
                abrir(gatilho, true);
            }
        });
        painel.addEventListener('keydown', (evento) => {
            const lista = itens(painel);
            const posicao = lista.indexOf(document.activeElement);
            if (posicao === -1) return;
            const ir = {ArrowDown: posicao + 1, ArrowUp: posicao - 1, Home: 0, End: lista.length - 1}[evento.key];
            if (ir === undefined) return;
            evento.preventDefault();
            lista[(ir + lista.length) % lista.length].focus();
        });
    }
    // Setas esquerda e direita percorrem o primeiro nível do menu.
    const nivel1 = document.querySelector('.barra-nivel-1');
    nivel1?.addEventListener('keydown', (evento) => {
        if (!['ArrowLeft', 'ArrowRight'].includes(evento.key)) return;
        const topo = Array.from(nivel1.querySelectorAll(':scope > li > a, :scope > li > button'));
        const posicao = topo.indexOf(document.activeElement);
        if (posicao === -1) return;
        evento.preventDefault();
        topo[(posicao + (evento.key === 'ArrowRight' ? 1 : -1) + topo.length) % topo.length].focus();
    });
    document.addEventListener('click', (evento) => {
        if (!evento.target.closest('.barra-item, .usuario-area, .acessibilidade-area')) fechar();
    });
    document.addEventListener('focusin', (evento) => {
        if (!evento.target.closest('.barra-item, .usuario-area, .acessibilidade-area')) fechar();
    });
    document.addEventListener('keydown', (evento) => {
        if (evento.key !== 'Escape') return;
        const aberto = gatilhos.find((gatilho) => gatilho.getAttribute('aria-expanded') === 'true');
        if (!aberto) return;
        fechar();
        aberto.focus();
    });
})();
