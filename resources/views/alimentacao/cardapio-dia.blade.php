<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cardápio versionado - {{ $weekly ? 'semana' : 'dia' }}</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
    @include('components.documento.estilos-avulso')
    @if (! $print) @include('navigation.assets') @endif
</head>
<body class="documento-avulso cozinha-operacional pagina-alimentacao pagina-cardapio cardapio-versionado-dia">
<main class="cozinha-pagina">
    @if (! $print) @include('navigation.compact') @endif
    <div @class(['so-impressao' => ! $print])>
        <x-documento.timbre :municipality="$municipality" :school-name="$school?->name" :school-inep="$school?->inep_code" />
    </div>
    <header>@if (! $print)<p class="so-tela">{{ $municipality->legal_name }} | {{ $school?->name ?? 'Rede municipal' }}</p>@endif<h1>Cardápio versionado {{ $weekly ? 'da semana' : 'do dia' }}</h1><p>{{ $categories[$category] }} | Ano letivo {{ $year?->year ?? 'não selecionado' }}</p>
    <p>Planejamento e confirmação da versão servida são distintos. Sem confirmação não significa ausência de refeição. Nenhuma informação individual de estudante integra este cardápio.</p></header>
    @include('alimentacao.cardapio-mensagens')
    <section class="folha cardapio-controles"><div class="folha-corpo">
            <form class="cardapio-form" method="GET" action="{{ route($route, $params) }}">
                <label>Ano letivo <select class="entrada" name="ano" required>@foreach ($years as $option)<option value="{{ $option->year }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach</select></label>
                <label>Data <input class="entrada" type="date" name="data" value="{{ $day }}" required></label>
                <label>Etapa/modalidade <select class="entrada" name="categoria">@foreach ($categories as $code => $label)<option value="{{ $code }}" @selected($code === $category)>{{ $label }}</option>@endforeach</select></label>
                <label class="cardapio-check"><input type="checkbox" name="semana" value="1" @checked($weekly)> Consultar semana</label>
                <div class="cozinha-acoes"><button type="submit">Consultar</button></div>
            </form>
            <div class="cozinha-acoes">
                @if ($year)<a href="{{ route($route, [...$params, 'ano' => $year->year, 'data' => $day, 'categoria' => $category, 'imprimir' => 1]) }}">Versão A4 para o mural</a>@endif
                @if ($canExecution && $year)<a href="{{ route('school.meals.execution.index', [...$params, 'ano' => $year->year, 'data' => $day, 'categoria' => $category]) }}">Execução das refeições</a>@endif
                @if ($rt)<a href="{{ route('meals.versioned.index', ['municipio' => $municipality->slug]) }}">Cardápio central</a>
                @elseif ($school && app(\App\AlimentacaoEscolar\CozinhaAccess::class)->mayRead(auth()->user(), $municipality, $school->id))<a href="{{ route('school.meals.operational', $params) }}">Área da cozinha</a>
                @elseif ($school)<a href="{{ route('school.meals.menu', $params) }}">Cardápio legado</a>
                @elseif (Gate::allows('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality]))<a href="{{ route('meals.menu', $params) }}">Cardápio legado</a>
                @else<a href="{{ route('meals.nutritionist.index', $params) }}">Área da nutricionista</a>@endif
                <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit">Sair</button></form>
            </div>
    </div></section>
    @include('alimentacao.cardapio-dia-dados')
</main>
</body>
</html>
