import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const read = name => readFileSync(new URL(`../../public/js/${name}.js`, import.meta.url), 'utf8');
const legacy = [
    ['boletim-imprimir', 'print-report-card'],
    ['council-minutes-print', 'print-council-minutes'],
    ['declaracao-imprimir', 'print-declaration'],
    ['equidade-indicadores-print', 'print-equidade-indicadores'],
    ['lesson-report-print', 'print-lesson-report'],
    ['monthly-attendance-print', 'print-monthly-attendance'],
];

for (const [name, action] of legacy) {
    test(`${name}: funciona isoladamente e sem importação dinâmica`, () => {
        let click;
        let prints = 0;
        const script = read(name);
        const window = { print() { prints++; } };
        assert.doesNotMatch(script, /\bimport\s*\(/);
        runInNewContext(script, {
            document: {
                querySelector(selector) {
                    assert.equal(selector, `[data-action="${action}"]`);
                    return { addEventListener(event, callback) { assert.equal(event, 'click'); click = callback; } };
                },
            },
            window,
        });
        assert.equal(typeof click, 'function');
        click();
        assert.equal(prints, 1);
        runInNewContext(script, { document: { querySelector() { return null; } }, window });
        assert.equal(prints, 1);
    });
}

test('impressão comum: todas as ações, sem duplicação e sem contornar bloqueios', () => {
    const handlers = [];
    let prints = 0;
    class Element {
        constructor(action, disabled = false) { this.dataset = { action }; this.disabled = disabled; }
        closest(selector) { assert.equal(selector, '[data-action]'); return this; }
    }
    const context = {
        document: {
            documentElement: { dataset: {} },
            addEventListener(event, callback) { assert.equal(event, 'click'); handlers.push(callback); },
        },
        Element,
        window: { print() { prints++; } },
    };
    const script = read('documento-imprimir');
    runInNewContext(script, context);
    runInNewContext(script, context);
    assert.equal(handlers.length, 1);
    const click = (target, cancelled = false) => {
        const event = { target, defaultPrevented: cancelled, preventDefault() { this.defaultPrevented = true; } };
        handlers[0](event);
        return event.defaultPrevented;
    };
    const actions = ['print-document', ...legacy.map(([, action]) => action), 'print-presenca-conferencia'];
    for (const action of actions) assert.equal(click(new Element(action)), true);
    assert.equal(prints, actions.length);
    assert.equal(click(new Element('print-document', true)), false);
    assert.equal(click(new Element('print-document'), true), true);
    assert.equal(click(new Element('outra-acao')), false);
    assert.equal(click({}), false);
    assert.equal(prints, actions.length);
});
