@extends('layouts.municipal')

@section('title')@yield('titulo')@endsection
@section('body-class', 'pagina-alimentacao cardapio-versionado-dia execucao-refeicoes')

@push('head')
    <meta name="referrer" content="no-referrer">
    <link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/execucao-refeicoes.css') }}?v={{ filemtime(public_path('css/execucao-refeicoes.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $school?->name ?? 'Rede municipal' }}</span>
            <h1>@yield('titulo')</h1>
            <p>{{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }} | Ano letivo {{ $year?->year ?? 'não selecionado' }}</p>
        </div>
        <div class="acoes-titulo">
            @if ($school)
                @if ($year)<a class="botao secundario" href="{{ route($route, [...$params, 'ano' => $year->year, 'data' => $day, 'categoria' => $category, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir o dia (A4)</a>@endif
                <a class="botao secundario" href="{{ route('school.meals.versioned.index', [...$params, 'ano' => $year?->year, 'data' => $day, 'categoria' => $category]) }}"><x-icon name="prato" :size="16" /> Cardápio da semana</a>
            @else
                <a class="botao secundario" href="{{ route('meals.nutritionist.index', $params) }}"><x-icon name="prato" :size="16" /> Área da nutricionista</a>
            @endif
        </div>
    </div>

    @if (session('status'))<p class="status-sucesso execucao-controles" role="status">{{ session('status') }}</p>@endif
    @if ($errors->has('execucao_refeicoes'))<p class="erro execucao-controles" role="alert">{{ $errors->first('execucao_refeicoes') }}</p>@endif

    <form class="barra-filtros folha execucao-controles" method="GET" action="{{ route($route, $params) }}" aria-label="Escolher o registro">
        <div class="barra-filtros-campo">
            <label class="rotulo" for="execucao-ano">Ano letivo</label>
            <select class="entrada" id="execucao-ano" name="ano" required>@foreach ($years as $option)<option value="{{ $option->year }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach</select>
        </div>
        <div class="barra-filtros-campo">
            <label class="rotulo" for="execucao-data">Data</label>
            <input class="entrada" id="execucao-data" type="date" name="data" value="{{ $day }}" required>
        </div>
        @if ($school)
            <div class="barra-filtros-campo largo">
                <label class="rotulo" for="execucao-categoria">Etapa ou modalidade</label>
                <select class="entrada" id="execucao-categoria" name="categoria">@foreach ($categories as $code => $label)<option value="{{ $code }}" @selected($code === $category)>{{ $label }}</option>@endforeach</select>
            </div>
        @else
            <div class="barra-filtros-campo largo">
                <label class="rotulo" for="execucao-escola">Escola</label>
                <select class="entrada" id="execucao-escola" name="escola"><option value="">Todas as escolas que você acompanha</option>@foreach ($network['escolas'] as $option)<option value="{{ $option->id }}" @selected($selected === $option->id)>{{ $option->name }}</option>@endforeach</select>
            </div>
        @endif
        <button class="botao" type="submit" @disabled($year === null)><x-icon name="busca" :size="16" /> Consultar</button>
    </form>

    @yield('registro')
@endsection
