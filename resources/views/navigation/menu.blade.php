<nav class="menu nav-tarefas" id="menu-principal" aria-label="Funções autorizadas">
    @if ($navegacao['escola'])
        <p class="nav-contexto">{{ $navegacao['escola'] }}</p>
    @endif
    @foreach ($navegacao['menu'] as $grupo => $itens)
        <details class="nav-grupo" @if (collect($itens)->contains('ativo', true) || count($navegacao['menu']) === 1) open @endif>
            <summary>{{ $grupo }}</summary>
            @foreach ($itens as $item)
                @if ($item['post'])
                    <form method="POST" action="{{ $item['url'] }}">
                        @csrf
                        <button class="menu-item nav-sair" type="submit">{{ $item['titulo'] }}</button>
                    </form>
                @else
                    <a class="menu-item {{ $item['ativo'] ? 'ativo' : '' }}" href="{{ $item['url'] }}" data-nav-route="{{ $item['rota'] }}" @if ($item['ativo']) aria-current="page" @endif>
                        <span>{{ $item['titulo'] }}</span>
                        @if ($item['contador'] !== null)
                            <span class="contador" aria-label="{{ $item['contadorRotulo'] }}: {{ $item['contador'] }}" title="{{ $item['contadorRotulo'] }}">{{ $item['contador'] }}</span>
                        @endif
                    </a>
                @endif
            @endforeach
        </details>
    @endforeach
</nav>
