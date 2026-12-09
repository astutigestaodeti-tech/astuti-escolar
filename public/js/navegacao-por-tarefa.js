(() => {
    'use strict';
    const mobile = document.querySelector('[data-nav-mobile]');
    const toggle = document.querySelector('[data-nav-toggle]');
    if (mobile && toggle) {
        const small = window.matchMedia('(max-width: 960px)');
        const setCollapsed = (collapsed) => {
            mobile.dataset.collapsed = String(collapsed);
            toggle.setAttribute('aria-expanded', String(!collapsed));
        };
        toggle.hidden = false;
        setCollapsed(small.matches);
        small.addEventListener('change', (event) => setCollapsed(event.matches));
        toggle.addEventListener('click', () => setCollapsed(mobile.dataset.collapsed !== 'true'));
    }
    const dialog = document.querySelector('[data-nav-search]');
    const open = document.querySelector('[data-nav-search-open]');
    if (!dialog || !open || typeof dialog.showModal !== 'function') return;
    const input = dialog.querySelector('[data-nav-query]');
    const status = dialog.querySelector('[data-nav-status]');
    const entries = Array.from(dialog.querySelectorAll('[data-nav-result]'));
    const normalize = (value) => value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLocaleLowerCase('pt-BR').trim();
    let previous = null;
    const visible = () => entries.filter((item) => !item.hidden).map((item) => item.querySelector('a'));
    const filter = () => {
        const words = normalize(input.value).split(/\s+/).filter(Boolean);
        for (const entry of entries) {
            entry.hidden = !words.every((word) => normalize(entry.dataset.navTerms).includes(word));
            const explanation = entry.querySelector('[data-nav-match]');
            const title = normalize(entry.dataset.navTitle);
            const synonyms = entry.dataset.navSynonyms.split(/\s+/).filter(Boolean);
            const matched = new Set();
            if (!entry.hidden) {
                for (const word of words) {
                    if (title.includes(word)) continue;
                    const candidates = synonyms.filter((synonym) => normalize(synonym).includes(word));
                    const exact = candidates.find((synonym) => normalize(synonym) === word);
                    for (const synonym of exact ? [exact] : candidates) matched.add(synonym);
                }
            }
            const terms = Array.from(matched);
            explanation.textContent = terms.length ? (terms.length === 1 ? 'Sinônimo: ' : 'Sinônimos: ') + terms.join(', ') : '';
            explanation.hidden = terms.length === 0;
        }
        const count = visible().length;
        status.textContent = count === 0 ? 'Nenhuma função encontrada.' : count === 1 ? '1 função encontrada.' : count + ' funções encontradas.';
    };
    const show = () => {
        if (dialog.open) {
            input.focus();
            return;
        }
        previous = document.activeElement;
        dialog.showModal();
        input.value = '';
        filter();
        input.focus();
    };
    open.hidden = false;
    open.addEventListener('click', show);
    input.addEventListener('input', filter);
    dialog.querySelector('[data-nav-search-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => {
        if (previous instanceof HTMLElement && previous.isConnected) previous.focus();
        previous = null;
    });
    document.addEventListener('keydown', (event) => {
        const editing = event.target instanceof HTMLElement && (event.target.matches('input, textarea, select') || event.target.isContentEditable);
        if ((event.ctrlKey || event.metaKey) && !event.altKey && event.key.toLowerCase() === 'k'
            || event.key === '/' && !event.ctrlKey && !event.metaKey && !event.altKey && !editing && !dialog.open) {
            event.preventDefault();
            show();
        }
    });
    dialog.addEventListener('keydown', (event) => {
        const links = visible();
        const index = links.indexOf(document.activeElement);
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            if (document.activeElement !== input && index < 0) return;
            event.preventDefault();
            if (!links.length) return;
            if (event.key === 'ArrowDown') links[Math.min(index + 1, links.length - 1)].focus();
            else if (index <= 0) input.focus();
            else links[index - 1].focus();
        } else if (event.key === 'Enter' && document.activeElement === input) {
            event.preventDefault();
            if (links.length) links[0].click();
        } else if (event.key === 'Escape') {
            event.preventDefault();
            dialog.close();
        }
    });
})();
