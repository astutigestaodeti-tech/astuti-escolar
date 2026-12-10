@if ($item['post'])
    <form method="POST" action="{{ $item['url'] }}">
        @csrf
        <button class="menu-item nav-sair {{ $grupoDireto !== null ? 'nav-item-direto' : '' }}" type="submit" @if ($grupoDireto !== null) data-nav-direct="{{ $grupoDireto }}" title="{{ $grupoDireto }}" @endif>{{ $item['titulo'] }}</button>
    </form>
@else
    <a class="menu-item {{ $item['ativo'] ? 'ativo' : '' }} {{ $grupoDireto !== null ? 'nav-item-direto' : '' }} {{ $trocaEscola ? 'nav-trocar-escola' : '' }}" href="{{ $item['url'] }}" data-nav-route="{{ $item['rota'] }}" @if ($grupoDireto !== null) data-nav-direct="{{ $grupoDireto }}" title="{{ $grupoDireto }}" @endif @if ($trocaEscola) data-nav-school-switch @endif @if ($item['ativo']) aria-current="page" @endif>
        <span>{{ $item['titulo'] }}</span>
        @if ($item['contadorChave'] ?? null)
            <span class="contador" data-nav-count-slot="{{ $item['contadorChave'] }}" data-nav-count-group="{{ $item['grupo'] }}" data-nav-count-label="{{ $item['contadorRotulo'] }}" data-nav-item-count role="img" hidden></span>
        @endif
    </a>
@endif
