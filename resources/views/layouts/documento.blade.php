<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', 'Documento') | Astuti Gestão Escolar</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/astuti.css') }}?v={{ filemtime(public_path('css/astuti.css')) }}">
    @include('components.documento.estilos-avulso')
    @stack('head')
    <link rel="stylesheet" href="{{ asset('css/documento-padrao.css') }}?v={{ filemtime(public_path('css/documento-padrao.css')) }}">
    <script defer src="{{ asset('js/documento-imprimir.js') }}?v={{ filemtime(public_path('js/documento-imprimir.js')) }}"></script>
    <script src="{{ asset('js/manter-posicao.js') }}?v={{ filemtime(public_path('js/manter-posicao.js')) }}" defer></script>
</head>
<body class="documento-avulso documento-padrao {{ ($orientacaoDocumento ?? 'portrait') === 'landscape' ? 'documento-paisagem' : 'documento-retrato' }} @yield('documento-classe')" data-documento-padrao @isset($documentoExpira) data-cozinha-expira="{{ $documentoExpira }}" @endisset>
@php
    $perfilDocumento = $perfil ?? \App\Models\Tenant\InstitutionProfile::current();
    $escolaDocumento = $escolaDocumento ?? $school ?? null;
    $emissaoDocumento = $dataEmissaoDocumento ?? now('America/Sao_Paulo')->format('d/m/Y H:i');
@endphp
    <nav class="documento-acoes so-tela" aria-label="Ações do documento">
        <a class="botao secundario" href="{{ $voltarDocumento }}">Voltar</a>
        <button type="button" class="botao" data-action="print-document" @isset($documentoExpira) data-cozinha-print disabled @endisset>Imprimir / salvar PDF A4</button>
        @yield('documento-acoes-extra')
    </nav>
    <main class="documento-papel">
        @hasSection('documento-timbre')
            @yield('documento-timbre')
        @else
            <x-documento.timbre :municipality="$municipality" :municipality-name="$nomeMunicipioDocumento ?? null" :brasao-snapshot="$brasaoDocumento ?? null" :school-name="$escolaDocumento?->name" :school-inep="$escolaDocumento?->inep_code" :perfil="$perfilDocumento" />
        @endif
        <header class="documento-identificacao">
            <h1>@yield('title', 'Documento')</h1>
            @if (! empty($identificacaoDocumento))
                <dl class="documento-filtros">
                    @foreach ($identificacaoDocumento as $label => $value)
                        @if ($value !== null && $value !== '')
                            <div><dt>{{ $label }}:</dt><dd>{{ $value }}</dd></div>
                        @endif
                    @endforeach
                </dl>
            @endif
            <p class="documento-emissao">Emitido em {{ $emissaoDocumento }} (horário de Brasília) · Emitido por: {{ $emissorDocumento ?? auth()->user()?->name ?? 'Não identificado' }}</p>
        </header>
        <div class="documento-conteudo">
            @yield('content')
        </div>
        @hasSection('documento-rodape')
            @yield('documento-rodape')
        @else
            <x-documento.rodape :municipality="$municipality" :school="$escolaDocumento" :perfil="$perfilDocumento" :aviso="false" :sempre="true" />
        @endif
    </main>
    @hasSection('documento-controles')
        <div class="documento-controles so-tela">
            <x-retomada-formulario />
            @yield('documento-controles')
        </div>
    @endif
</body>
</html>
