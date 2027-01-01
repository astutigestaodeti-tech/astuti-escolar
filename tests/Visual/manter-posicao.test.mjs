import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const raiz = new URL('../../', import.meta.url);
const ler = caminho => readFileSync(new URL(caminho, raiz), 'utf8');

// Pedido do Jefferson (01/01/2027): ordenar, filtrar, paginar ou salvar não volta ao topo da tela.
test('as duas molduras carregam o script que mantém a posição da tela', () => {
    for (const layout of ['resources/views/layouts/municipal.blade.php', 'resources/views/layouts/documento.blade.php']) {
        assert.match(ler(layout), /js\/manter-posicao\.js/, layout);
    }
});

test('guarda a posição no envio de formulários e na paginação e só restaura na mesma tela', () => {
    const js = ler('public/js/manter-posicao.js');
    assert.match(js, /addEventListener\('submit'/);
    assert.match(js, /\.paginacao a\[href\]/);
    assert.match(js, /salvo\.caminho !== window\.location\.pathname/);
    assert.match(js, /\[role="alert"\]/);
    assert.match(js, /preventScroll: true/);
});

test('Imprimir lista abre na mesma guia, sem target _blank', () => {
    const componente = ler('resources/views/components/imprimir-lista.blade.php');
    assert.doesNotMatch(componente, /target="_blank"/);
    assert.match(ler('public/js/lista-viva.js'), /addEventListener\('afterprint', \(\) => window\.history\.back\(\)/);
});
