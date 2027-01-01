{{--
    Barra superior de funções (padrão do Astuti Primeira Infância e do Astuti Contábil):
    grupos do catálogo como menus em cascata, grupo de um item só como link direto.
    Mesmos itens, permissões e atributos data-nav-* do menu lateral anterior.
--}}
@php
    $grupos = collect($navegacao['menu'])->except('Conta');
    $total = $grupos->count();
@endphp
<nav class="barra-menu nav-tarefas" id="menu-principal" @if ($navegacao['contadoresUrl'] ?? null) data-nav-count-url="{{ $navegacao['contadoresUrl'] }}" @endif aria-label="Funções autorizadas" tabindex="-1">
    <ul class="barra-nivel-1">
        @foreach ($grupos as $grupo => $itens)
            @php
                $idGrupo = 'barra-grupo-'.$loop->index;
                $contemAtual = collect($itens)->contains('ativo', true);
                $temContador = collect($itens)->contains(fn ($item) => ($item['contadorChave'] ?? null) !== null);
            @endphp
            <li class="barra-item {{ $loop->index >= max(1, $total - 2) ? 'barra-item-direita' : '' }}">
                @if (count($itens) === 1)
                    @include('navigation.item', ['item' => $itens[0], 'grupoDireto' => $grupo, 'trocaEscola' => false])
                @else
                    <button type="button" class="barra-gatilho {{ $contemAtual ? 'contem-atual' : '' }}" aria-expanded="false" aria-controls="{{ $idGrupo }}" data-barra-gatilho data-nav-group="{{ $grupo }}">
                        <span>{{ $grupo }}</span>
                        @if ($temContador)
                            <span class="contador nav-contador-grupo" data-nav-count-slot="grupo" data-nav-count-group="{{ $grupo }}" data-nav-group-count role="img" hidden></span>
                        @endif
                        <x-icon name="seta-baixo" :size="15" class="barra-seta" />
                    </button>
                    <div id="{{ $idGrupo }}" class="barra-submenu {{ count($itens) > 9 ? 'barra-submenu-colunas' : '' }}" hidden>
                        @foreach ($itens as $item)
                            @include('navigation.item', ['item' => $item, 'grupoDireto' => null, 'trocaEscola' => false])
                        @endforeach
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
</nav>
