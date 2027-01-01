{{--
    Barra superior de funções no padrão do Astuti Primeira Infância: grupos do catálogo com ícone,
    seta e LED de estado em cascata; grupo de um item só vira link direto.
    Mesmos itens, permissões e atributos data-nav-* do menu lateral anterior.
    LED (igual ao PI): verde = módulos em funcionamento; dourado = módulos em preparação.
--}}
@php
    $grupos = collect($navegacao['menu'])->except('Conta');
    $total = $grupos->count();
    $icones = [
        'Início' => 'painel', 'Escolas' => 'escola', 'Secretaria da rede' => 'pasta', 'Pedagógico' => 'turmas',
        'Programas e obrigações' => 'conferir', 'Equipe multiprofissional' => 'alunos', 'Alimentação escolar' => 'prato',
        'Console técnico' => 'engrenagem', 'Visão e pendências' => 'painel', 'Alunos e matrículas' => 'alunos',
        'Turmas e diário' => 'turmas', 'Acompanhamento' => 'acompanhar', 'Serviços' => 'pasta',
        'Censo da escola' => 'documentos', 'Indicadores' => 'indicadores',
    ];
    // Rótulos curtos na barra para caber numa linha só, como no PI; o nome completo fica
    // no título do submenu, na dica do botão e para leitores de tela.
    $curtos = [
        'Visão e pendências' => 'Visão geral', 'Alunos e matrículas' => 'Alunos', 'Turmas e diário' => 'Turmas',
        'Acompanhamento' => 'Acompanhar', 'Censo da escola' => 'Censo', 'Secretaria da rede' => 'Secretaria',
        'Programas e obrigações' => 'Programas', 'Equipe multiprofissional' => 'Equipe',
        'Alimentação escolar' => 'Alimentação', 'Console técnico' => 'Técnico',
    ];
@endphp
<nav class="barra-menu nav-tarefas" id="menu-principal" @if ($navegacao['contadoresUrl'] ?? null) data-nav-count-url="{{ $navegacao['contadoresUrl'] }}" @endif aria-label="Funções autorizadas" tabindex="-1">
    <ul class="barra-nivel-1">
        @foreach ($grupos as $grupo => $itens)
            @php
                $idGrupo = 'barra-grupo-'.$loop->index;
                $contemAtual = collect($itens)->contains('ativo', true);
                $temContador = collect($itens)->contains(fn ($item) => ($item['contadorChave'] ?? null) !== null);
                $icone = $icones[$grupo] ?? 'pasta';
            @endphp
            <li class="barra-item {{ $loop->index >= max(1, $total - 3) ? 'barra-item-direita' : '' }}">
                @if (count($itens) === 1)
                    <span class="barra-direto">
                        <x-icon :name="$icone" :size="18" class="barra-icone" />
                        @include('navigation.item', ['item' => $itens[0], 'grupoDireto' => $grupo, 'trocaEscola' => false])
                    </span>
                @else
                    <button type="button" class="barra-gatilho {{ $contemAtual ? 'contem-atual' : '' }}" aria-expanded="false" aria-controls="{{ $idGrupo }}" data-barra-gatilho data-nav-group="{{ $grupo }}" title="{{ $grupo }}">
                        <x-icon :name="$icone" :size="18" class="barra-icone" />
                        @if (isset($curtos[$grupo]))
                            <span aria-hidden="true">{{ $curtos[$grupo] }}</span><span class="sr-only">{{ $grupo }}</span>
                        @else
                            <span>{{ $grupo }}</span>
                        @endif
                        @if ($temContador)
                            <span class="contador nav-contador-grupo" data-nav-count-slot="grupo" data-nav-count-group="{{ $grupo }}" data-nav-group-count role="img" hidden></span>
                        @endif
                        <x-icon name="seta-baixo" :size="15" class="barra-seta" />
                        <span class="led led-verde" title="Módulos em funcionamento" aria-hidden="true"></span>
                        <span class="sr-only">, módulos em funcionamento</span>
                    </button>
                    <div id="{{ $idGrupo }}" class="barra-submenu {{ count($itens) > 9 ? 'barra-submenu-colunas' : '' }}" hidden>
                        <p class="barra-submenu-titulo">{{ $grupo }}</p>
                        @foreach ($itens as $item)
                            @include('navigation.item', ['item' => $item, 'grupoDireto' => null, 'trocaEscola' => false])
                        @endforeach
                    </div>
                @endif
            </li>
        @endforeach
    </ul>
</nav>
