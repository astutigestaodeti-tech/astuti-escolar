// Mantém o usuário no mesmo ponto da tela depois de ordenar, filtrar, paginar ou salvar
// (pedido do Jefferson, 01/01/2027: "quero que mantenha o usuário no mesmo local").
// Antes de um envio de formulário ou de um clique na paginação, guarda a rolagem e o
// controle usado; quando a mesma tela volta a abrir, em até 15 segundos, restaura os dois.
// Se a tela voltar com erro (role="alert"), fica no topo, para o erro ser visto.
(() => {
    'use strict';
    const CHAVE = 'astuti.manter-posicao';
    const VALIDADE_MS = 15000;

    const guardar = (origem) => {
        const foco = origem instanceof HTMLElement ? (origem.id || origem.getAttribute('name') || '') : '';
        try {
            window.sessionStorage.setItem(CHAVE, JSON.stringify({
                caminho: window.location.pathname,
                y: Math.round(window.scrollY),
                foco,
                quando: Date.now(),
            }));
        } catch (erro) {
            // Navegador sem sessionStorage (modo restrito): a tela só volta ao topo, como antes.
        }
    };

    document.addEventListener('submit', (evento) => {
        const formulario = evento.target;
        if (!(formulario instanceof HTMLFormElement) || formulario.hasAttribute('data-ir-ao-topo')) return;
        if (formulario.target && formulario.target !== '_self') return;
        const destino = new URL(formulario.getAttribute('action') || window.location.href, window.location.href);
        if (destino.origin !== window.location.origin) return;
        guardar(evento.submitter || document.activeElement);
    });

    document.addEventListener('click', (evento) => {
        const link = evento.target instanceof Element ? evento.target.closest('.paginacao a[href], a[data-manter-posicao]') : null;
        if (!link || evento.defaultPrevented || evento.button !== 0 || evento.ctrlKey || evento.metaKey || evento.shiftKey) return;
        const destino = new URL(link.href, window.location.href);
        if (destino.origin === window.location.origin && destino.pathname === window.location.pathname) guardar(link);
    });

    const restaurar = () => {
        let salvo = null;
        try {
            salvo = JSON.parse(window.sessionStorage.getItem(CHAVE) || 'null');
            window.sessionStorage.removeItem(CHAVE);
        } catch (erro) {
            return;
        }
        if (!salvo || salvo.caminho !== window.location.pathname || Date.now() - salvo.quando > VALIDADE_MS) return;
        if (window.location.hash || document.querySelector('[role="alert"]')) return;
        window.scrollTo({top: salvo.y, left: 0, behavior: 'instant'});
        if (salvo.foco) {
            const alvo = document.getElementById(salvo.foco) || document.getElementsByName(salvo.foco)[0];
            if (alvo instanceof HTMLElement) alvo.focus({preventScroll: true});
        }
    };

    if ('scrollRestoration' in window.history) window.history.scrollRestoration = 'auto';
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restaurar, {once: true});
    } else {
        restaurar();
    }
})();
