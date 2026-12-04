import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const css = readFileSync(new URL('../../public/css/ata-conselho.css', import.meta.url), 'utf8');
const view = readFileSync(new URL('../../resources/views/pedagogical/council-minutes.blade.php', import.meta.url), 'utf8');
const script = readFileSync(new URL('../../public/js/council-minutes-print.js', import.meta.url), 'utf8');

test('ata usa A4 institucional, repete cabeçalho e preserva linhas', () => {
    assert.match(css, /@page ata-conselho\{size:A4 portrait;margin:20mm 20mm 20mm 30mm\}/);
    assert.match(css, /page:ata-conselho/);
    assert.match(css, /thead\{display:table-header-group\}/);
    assert.match(css, /tr\{break-inside:avoid;page-break-inside:avoid\}/);
    assert.match(view, /<thead>[\s\S]*ata-contexto[\s\S]*<\/thead>/);
    assert.doesNotMatch(view, /onclick\s*=/i);
});

test('botão abre impressão do navegador', () => {
    let click;
    let prints = 0;
    runInNewContext(script, {
        document: { querySelector(selector) {
            assert.equal(selector, '[data-action="print-council-minutes"]');
            return { addEventListener(event, callback) { assert.equal(event, 'click'); click = callback; } };
        } },
        window: { print() { prints++; } },
    });
    click();
    assert.equal(prints, 1);
});
