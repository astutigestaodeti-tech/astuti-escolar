import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';
import test from 'node:test';

const cssDir = new URL('../../public/css/', import.meta.url);

// Padrão do Astuti Primeira Infância e do Astuti Contábil (pedido do Jefferson, 01/01/2027):
// retrato com 25 mm à esquerda e 15 mm nos outros lados, furos da pasta AZ e setinha na margem esquerda
// (furos a 106,5 e 186,5 mm do topo, seta a 146,5 mm); paisagem com 25 mm em cima e 15 mm nos outros lados,
// furos e setinha na margem de cima.
const FUROS_RETRATO = /@left-middle\s*\{content:url\("data:image\/svg\+xml,[^"]*cx='12' cy='91\.5'[^"]*cy='171\.5'[^"]*points='3,131\.5/;
const FUROS_PAISAGEM = /@top-left\s*\{content:url\("data:image\/svg\+xml,[^"]*cx='91\.5' cy='12'[^"]*cx='171\.5'[^"]*points='131\.5,3/;

test('todos os estilos de página impressa usam A4 e margens institucionais', () => {
    let count = 0;
    for (const file of readdirSync(cssDir).filter(name => name.endsWith('.css'))) {
        const css = readFileSync(new URL(file, cssDir), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
        for (const rule of css.matchAll(/@page\s*([^{}]*)\{((?:[^{}]|\{[^{}]*\})*)\}/g)) {
            count++;
            const size = rule[2].match(/\bsize:\s*A4\s+(portrait|landscape)\s*;/);
            assert.ok(size, file);
            if (size[1] === 'landscape') {
                assert.match(rule[2], /\bmargin:\s*25mm\s+15mm\s+15mm\s+15mm\s*;/, file);
                assert.match(rule[2], FUROS_PAISAGEM, file);
                // A regra geral de retrato vale para todas as folhas: em paisagem, apagar os furos da esquerda.
                assert.match(rule[2], /@left-middle\s*\{content:none\}/, file);
            } else {
                assert.match(rule[2], /\bmargin:\s*15mm\s+15mm\s+15mm\s+25mm\s*;/, file);
                assert.match(rule[2], FUROS_RETRATO, file);
                assert.match(rule[2], /@top-left\s*\{content:none\}/, file);
            }
            assert.doesNotMatch(rule[2].replace(/\{[^{}]*\}/g, ''), /\bmargin-(?:top|right|bottom|left)\s*:/, file);
        }
    }
    assert.ok(count >= 10, 'As regras de página existentes precisam ser verificadas.');
});

test('estilo principal oferece A4 retrato como fallback e mantém frequência em paisagem', () => {
    const css = readFileSync(new URL('astuti.css', cssDir), 'utf8');
    assert.match(css, /@page\s*\{\s*size:A4 portrait;\s*margin:15mm 15mm 15mm 25mm;/);
    assert.match(css, /@page frequencia-mensal\s*\{\s*size:A4 landscape;/);
});

test('texto corrido dos relatórios é justificado e sem recuo de parágrafo (ganha espaço na folha)', () => {
    for (const file of ['documento-padrao.css', 'impressao-municipal.css']) {
        const css = readFileSync(new URL(file, cssDir), 'utf8');
        assert.match(css, /\{\s*text-align:justify;hyphens:auto/, file);
        assert.match(css, /:not\(:is\(table, ul, ol, dl/, file);
    }
    for (const file of readdirSync(cssDir).filter((nome) => nome.endsWith('.css'))) {
        const css = readFileSync(new URL(file, cssDir), 'utf8');
        assert.doesNotMatch(css, /text-indent:\s*1[.,]5cm/, file);
    }
});

test('rodapé institucional cabe numa linha por item no papel', () => {
    const css = readFileSync(new URL('documento-oficial.css', cssDir), 'utf8');
    // Fonte proporcional à largura da folha e ao tamanho do texto, entre 6,5 e 8,5 pt, sem quebrar a linha.
    assert.match(css, /\.doc-rodape p\[style\*="--caracteres"\]\{white-space:nowrap;font-size:clamp\(6\.5pt, calc\(100cqw \/ \(var\(--caracteres, 100\) \* \.56\)\), 8\.5pt\)/);
    assert.match(css, /\.doc-rodape\{[^}]*container-type:inline-size/);
    const blade = readFileSync(new URL('../../resources/views/components/documento/rodape.blade.php', import.meta.url), 'utf8');
    assert.equal((blade.match(/--caracteres:/g) || []).length, 3);
});

test('células de tabela não partem palavras no meio (Posição, Maternal I, Aguardando)', () => {
    for (const file of readdirSync(cssDir).filter(name => name.endsWith('.css'))) {
        const css = readFileSync(new URL(file, cssDir), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
        for (const rule of css.matchAll(/([^{}]*)\{([^{}]*)\}/g)) {
            if (/(^|[\s,>.])(th|td)\b/.test(rule[1])) {
                assert.doesNotMatch(rule[2], /overflow-wrap:\s*anywhere|word-break:\s*break-all/, `${file}: ${rule[1].trim()}`);
            }
        }
    }
    const fila = readFileSync(new URL('lista-espera.css', cssDir), 'utf8');
    assert.match(fila, /lista-espera-tabela td:nth-child\(6\)[^{]*\{white-space:nowrap!important\}/);
    assert.match(fila, /nota-uma-linha\{[^}]*white-space:nowrap!important/);
});

test('tabela do relatório cabe na folha também na tela, sem fundo cinza na coluna do nome', () => {
    const css = readFileSync(new URL('documento-padrao.css', cssDir), 'utf8');
    // Fora do @media print: a folha desenhada na tela segue as mesmas regras.
    const tela = css.split('@media print')[0];
    assert.match(tela, /\.documento-papel table\{max-width:100%;min-width:0!important\}/);
    assert.match(tela, /\.documento-papel table :is\(th,td\)\{white-space:normal;min-width:0!important/);
    assert.match(tela, /\.documento-papel table :is\(tbody th,tfoot th,tfoot td\)\{background:transparent/);
    const municipal = readFileSync(new URL('impressao-municipal.css', cssDir), 'utf8');
    assert.match(municipal, /table\{width:100%!important;min-width:0!important;table-layout:fixed!important/);
    assert.match(municipal, /overflow-wrap:break-word!important/);
    const fila = readFileSync(new URL('lista-espera.css', cssDir), 'utf8');
    assert.match(fila, /@page lista-espera\{size:A4 landscape;margin:25mm 15mm 15mm 15mm/);
    const workflow = readFileSync(new URL('../../.github/workflows/testes.yml', import.meta.url), 'utf8');
    assert.match(workflow, /checar-largura-relatorios\.py/);
});
