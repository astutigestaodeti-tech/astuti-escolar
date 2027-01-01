{{--
    Recursos de acessibilidade no padrão do Astuti Primeira Infância, num botão do cabeçalho
    (sem faixa extra, para o conteúdo começar alto). As escolhas ficam neste navegador.
--}}
<div class="acessibilidade-area barra-item-direita">
    <button type="button" class="acessibilidade-gatilho" aria-expanded="false" aria-controls="painel-acessibilidade" data-barra-gatilho title="Acessibilidade">
        <x-icon name="acessibilidade" :size="20" />
        <span class="sr-only">Acessibilidade</span>
    </button>
    <div id="painel-acessibilidade" class="barra-submenu painel-acessibilidade" hidden>
        <p class="barra-submenu-titulo">Acessibilidade</p>
        <div class="acessibilidade-grupo" role="group" aria-labelledby="acessibilidade-texto">
            <span id="acessibilidade-texto">Tamanho do texto</span>
            <div class="acessibilidade-botoes">
                <button type="button" data-acessibilidade-fonte="menor" aria-label="Diminuir o texto">A<span aria-hidden="true">-</span></button>
                <button type="button" data-acessibilidade-fonte="normal" aria-label="Tamanho normal do texto">A</button>
                <button type="button" data-acessibilidade-fonte="maior" aria-label="Aumentar o texto">A<span aria-hidden="true">+</span></button>
            </div>
        </div>
        <label class="acessibilidade-opcao"><input type="checkbox" data-acessibilidade-opcao="contraste"> Alto contraste</label>
        <label class="acessibilidade-opcao"><input type="checkbox" data-acessibilidade-opcao="espacamento"> Espaçamento ampliado</label>
        <label class="acessibilidade-opcao"><input type="checkbox" data-acessibilidade-opcao="links"> Sublinhar todos os links</label>
        <label class="acessibilidade-opcao"><input type="checkbox" data-acessibilidade-opcao="movimento"> Reduzir animações</label>
        <details class="acessibilidade-atalhos">
            <summary>Atalhos de teclado</summary>
            <dl>
                <div><dt><kbd>Ctrl</kbd> + <kbd>K</kbd> ou <kbd>/</kbd></dt><dd>Buscar funções</dd></div>
                <div><dt><kbd>Tab</kbd></dt><dd>Primeiro link: ir para o conteúdo ou para o menu</dd></div>
                <div><dt><kbd>←</kbd> <kbd>→</kbd></dt><dd>Percorrer os grupos do menu</dd></div>
                <div><dt><kbd>↓</kbd></dt><dd>Abrir o grupo do menu</dd></div>
                <div><dt><kbd>Esc</kbd></dt><dd>Fechar o menu ou a janela aberta</dd></div>
            </dl>
        </details>
        <button type="button" class="acessibilidade-restaurar" data-acessibilidade-restaurar>Voltar ao padrão</button>
    </div>
</div>
