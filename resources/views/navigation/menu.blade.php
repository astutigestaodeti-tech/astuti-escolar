<nav class="menu nav-tarefas" id="menu-principal" @if ($navegacao['contadoresUrl'] ?? null) data-nav-count-url="{{ $navegacao['contadoresUrl'] }}" @endif @if ($navegacao['escola']) aria-labelledby="nav-contexto-titulo" @else aria-label="Funções autorizadas" @endif>
    @if ($navegacao['escola'])
        <div class="nav-contexto">
            <h2 id="nav-contexto-titulo">{{ $navegacao['escola'] }}</h2>
            @if ($navegacao['trocarEscola'] ?? null)
                @include('navigation.item', ['item' => $navegacao['trocarEscola'], 'grupoDireto' => null, 'trocaEscola' => true])
            @endif
        </div>
    @endif
    @foreach ($navegacao['menu'] as $grupo => $itens)
        @if (count($itens) === 1)
            @include('navigation.item', ['item' => $itens[0], 'grupoDireto' => $grupo, 'trocaEscola' => false])
        @else
            <details class="nav-grupo" data-nav-group="{{ $grupo }}" @if (collect($itens)->contains('ativo', true) || count($navegacao['menu']) === 1) open @endif>
                <summary>
                    <span class="nav-grupo-titulo">
                        <span>{{ $grupo }}</span>
                        @if (collect($itens)->contains(fn ($item) => ($item['contadorChave'] ?? null) !== null))
                            <span class="contador nav-contador-grupo" data-nav-count-slot="grupo" data-nav-count-group="{{ $grupo }}" data-nav-group-count role="img" hidden></span>
                        @endif
                    </span>
                </summary>
                @foreach ($itens as $item)
                    @include('navigation.item', ['item' => $item, 'grupoDireto' => null, 'trocaEscola' => false])
                @endforeach
            </details>
        @endif
    @endforeach
</nav>
