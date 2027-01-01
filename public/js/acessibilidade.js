// Preferências de acessibilidade (padrão do Astuti Primeira Infância), guardadas só neste navegador.
// Carregado sem defer: a primeira parte aplica as classes no <html> antes de a tela aparecer.
(() => {
    'use strict';
    const CHAVE = 'astuti-acessibilidade';
    const FONTES = ['menor', 'normal', 'maior', 'maior2'];
    const OPCOES = ['contraste', 'espacamento', 'links', 'movimento'];
    const ler = () => {
        try {
            const valor = JSON.parse(window.localStorage.getItem(CHAVE) || '{}');
            return valor && typeof valor === 'object' ? valor : {};
        } catch {
            return {};
        }
    };
    const aplicar = (pref) => {
        const raiz = document.documentElement;
        for (const fonte of FONTES) raiz.classList.toggle('pref-fonte-' + fonte, pref.fonte === fonte);
        for (const opcao of OPCOES) raiz.classList.toggle('pref-' + opcao, pref[opcao] === true);
    };
    const gravar = (pref) => {
        try { window.localStorage.setItem(CHAVE, JSON.stringify(pref)); } catch { /* navegador sem armazenamento: vale só nesta página */ }
        aplicar(pref);
    };
    aplicar(ler());

    const iniciar = () => {
        const painel = document.getElementById('painel-acessibilidade');
        if (!painel) return;
        const sincronizar = () => {
            const pref = ler();
            painel.querySelectorAll('[data-acessibilidade-opcao]').forEach((caixa) => {
                caixa.checked = pref[caixa.dataset.acessibilidadeOpcao] === true;
            });
            painel.querySelectorAll('[data-acessibilidade-fonte]').forEach((botao) => {
                botao.setAttribute('aria-pressed', String((pref.fonte || 'normal') === botao.dataset.acessibilidadeFonte));
            });
        };
        painel.querySelectorAll('[data-acessibilidade-fonte]').forEach((botao) => botao.addEventListener('click', () => {
            const pref = ler();
            const atual = FONTES.indexOf(pref.fonte || 'normal');
            const pedido = botao.dataset.acessibilidadeFonte;
            pref.fonte = pedido === 'normal' ? 'normal'
                : FONTES[Math.max(0, Math.min(FONTES.length - 1, atual + (pedido === 'maior' ? 1 : -1)))];
            gravar(pref);
            sincronizar();
        }));
        painel.querySelectorAll('[data-acessibilidade-opcao]').forEach((caixa) => caixa.addEventListener('change', () => {
            const pref = ler();
            pref[caixa.dataset.acessibilidadeOpcao] = caixa.checked;
            gravar(pref);
        }));
        painel.querySelector('[data-acessibilidade-restaurar]')?.addEventListener('click', () => {
            gravar({});
            sincronizar();
        });
        sincronizar();
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', iniciar, {once: true});
    else iniciar();
})();
