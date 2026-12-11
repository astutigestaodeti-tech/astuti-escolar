(() => {
    'use strict';

    const form = document.querySelector('[data-pi-grade]');
    if (!form) return;

    const rows = form.querySelector('[data-pi-rows]');
    const template = form.querySelector('[data-pi-template]');
    const add = form.querySelector('[data-pi-add]');
    const count = form.querySelector('[data-pi-count]');
    const limit = 30;

    function addRow() {
        const number = rows.children.length + 1;
        if (number > limit) return null;
        const fragment = template.content.cloneNode(true);
        const row = fragment.querySelector('tr');
        row.querySelector('[data-pi-number]').textContent = String(number);
        for (const cell of row.querySelectorAll('[data-pi-cell]')) {
            cell.name = cell.name.replace('__ROW__', String(number));
            cell.setAttribute('aria-label', cell.getAttribute('aria-label').replace('__ROW__', String(number)));
        }
        rows.appendChild(fragment);
        count.textContent = number + ' de ' + limit + ' linhas';
        add.disabled = number === limit;
        const first = row.querySelector('[data-pi-cell]');
        first.focus();
        return first;
    }

    add.addEventListener('click', addRow);
    rows.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.isComposing || !event.target.matches('[data-pi-cell]')) return;
        event.preventDefault();
        const cells = Array.from(rows.querySelectorAll('[data-pi-cell]'));
        const index = cells.indexOf(event.target);
        if (index + 1 < cells.length) {
            cells[index + 1].focus();
        } else if (rows.children.length < limit) {
            addRow();
        } else {
            form.querySelector('[type="submit"]').focus();
        }
    });
})();
