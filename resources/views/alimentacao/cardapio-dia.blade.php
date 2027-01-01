@extends('layouts.municipal')

@section('title', $weekly ? 'Cardápio da semana' : 'Cardápio do dia')
@section('body-class', 'pagina-alimentacao pagina-cardapio cardapio-versionado-dia')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $school?->name ?? 'Rede municipal' }}</span>
            <h1>{{ $weekly ? 'Cardápio da semana' : 'Cardápio do dia' }}</h1>
            <p>{{ $categories[$category] }} | Ano letivo {{ $year?->year ?? 'não selecionado' }}</p>
        </div>
        <div class="acoes-titulo">
            @if ($year)
                <a class="botao secundario" href="{{ route($route, [...$params, 'ano' => $year->year, 'data' => $day, 'categoria' => $category, 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir para o mural (A4)</a>
            @endif
            @if ($canExecution && $year)
                <a class="botao secundario" href="{{ route('school.meals.execution.index', [...$params, 'ano' => $year->year, 'data' => $day, 'categoria' => $category]) }}"><x-icon name="conferir" :size="16" /> Execução das refeições</a>
            @endif
            @if ($rt)
                <a class="botao secundario" href="{{ route('meals.versioned.index', ['municipio' => $municipality->slug]) }}"><x-icon name="prato" :size="16" /> Cardápio central</a>
            @elseif ($school && app(\App\AlimentacaoEscolar\CozinhaAccess::class)->mayRead(auth()->user(), $municipality, $school->id))
                <a class="botao secundario" href="{{ route('school.meals.operational', $params) }}"><x-icon name="prato" :size="16" /> Área da cozinha</a>
            @elseif ($school)
                <a class="botao secundario" href="{{ route('school.meals.menu', $params) }}"><x-icon name="prato" :size="16" /> Cardápio simplificado</a>
            @elseif (Gate::allows('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality]))
                <a class="botao secundario" href="{{ route('meals.menu', $params) }}"><x-icon name="prato" :size="16" /> Cardápio simplificado</a>
            @else
                <a class="botao secundario" href="{{ route('meals.nutritionist.index', $params) }}"><x-icon name="prato" :size="16" /> Área da nutricionista</a>
            @endif
        </div>
    </div>

    @include('alimentacao.cardapio-mensagens')

    <form class="barra-filtros folha" method="GET" action="{{ route($route, $params) }}" aria-label="Escolher o cardápio">
        <div class="barra-filtros-campo">
            <label class="rotulo" for="cardapio-ano">Ano letivo</label>
            <select class="entrada" id="cardapio-ano" name="ano" required>@foreach ($years as $option)<option value="{{ $option->year }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach</select>
        </div>
        <div class="barra-filtros-campo">
            <label class="rotulo" for="cardapio-data">Data</label>
            <input class="entrada" id="cardapio-data" type="date" name="data" value="{{ $day }}" required>
        </div>
        <div class="barra-filtros-campo largo">
            <label class="rotulo" for="cardapio-categoria">Etapa ou modalidade</label>
            <select class="entrada" id="cardapio-categoria" name="categoria">@foreach ($categories as $code => $label)<option value="{{ $code }}" @selected($code === $category)>{{ $label }}</option>@endforeach</select>
        </div>
        <label class="barra-filtros-opcao"><input type="checkbox" name="semana" value="1" @checked($weekly)> Ver a semana inteira</label>
        <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
    </form>

    <p class="cardapio-explicacao">O cardápio mostra o que a nutricionista planejou e, depois que a cozinha confirma, o que foi servido. Quando ainda não há confirmação, isso não quer dizer que a refeição faltou. O cardápio não traz nenhum dado de aluno.</p>

    @include('alimentacao.cardapio-dia-dados')
@endsection
