@if ($navegacao['busca'] !== [])
    <button type="button" class="nav-busca-abrir" data-nav-search-open aria-haspopup="dialog" aria-controls="busca-funcoes" hidden>
        Buscar funções <kbd>Ctrl+K</kbd>
    </button>
    <dialog id="busca-funcoes" class="nav-dialogo" aria-labelledby="busca-funcoes-titulo" data-nav-search>
        <div class="nav-dialogo-cabecalho">
            <h2 id="busca-funcoes-titulo">Buscar funções</h2>
            <button type="button" data-nav-search-close aria-label="Fechar busca">Fechar</button>
        </div>
        <label for="busca-funcoes-texto">Nome ou termo usual</label>
        <input id="busca-funcoes-texto" type="search" autocomplete="off" spellcheck="false" data-nav-query placeholder="Ex.: matrícula, censo, PEI">
        <p class="nav-dica">Somente funções autorizadas. Não pesquisa pessoas. Use as setas, Enter ou Escape.</p>
        <p role="status" aria-live="polite" data-nav-status></p>
        <ul class="nav-resultados" aria-label="Resultados da busca">
            @foreach ($navegacao['busca'] as $item)
                <li data-nav-result data-nav-terms="{{ $item['busca'] }}" data-nav-title="{{ $item['titulo'] }}" data-nav-synonyms="{{ $item['sinonimos'] }}">
                    <a href="{{ $item['url'] }}" data-nav-search-route="{{ $item['rota'] }}">
                        <strong>{{ $item['titulo'] }}</strong>
                        <small>{{ $item['grupo'] }}@if ($item['escolher']) · Escolher escola primeiro @endif</small>
                        <small class="nav-sinonimo" data-nav-match hidden></small>
                    </a>
                </li>
            @endforeach
        </ul>
    </dialog>
@endif
