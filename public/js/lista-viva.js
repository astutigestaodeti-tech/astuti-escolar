// Listas no padrão do Astuti Primeira Infância e do Astuti Contábil:
// 1) pesquisa enquanto digita (o servidor filtra, sem diferença de acento ou cedilha);
// 2) filtro na própria tabela, para listas curtas sem paginação.
// Sem JavaScript, os formulários continuam funcionando com o botão Pesquisar.
(() => {
    'use strict';
    const ESPERA_MS = 350;
    let anunciador = document.getElementById('anuncio-lista');
    if (!anunciador) {
        anunciador = document.createElement('div');
        anunciador.id = 'anuncio-lista';
        anunciador.className = 'sr-only';
        anunciador.setAttribute('role', 'status');
        anunciador.setAttribute('aria-live', 'polite');
        document.body.appendChild(anunciador);
    }
    const anunciar = (texto) => {
        anunciador.textContent = '';
        window.setTimeout(() => { anunciador.textContent = texto; }, 60);
    };
    const normalizar = (texto) => String(texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .toLocaleLowerCase('pt-BR').replace(/\s+/g, ' ').trim();

    for (const formulario of document.querySelectorAll('form[data-pesquisa-viva]')) {
        const alvo = formulario.dataset.pesquisaViva;
        let espera = null;
        let controle = null;
        let ultimo = null;
        const endereco = () => {
            const url = new URL(formulario.action, window.location.origin);
            const parametros = new URLSearchParams();
            new FormData(formulario).forEach((valor, nome) => {
                if (typeof valor === 'string' && valor.trim() !== '') parametros.append(nome, valor.trim());
            });
            url.search = parametros.toString();
            return url;
        };
        const atualizar = async () => {
            const regiao = document.getElementById(alvo);
            if (!regiao) return;
            const url = endereco();
            if (url.toString() === ultimo) return;
            ultimo = url.toString();
            controle?.abort();
            const atual = new AbortController();
            controle = atual;
            regiao.setAttribute('aria-busy', 'true');
            const falhou = () => {
                if (controle !== atual) return;
                regiao.removeAttribute('aria-busy');
                ultimo = null;
                anunciar('Não foi possível atualizar a lista. A lista mostrada ainda é a anterior; use Pesquisar para tentar de novo.');
            };
            try {
                const resposta = await fetch(url, {
                    headers: {'X-Pesquisa-Viva': '1', Accept: 'text/html'},
                    credentials: 'same-origin', redirect: 'error', signal: atual.signal,
                });
                if (!resposta.ok || !resposta.headers.get('content-type')?.includes('text/html')) return falhou();
                const documento = new DOMParser().parseFromString(await resposta.text(), 'text/html');
                const nova = documento.getElementById(alvo);
                if (!nova) return falhou();
                if (controle !== atual) return;
                regiao.replaceWith(document.importNode(nova, true));
                // Contagens e referências fora da tabela (cabeçalho, "Referência: ...")
                // acompanham o filtro: cada uma com id e data-lista-acompanha.
                for (const antigo of document.querySelectorAll('[data-lista-acompanha][id]')) {
                    const novo = documento.getElementById(antigo.id);
                    if (novo) antigo.replaceWith(document.importNode(novo, true));
                }
                window.history.replaceState(null, '', url);
                const resumo = nova.dataset.resumo;
                if (resumo) anunciar(resumo);
            } catch (erro) {
                if (erro.name !== 'AbortError') falhou();
            }
        };
        const agendar = () => {
            window.clearTimeout(espera);
            espera = window.setTimeout(atualizar, ESPERA_MS);
        };
        formulario.querySelectorAll('input[type="search"], input[type="text"]').forEach((campo) => campo.addEventListener('input', agendar));
        // Delegado no formulário: um filtro trocado pela própria lista (por exemplo,
        // as turmas do ano escolhido) continua atualizando a busca.
        formulario.addEventListener('change', (evento) => {
            if (!(evento.target instanceof HTMLSelectElement)) return;
            window.clearTimeout(espera);
            atualizar();
        });
        formulario.addEventListener('submit', (evento) => {
            evento.preventDefault();
            window.clearTimeout(espera);
            ultimo = null;
            atualizar();
        });
        formulario.classList.add('pesquisa-viva-ativa');
    }

    for (const campo of document.querySelectorAll('input[data-filtro-tabela]')) {
        const tabela = document.getElementById(campo.dataset.filtroTabela);
        if (!tabela) continue;
        const linhas = Array.from(tabela.tBodies[0]?.rows ?? []);
        const textos = linhas.map((linha) => normalizar(linha.textContent));
        const vazio = document.getElementById(campo.dataset.filtroVazio || '');
        const nome = campo.dataset.filtroNome || 'itens';
        let espera = null;
        const filtrar = () => {
            const palavras = normalizar(campo.value).split(' ').filter(Boolean);
            let visiveis = 0;
            linhas.forEach((linha, i) => {
                const mostra = palavras.every((palavra) => textos[i].includes(palavra));
                linha.hidden = !mostra;
                if (mostra) visiveis += 1;
            });
            if (vazio) vazio.hidden = visiveis > 0;
            anunciar(palavras.length ? `${visiveis} de ${linhas.length} ${nome} na tela.` : `${linhas.length} ${nome} na tela.`);
        };
        campo.closest('[data-filtro-caixa]')?.removeAttribute('hidden');
        campo.addEventListener('input', () => {
            window.clearTimeout(espera);
            espera = window.setTimeout(filtrar, 150);
        });
    }
})();

// "Imprimir lista" (padrão das telas): imprime a tela atual, ou abre a lista inteira
// da busca em andamento na mesma aba, que chama a impressão e depois volta para a lista.
(() => {
    'use strict';
    for (const botao of document.querySelectorAll('[data-imprimir-lista]')) {
        botao.addEventListener('click', () => window.print());
    }
    for (const link of document.querySelectorAll('a[data-imprimir-completa]')) {
        link.addEventListener('click', () => {
            // A pesquisa enquanto digita muda o endereço sem recarregar: parte do endereço atual.
            const url = new URL(window.location.href);
            url.searchParams.delete('page');
            url.searchParams.set('imprimir', '1');
            link.href = url.toString();
        });
    }
    // Total da lista impressa: reconta as linhas visíveis quando a tabela tem filtro na própria tela.
    window.addEventListener('beforeprint', () => {
        for (const total of document.querySelectorAll('[data-total-lista]')) {
            const tabela = total.closest('.lista-impressa-resumo')?.previousElementSibling;
            if (!(tabela instanceof HTMLTableElement)) continue;
            const todas = [...tabela.tBodies].flatMap(corpo => [...corpo.rows]);
            if (!todas.some(linha => linha.hidden)) continue;
            const linhas = todas.filter(linha => !linha.hidden).length;
            const n = linhas.toLocaleString('pt-BR');
            total.textContent = 'Total: ' + n + ' ' + (linhas === 1 ? total.dataset.singular : total.dataset.plural) + '.';
        }
    });
    if (document.querySelector('[data-imprimir-ao-abrir]')) {
        // Veio do botão "Imprimir lista" desta mesma aba: terminada a impressão, volta para a lista.
        let origem = null;
        try {
            origem = document.referrer ? new URL(document.referrer) : null;
        } catch (erro) {
            origem = null;
        }
        const voltar = origem !== null && origem.origin === window.location.origin && window.history.length > 1;
        if (voltar) {
            window.addEventListener('afterprint', () => window.history.back(), {once: true});
        }
        window.addEventListener('load', () => window.setTimeout(() => window.print(), 250), {once: true});
    }
})();

// Orientação A4 das listas impressas (padrão do Astuti Contábil e do Primeira Infância): retrato por padrão;
// tabela com 8 colunas ou mais vai para paisagem, com margem de 25 mm em cima e 15 mm nos outros lados e os
// furos da pasta AZ e a setinha na margem de cima (centros a 106,5 e 186,5 mm da borda esquerda, seta a 146,5 mm).
(() => {
    'use strict';
    const corpo = document.body;
    if (!corpo?.classList.contains('impressao-municipal-comum') || !('adoptedStyleSheets' in document)) return;
    if (!document.querySelector('main .tabela > thead > tr > th:nth-child(8), main table > thead > tr > th:nth-child(8)')) return;
    const furos = 'data:image/svg+xml,%3Csvg xmlns=%27http://www.w3.org/2000/svg%27 width=%27267mm%27 height=%2725mm%27 viewBox=%270 0 267 25%27%3E%3Ccircle cx=%2791.5%27 cy=%2712%27 r=%273%27 fill=%27%23c4c4c4%27/%3E%3Ccircle cx=%27171.5%27 cy=%2712%27 r=%273%27 fill=%27%23c4c4c4%27/%3E%3Cpolygon points=%27131.5,3 129.5,8 133.5,8%27 fill=%27%23999999%27/%3E%3C/svg%3E';
    const estilo = new CSSStyleSheet();
    estilo.replaceSync('@page { size: A4 landscape; margin: 25mm 15mm 15mm 15mm; @left-middle { content: none; } '
        + '@top-left { content: url("' + furos + '"); width: 267mm; height: 25mm; margin: 0; padding: 0; font-size: 0; line-height: 0; vertical-align: top; text-align: left; } }');
    document.adoptedStyleSheets = [...document.adoptedStyleSheets, estilo];
    document.documentElement.classList.add('impressao-paisagem');
})();
