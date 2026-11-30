import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../public/diario-sw.js', import.meta.url), 'utf8');
const origin = 'https://astuti.invalid';
const files = {
    '/diario-estatico/sem-conexao.html': 'text/html',
    '/diario-estatico/diario.css': 'text/css',
    '/diario-estatico/diario.js': 'application/javascript',
    '/diario-estatico/cofre.js': 'application/javascript',
    '/diario-estatico/icone-192.png': 'image/png',
    '/diario-estatico/icone-512.png': 'image/png',
};

function harness({script = source, badMime = false, privateResponse = false, redirected = false} = {}) {
    const handlers = {};
    const entries = new Map();
    const calls = [];
    let fail = false;
    const context = {
        URL, Response,
        self: {location: {origin}, clients: {claim: async () => {}}, addEventListener: (name, handler) => { handlers[name] = handler; }},
        caches: {
            open: async () => ({put: async (url, res) => entries.set(url, res), match: async (url) => entries.get(url)}),
            delete: async () => { entries.clear(); },
            keys: async () => [],
        },
        fetch: async (input, options) => {
            const url = typeof input === 'string' ? input : input.url;
            calls.push([url, options]);
            if (fail) throw new Error('offline');
            const pathname = new URL(url).pathname;
            const response = new Response('public static', {headers: {
                'content-type': badMime ? 'application/json' : (files[pathname] || 'text/html'),
                'cache-control': privateResponse ? 'private, no-store' : 'public',
            }});
            Object.defineProperty(response, 'url', {value: url});
            Object.defineProperty(response, 'redirected', {value: redirected});
            return response;
        },
    };
    vm.runInNewContext(script, context);
    const install = () => new Promise((resolve, reject) => handlers.install({waitUntil: (promise) => promise.then(resolve, reject)}));
    const request = (path, method = 'GET', mode = 'cors') => {
        let response;
        handlers.fetch({request: {url: new URL(path, origin).href, method, mode}, respondWith: (promise) => { response = promise; }});
        return response;
    };
    return {install, request, entries, calls, offline: () => { fail = true; }};
}

test('precache fechado somente dos seis arquivos estáticos sem credenciais', async () => {
    const sw = harness();
    await sw.install();
    assert.deepEqual([...sw.entries.keys()].sort(), Object.keys(files).map(path => origin + path).sort());
    for (const [, options] of sw.calls) {
        assert.equal(options.credentials, 'omit');
        assert.equal(options.redirect, 'error');
        assert.equal(options.cache, 'no-store');
    }
    for (const path of Object.keys(files)) {
        assert.ok(readFileSync(new URL('../../public' + path, import.meta.url)).length > 0);
    }
});

test('rota municipal, JSON, resposta privada ou redirecionada impedem instalação', async () => {
    for (const path of ['/m/municipio-a/diario', '/diario-estatico/dados.json', 'https://externo.invalid/diario.css']) {
        const script = source.replace('const ASSETS = Object.freeze({', 'const ASSETS = Object.freeze({' + JSON.stringify(path) + ': ["text/html"],');
        const sw = harness({script});
        await assert.rejects(sw.install());
        assert.equal(sw.entries.size, 0);
    }
    for (const options of [{badMime: true}, {privateResponse: true}, {redirected: true}]) {
        const sw = harness(options);
        await assert.rejects(sw.install());
        assert.equal(sw.entries.size, 0);
    }
});

test('API, POST, outras páginas autenticadas e queries não entram no cache', async () => {
    const sw = harness();
    await sw.install();
    for (const [path, method, mode] of [
        ['/m/municipio-a/diario/aparelhos', 'GET', 'cors'],
        ['/m/municipio-a/diario/aparelhos', 'POST', 'cors'],
        ['/m/municipio-a/escolas/1/alunos', 'GET', 'navigate'],
        ['/api/alunos.json', 'GET', 'cors'],
        ['/diario-estatico/diario.css?dados=1', 'GET', 'cors'],
        ['/diario-manifesto/municipio-a.webmanifest', 'GET', 'cors'],
        ['https://externo.invalid/diario.css', 'GET', 'cors'],
    ]) {
        assert.equal(sw.request(path, method, mode), undefined, path);
    }
    const size = sw.entries.size;
    const online = await sw.request('/m/municipio-a/diario', 'GET', 'navigate');
    assert.equal(await online.text(), 'public static');
    assert.equal(sw.entries.size, size);
    assert.equal(sw.entries.has(origin + '/m/municipio-a/diario'), false);
    sw.offline();
    assert.equal(await sw.request('/m/municipio-a/diario', 'GET', 'navigate'), sw.entries.get(origin + '/diario-estatico/sem-conexao.html'));
    assert.equal(sw.entries.size, size);
});

test('casca estática não contém dados e cliente não usa armazenamento em texto aberto', () => {
    const html = readFileSync(new URL('../../public/diario-estatico/sem-conexao.html', import.meta.url), 'utf8');
    const js = readFileSync(new URL('../../public/diario-estatico/diario.js', import.meta.url), 'utf8');
    assert.doesNotMatch(html, /\/m\/|csrf|presencas|student_id|<script(?![^>]*src=)[^>]*>/i);
    assert.match(html, /script-src 'self'/);
    assert.doesNotMatch(js, /(?:localStorage|sessionStorage|indexedDB)\s*[.\[]/i);
    assert.match(js, /credentials: 'same-origin', cache: 'no-store'/);
    assert.doesNotMatch(js, /keyValue\.textContent/);
    assert.match(js, /from '\.\/cofre\.js'/);
});
