<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('titulo')</title>
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/execucao-refeicoes.css') }}?v={{ filemtime(public_path('css/execucao-refeicoes.css')) }}">
    @include('components.documento.estilos-avulso')
    @if (! $print) @include('navigation.assets') @endif
    @if ($print)<script src="{{ asset('js/cardapio-impressao.js') }}" defer></script>@endif
</head>
<body class="documento-avulso cozinha-operacional cardapio-versionado-dia execucao-refeicoes">
<main class="cozinha-pagina">
    @if (! $print) @include('navigation.compact') @endif
    <div @class(['so-impressao' => ! $print])>
        <x-documento.timbre :municipality="$municipality" :school-name="$school?->name" :school-inep="$school?->inep_code" />
    </div>
    <header>@if (! $print)<p class="so-tela">{{ $municipality->legal_name }} | {{ $school?->name ?? 'Rede municipal' }}</p>@endif<h1>@yield('titulo')</h1><p>{{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }} | Ano letivo {{ $year?->year ?? 'não selecionado' }}</p></header>
    @if (session('status'))<p class="status-sucesso execucao-controles" role="status">{{ session('status') }}</p>@endif
    @if ($errors->has('execucao_refeicoes'))<p class="erro execucao-controles" role="alert">{{ $errors->first('execucao_refeicoes') }}</p>@endif
    <section class="folha execucao-controles"><div class="folha-corpo">
        @if ($print)
            <p>Prévia A4 do registro do dia. Uso interno.</p>
            <div class="cozinha-acoes"><button type="button" data-cardapio-imprimir>Imprimir / Salvar em PDF</button><a href="{{ route($route, [...$params, 'ano' => $year?->year, 'data' => $day, 'categoria' => $category]) }}">Voltar à consulta</a></div>
        @else
            <form class="cardapio-form" method="GET" action="{{ route($route, $params) }}">
                <label>Ano letivo <select class="entrada" name="ano" required>@foreach ($years as $option)<option value="{{ $option->year }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach</select></label>
                <label>Data <input class="entrada" type="date" name="data" value="{{ $day }}" required></label>
                @if ($school)
                    <label>Etapa/modalidade <select class="entrada" name="categoria">@foreach ($categories as $code => $label)<option value="{{ $code }}" @selected($code === $category)>{{ $label }}</option>@endforeach</select></label>
                @else
                    <label>Escola <select class="entrada" name="escola"><option value="">Todas as unidades autorizadas</option>@foreach ($network['escolas'] as $option)<option value="{{ $option->id }}" @selected($selected === $option->id)>{{ $option->name }}</option>@endforeach</select></label>
                @endif
                <div class="cozinha-acoes"><button type="submit" @disabled($year === null)>Consultar</button></div>
            </form>
            <div class="cozinha-acoes">
                @if ($school)
                    @if ($year)<a href="{{ route($route, [...$params, 'ano' => $year->year, 'data' => $day, 'categoria' => $category, 'imprimir' => 1]) }}">Impressão A4 do dia</a>@endif
                    <a href="{{ route('school.meals.versioned.index', [...$params, 'ano' => $year?->year, 'data' => $day, 'categoria' => $category]) }}">Cardápio versionado</a>
                @else
                    <a href="{{ route('meals.nutritionist.index', $params) }}">Área da nutricionista</a>
                @endif
                <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Sair</button></form>
            </div>
        @endif
    </div></section>
    @yield('registro')
</main>
</body>
</html>
