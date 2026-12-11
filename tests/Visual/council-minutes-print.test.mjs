import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const css = readFileSync(new URL('../../public/css/documento-padrao.css', import.meta.url), 'utf8');
const view = readFileSync(new URL('../../resources/views/pedagogical/council-minutes.blade.php', import.meta.url), 'utf8');
const script = readFileSync(new URL('../../public/js/documento-imprimir.js', import.meta.url), 'utf8');

test('ata usa A4 institucional, repete cabeçalho e preserva linhas', () => {
    assert.match(css, /@page documento-paisagem\s*\{\s*size:A4 landscape;\s*margin:20mm 20mm 20mm 30mm;/);
    assert.match(view, /@extends\('layouts\.documento'\)/);
    assert.match(view, /\$orientacaoDocumento = 'landscape'/);
    assert.match(css, /thead\{display:table-header-group!important\}/);
    assert.match(css, /tr\{break-inside:avoid;page-break-inside:avoid\}/);
    assert.match(view, /<thead>[\s\S]*ata-contexto[\s\S]*<\/thead>/);
    assert.doesNotMatch(view, /onclick\s*=/i);
});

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

test('botão abre impressão do navegador', () => {
    const browser = printHarness();
    browser.click('print-document');
    assert.equal(browser.count(), 1);
});
