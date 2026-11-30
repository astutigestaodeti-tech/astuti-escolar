/* Cache fechado: somente arquivos públicos, estáticos e sem credenciais.
   Alterar a versão quando qualquer arquivo da casca mudar. */
const CACHE = 'astuti-diario-casca-v5';
const SHELL = '/diario-estatico/sem-conexao.html';
const ASSETS = Object.freeze({
    '/diario-estatico/sem-conexao.html': ['text/html'],
    '/diario-estatico/diario.css': ['text/css'],
    '/diario-estatico/diario.js': ['text/javascript', 'application/javascript'],
    '/diario-estatico/cofre.js': ['text/javascript', 'application/javascript'],
    '/diario-estatico/icone-192.png': ['image/png'],
    '/diario-estatico/icone-512.png': ['image/png'],
});

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE);
        try {
            for (const [path, types] of Object.entries(ASSETS)) {
                const url = new URL(path, self.location.origin);
                // Defesa em profundidade: nem uma futura inclusão indevida na
                // lista pode precachear rota municipal, JSON ou URL externa.
                if (url.origin !== self.location.origin || url.pathname !== path ||
                    !/^\/diario-estatico\/[a-z0-9-]+\.(?:html|css|js|png)$/.test(path)) {
                    throw new Error('Arquivo fora da casca estática');
                }
                const response = await fetch(url.href, {credentials: 'omit', cache: 'no-store', redirect: 'error'});
                const mime = (response.headers.get('content-type') || '').split(';')[0].trim().toLowerCase();
                if (!response.ok || response.redirected || response.url !== url.href ||
                    !types.includes(mime) || !['text/html', 'text/css', 'text/javascript', 'application/javascript', 'image/png'].includes(mime) ||
                    /(?:private|no-store)/i.test(response.headers.get('cache-control') || '')) {
                    throw new Error('Resposta não pública ou não estática');
                }
                await cache.put(url.href, response);
            }
        } catch (error) {
            await caches.delete(CACHE);
            throw error;
        }
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) {
            if (name.startsWith('astuti-diario-casca-') && name !== CACHE) await caches.delete(name);
        }
        await self.clients.claim();
    })());
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);
    if (request.method !== 'GET' || url.origin !== self.location.origin) return;
    if (!url.search && Object.hasOwn(ASSETS, url.pathname)) {
        event.respondWith((async () => {
            const cache = await caches.open(CACHE);
            return (await cache.match(url.href)) || fetch(request, {credentials: 'omit', cache: 'no-store'});
        })());
        return;
    }
    // O diário autenticado sempre vai à rede. Só na falha de conexão
    // devolvemos a página estática, nunca um HTML autenticado armazenado.
    if (request.mode === 'navigate' && /^\/m\/[a-z0-9-]+\/diario\/?$/.test(url.pathname)) {
        event.respondWith(fetch(request, {cache: 'no-store'}).catch(async () => {
            const cache = await caches.open(CACHE);
            return (await cache.match(new URL(SHELL, self.location.origin).href)) || Response.error();
        }));
    }
});
