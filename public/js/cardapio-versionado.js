/* Editor de snapshots completos. O servidor valida todas as listas e versões. */
document.querySelectorAll('[data-cardapio-editor]').forEach(form => {
    const list = form.querySelector('[data-items]');
    const mode = form.dataset.cardapioEditor;
    const error = form.querySelector('[data-editor-error]');
    const add = (parent, template, limit) => {
        if (parent.children.length >= limit) {
            error.textContent = 'Limite de itens atingido.';
            error.hidden = false;
            return;
        }
        const fragment = template.content.cloneNode(true);
        const first = fragment.querySelector('input:not([type=hidden]), select');
        parent.append(fragment);
        first?.focus();
        error.hidden = true;
    };
    form.querySelector('[data-save]').disabled = false;
    form.addEventListener('click', event => {
        const button = event.target.closest('button');
        if (!button) return;
        const row = button.closest('[data-row]');
        if (button.hasAttribute('data-add-row')) {
            add(list, form.querySelector('[data-row-template]'), mode === 'recipe' ? 80 : 1464);
        } else if (button.hasAttribute('data-remove-row')) {
            if (list.children.length > 1) row.remove();
        } else if (button.hasAttribute('data-add-preparation')) {
            add(row.querySelector('[data-preparations]'), row.querySelector('[data-preparation-template]'), 12);
        } else if (button.hasAttribute('data-remove-preparation')) {
            const parent = row.querySelector('[data-preparations]');
            if (parent.children.length > 1) button.closest('[data-preparation]').remove();
        }
    });
    form.addEventListener('submit', event => {
        try {
            const rows = [...list.children].map(row => mode === 'recipe' ? {
                genre_id: row.querySelector('[data-genre]').value,
                unit: row.querySelector('[data-unit]').value,
                per_capita: row.querySelector('[data-quantity]').value
            } : {
                day: row.querySelector('[data-day]').value,
                meal: Number(row.querySelector('[data-meal]').value),
                recipes: [...row.querySelectorAll('[data-recipe]')].map(select => select.value)
            });
            form.querySelector('[data-payload]').value = JSON.stringify(rows);
        } catch {
            event.preventDefault();
            error.textContent = 'Não foi possível montar a lista. Confira os campos.';
            error.hidden = false;
        }
    });
});
