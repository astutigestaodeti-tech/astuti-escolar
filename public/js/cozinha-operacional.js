(() => {
    const page = document.querySelector('[data-cozinha-expira]');
    if (!page) return;
    const data = page.querySelector('[data-cozinha-dados]');
    const notice = page.querySelector('[data-cozinha-aviso]');
    const printButton = page.querySelector('[data-cozinha-print]');
    const remaining = Number(page.dataset.cozinhaExpira);
    // Prazo não renovado pelo cliente; o servidor reautoriza cada consulta.
    const deadline = Date.now() + Math.max(0, remaining) * 1000;
    let expired = false;
    function expire() {
        expired = true;
        data.replaceChildren();
        data.hidden = true;
        notice.hidden = false;
        if (printButton) printButton.disabled = true;
    }
    function check() {
        if (expired || Date.now() >= deadline) {
            expire();
            return false;
        }
        return true;
    }
    if (check()) {
        data.hidden = false;
        if (printButton) printButton.disabled = false;
    }
    window.setTimeout(expire, Math.max(0, deadline - Date.now()));
    document.addEventListener('visibilitychange', check);
    window.addEventListener('focus', check);
    window.addEventListener('pagehide', expire);
    window.addEventListener('pageshow', (event) => { if (event.persisted) expire(); else check(); });
    window.addEventListener('beforeprint', check);
    if (printButton) printButton.addEventListener('click', event => {
        if (!check()) event.preventDefault();
        else if (printButton.dataset.action !== 'print-document') window.print();
    });
})();
