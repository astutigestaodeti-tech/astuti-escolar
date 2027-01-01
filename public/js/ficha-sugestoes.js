// Pesquisa da ficha no padrão do Astuti Primeira Infância: ao digitar, mostra os nomes encontrados
// numa lista suspensa (combobox acessível). Escolher um nome abre a ficha; Enter sem escolher envia o
// formulário, que abre a primeira ficha da lista filtrada. Os nomes vêm da própria lista do servidor,
// com o cabeçalho X-Sugestoes, então valem as mesmas permissões e a busca sem acento e cedilha.
(() => {
    'use strict';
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

    document.querySelectorAll('input[data-sugestoes-ficha]').forEach((campo, indice) => {
        const lista = document.createElement('ul');
        lista.id = `${campo.id}-sugestoes`;
        lista.className = 'sugestoes-ficha';
        lista.setAttribute('role', 'listbox');
        lista.setAttribute('aria-label', 'Nomes encontrados');
        lista.hidden = true;
        campo.insertAdjacentElement('afterend', lista);
        campo.setAttribute('role', 'combobox');
        campo.setAttribute('aria-autocomplete', 'list');
        campo.setAttribute('aria-expanded', 'false');
        campo.setAttribute('aria-controls', lista.id);

        let itens = [];
        let ativa = -1;
        let espera = null;
        let controle = null;

        const fechar = () => {
            lista.hidden = true;
            ativa = -1;
            campo.setAttribute('aria-expanded', 'false');
            campo.removeAttribute('aria-activedescendant');
        };
        const marcar = (posicao) => {
            const opcoes = [...lista.children].filter((item) => item.getAttribute('role') === 'option');
            if (!opcoes.length) return;
            ativa = (posicao + opcoes.length) % opcoes.length;
            opcoes.forEach((item, i) => item.setAttribute('aria-selected', String(i === ativa)));
            campo.setAttribute('aria-activedescendant', opcoes[ativa].id);
            opcoes[ativa].scrollIntoView({block: 'nearest'});
        };
        const abrir = (posicao) => {
            const item = itens[posicao];
            if (!item) return;
            const url = new URL(item.url, window.location.origin);
            if (url.origin !== window.location.origin) return;
            fechar();
            window.location.assign(url.toString());
        };
        const desenhar = (termo) => {
            const opcoes = itens.map((dado, i) => {
                const item = document.createElement('li');
                item.id = `${campo.id}-opcao-${indice}-${i}`;
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', 'false');
                const nome = document.createElement('span');
                nome.className = 'sugestao-nome';
                nome.textContent = dado.nome;
                item.append(nome);
                if (dado.detalhe) {
                    const detalhe = document.createElement('span');
                    detalhe.className = 'sugestao-detalhe';
                    detalhe.textContent = dado.detalhe;
                    item.append(' ', detalhe);
                }
                item.addEventListener('mousedown', (evento) => {
                    evento.preventDefault();
                    abrir(i);
                });
                return item;
            });
            if (!opcoes.length && termo.length >= 2) {
                const vazio = document.createElement('li');
                vazio.className = 'sugestao-detalhe sugestao-vazia';
                vazio.textContent = 'Nenhum nome encontrado.';
                opcoes.push(vazio);
            }
            lista.replaceChildren(...opcoes);
            ativa = -1;
            campo.removeAttribute('aria-activedescendant');
            const aberta = opcoes.length > 0 && document.activeElement === campo;
            lista.hidden = !aberta;
            campo.setAttribute('aria-expanded', String(aberta && itens.length > 0));
            if (aberta) anunciar(itens.length ? `${itens.length} ${itens.length === 1 ? 'nome encontrado' : 'nomes encontrados'}.` : 'Nenhum nome encontrado.');
        };
        const buscar = async () => {
            const termo = campo.value.trim();
            if (termo.length < 2) {
                itens = [];
                desenhar(termo);
                return;
            }
            controle?.abort();
            controle = new AbortController();
            try {
                const endereco = new URL(campo.dataset.sugestoesFicha, window.location.origin);
                for (const oculto of campo.form?.querySelectorAll('input[type="hidden"]') ?? []) {
                    if (oculto.name !== 'abrir') endereco.searchParams.set(oculto.name, oculto.value);
                }
                endereco.searchParams.set('busca', termo);
                const resposta = await fetch(endereco, {
                    headers: {Accept: 'application/json', 'X-Sugestoes': '1'},
                    credentials: 'same-origin',
                    redirect: 'error',
                    signal: controle.signal,
                });
                if (!resposta.ok) return;
                itens = (await resposta.json()).itens ?? [];
                desenhar(termo);
            } catch (erro) {
                if (erro.name !== 'AbortError') itens = [];
            }
        };

        campo.addEventListener('input', () => {
            window.clearTimeout(espera);
            espera = window.setTimeout(buscar, 200);
        });
        campo.addEventListener('keydown', (evento) => {
            if (evento.key === 'ArrowDown' || evento.key === 'ArrowUp') {
                if (lista.hidden && itens.length) {
                    lista.hidden = false;
                    campo.setAttribute('aria-expanded', 'true');
                }
                if (!lista.hidden) {
                    evento.preventDefault();
                    marcar(ativa + (evento.key === 'ArrowDown' ? 1 : -1));
                }
            } else if (evento.key === 'Enter' && !lista.hidden && ativa >= 0) {
                evento.preventDefault();
                abrir(ativa);
            } else if (evento.key === 'Escape' && !lista.hidden) {
                evento.preventDefault();
                evento.stopPropagation();
                fechar();
            }
        });
        campo.addEventListener('focus', () => {
            if (itens.length) {
                lista.hidden = false;
                campo.setAttribute('aria-expanded', 'true');
            }
        });
        campo.addEventListener('blur', fechar);
    });
})();
