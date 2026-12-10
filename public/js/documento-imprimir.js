(() => {
    // Os pontos de entrada legados importam este mesmo módulo. Mesmo se
    // o layout também o carregar, instala-se apenas um ouvinte.
    if (document.documentElement.dataset.documentoPrintReady === '1') return;
    document.documentElement.dataset.documentoPrintReady = '1';
    const actions = [
        'print-document', 'print-report-card', 'print-council-minutes',
        'print-declaration', 'print-equidade-indicadores', 'print-lesson-report',
        'print-monthly-attendance', 'print-presenca-conferencia',
    ];
    document.addEventListener('click', event => {
        const button = event.target instanceof Element ? event.target.closest('[data-action]') : null;
        if (event.defaultPrevented || !button || !actions.includes(button.dataset.action) || button.disabled) return;
        event.preventDefault();
        window.print();
    });
})();
