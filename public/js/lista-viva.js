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
        formulario.querySelectorAll('select').forEach((campo) => campo.addEventListener('change', () => {
            window.clearTimeout(espera);
            atualizar();
        }));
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
// da busca em andamento numa aba própria, que chama a impressão ao abrir.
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
    if (document.querySelector('[data-imprimir-ao-abrir]')) {
        window.addEventListener('load', () => window.setTimeout(() => window.print(), 250), {once: true});
    }
})();
