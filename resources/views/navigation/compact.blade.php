@php
    $navMunicipio = request()->attributes->get('astuti.municipality');
    $navegacao = $navMunicipio ? app(\App\Navigation\CatalogoNavegacao::class)->para(request(), $navMunicipio) : ['menu' => [], 'busca' => [], 'escola' => null, 'trocarEscola' => null, 'grupo' => null, 'ativo' => null];
@endphp
@if ($navegacao['menu'] !== [])
    <div class="nav-compacta">
        <nav class="nav-trilha-compacta" aria-label="Você está em">
            <span>{{ $navegacao['escola'] ?? 'Rede' }}</span>
            @if ($navegacao['grupo'])<span>{{ $navegacao['grupo'] }}</span>@endif
            @if ($navegacao['ativo'])<span aria-current="page">{{ $navegacao['ativo'] }}</span>@endif
        </nav>
        @include('navigation.search', ['navegacao' => $navegacao])
        <details class="nav-compacta-grupo">
            <summary>Menu de funções</summary>
            @include('navigation.menu', ['navegacao' => $navegacao])
        </details>
    </div>
@endif
