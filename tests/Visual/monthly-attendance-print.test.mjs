import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const script = readFileSync(new URL('../../public/js/documento-imprimir.js', import.meta.url), 'utf8');
const styles = readFileSync(new URL('../../public/css/documento-padrao.css', import.meta.url), 'utf8');
const view = readFileSync(new URL('../../resources/views/classes/monthly-attendance-report.blade.php', import.meta.url), 'utf8');
const layout = readFileSync(new URL('../../resources/views/layouts/documento.blade.php', import.meta.url), 'utf8');

function printHarness() {
    let click;
    let prints = 0;
    class Element {
        constructor(action) { this.dataset = { action }; }
        closest() { return this; }
    }
    const document = {
        documentElement: { dataset: {} },
        addEventListener(event, callback) { assert.equal(event, 'click'); click = callback; },
    };
    runInNewContext(script, { document, Element, window: { print() { prints++; } } });
    return {
        click(action) { click({ target: new Element(action), preventDefault() {} }); },
        count() { return prints; },
    };
}

test('botao imprimir chama a impressao do navegador sem JavaScript inline', () => {
    const browser = printHarness();
    browser.click('print-document');
    assert.equal(browser.count(), 1);
    assert.match(layout, /asset\('js\/documento-imprimir\.js'\)/);
    assert.doesNotMatch(view, /onclick\s*=/i);
});

test('sem botao, o script de impressao nao interfere com outra tela', () => {
    const browser = printHarness();
    browser.click('outra-acao');
    assert.equal(browser.count(), 0);
});

test('CSS de impressao usa A4 paisagem e oculta apenas elementos da tela de relatorio', () => {
    assert.match(styles, /@page documento-paisagem\s*\{\s*size:A4 landscape;/);
    assert.match(styles, /\.documento-padrao \.so-tela/);
    assert.match(styles, /thead\{display:table-header-group!important\}/);
    assert.match(styles, /display:none!important/);
    assert.match(view, /@extends\('layouts\.documento'\)/);
    assert.match(view, /\$orientacaoDocumento = 'landscape'/);
    assert.match(view, /Assinatura do\(a\) professor\(a\)/);
    assert.match(view, /Assinatura da direção/);
});

test('relatorio impresso nao inclui dados particulares alem de nomes e frequencia', () => {
    for (const forbidden of ['observation', 'correction_reason', 'phone', 'photo_path', 'cpf', 'birth_date', 'race_color']) {
        assert.equal(view.includes(forbidden), false, 'Campo nao permitido: ' + forbidden);
    }
});
