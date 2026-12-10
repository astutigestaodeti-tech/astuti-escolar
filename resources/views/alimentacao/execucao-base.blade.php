@extends($print ? 'layouts.documento' : 'alimentacao.execucao-base-consulta')

@if ($print)
    @section('title')@yield('titulo')@endsection

    @push('head')
        <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
        <link rel="stylesheet" href="{{ asset('css/execucao-refeicoes.css') }}?v={{ filemtime(public_path('css/execucao-refeicoes.css')) }}">
    @endpush

    @php
        $voltarDocumento = route($route, [...$params, 'ano' => $year?->year, 'data' => $day, 'categoria' => $category]);
        $identificacaoDocumento = ['Ano letivo' => $year?->year, 'Data' => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y'), 'Etapa/modalidade' => $categories[$category]];
    @endphp

    @section('content')
        <p>Prévia A4 do registro do dia. Uso interno.</p>
        @yield('registro')
    @endsection
@endif
