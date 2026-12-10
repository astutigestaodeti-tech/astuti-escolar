(() => {
    const panel = document.querySelector('[data-recovery-codes]');
    if (!panel) return;
    const actions = panel.querySelector('[data-recovery-actions]');
    actions.hidden = false;
    panel.querySelector('[data-recovery-print]').addEventListener('click', () => window.print());
    panel.querySelector('[data-recovery-download]').addEventListener('click', () => {
        const codes = [...panel.querySelectorAll('li code')].map(node => node.textContent.trim());
        const text = 'Astuti Gestão Escolar - códigos de recuperação\nGuarde em local seguro. Cada código pode ser usado uma única vez.\n\n' + codes.join('\n') + '\n';
        const url = URL.createObjectURL(new Blob([text], {type: 'text/plain;charset=utf-8'}));
        const link = document.createElement('a');
        link.href = url;
        link.download = 'astuti-codigos-recuperacao.txt';
        document.body.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    });
})();
