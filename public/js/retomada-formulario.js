(() => {
    const panel = document.querySelector('[data-retomada]');
    if (!panel) return;
    const form = panel.querySelector('[data-retomada-code]');
    const replay = panel.querySelector('[data-retomada-replay]');
    const status = panel.querySelector('[data-retomada-message]');
    const button = form.querySelector('button');
    form.addEventListener('submit', async event => {
        event.preventDefault();
        button.disabled = true;
        try {
            const data = new FormData(form);
            data.set('retomada', '1');
            const response = await fetch(form.action, {method: 'POST', credentials: 'same-origin', mode: 'same-origin',
                redirect: 'error', headers: {Accept: 'application/json'}, body: data});
            const result = await response.json();
            form.elements.code.value = '';
            if (!response.ok || typeof result.csrf !== 'string') {
                status.textContent = result.errors?.code?.[0] || 'Não foi possível confirmar. Confira o código e tente de novo.';
                return;
            }
            // A confirmação regenera a sessão e o token CSRF.
            for (const token of document.querySelectorAll('input[name="_token"]')) token.value = result.csrf;
            if (replay) {
                // Não reenviar se a tela atual já não oferece esta operação.
                const available = [...document.querySelectorAll('form[method="POST" i]')].some(candidate =>
                    candidate !== replay && candidate !== form && candidate.action === replay.action
                    && [...candidate.elements].some(control => control.type === 'submit' && !control.disabled));
                if (available) {
                    HTMLFormElement.prototype.submit.call(replay);
                    return;
                }
            }
            status.textContent = 'Código confirmado. Confira o formulário e salve.';
            form.elements.code.disabled = true;
            button.hidden = true;
        } catch {
            status.textContent = 'Não foi possível confirmar. Tente novamente.';
        } finally {
            button.disabled = false;
        }
    });
})();
