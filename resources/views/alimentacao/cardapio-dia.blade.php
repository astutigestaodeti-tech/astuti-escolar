<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cardápio versionado - {{ $weekly ? 'semana' : 'dia' }}</title>
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
    @include('components.documento.estilos-avulso')
    @if (! $print) @include('navigation.assets') @endif
    @if ($print)<script src="{{ asset('js/cardapio-impressao.js') }}" defer></script>@endif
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
        @if ($print)
            <p>Prévia A4 paisagem. Utilize o botão de impressão do cardápio para o mural.</p>
            <div class="cozinha-acoes"><button type="button" data-cardapio-imprimir>Imprimir / Salvar em PDF</button><a href="{{ route($route, [...$params, 'ano' => $year?->year, 'data' => $day, 'categoria' => $category, 'semana' => 1]) }}">Voltar à consulta</a></div>
        @else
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
        @endif
    </div></section>
    @forelse ($rows as $row)
        <section class="folha cardapio-etapa"><div class="folha-corpo">
            <h2>{{ \Illuminate\Support\Carbon::parse($row['dia'])->format('d/m/Y') }}</h2>
            @forelse ($row['refeicoes'] as $meal)
                <article class="cardapio-row">
                    <h3>{{ $meals[$meal['meal_code']] }}</h3>
                    <p><strong>Previsto:</strong></p><ul>@foreach ($meal['previsto'] as $item)<li>{{ $item['name'] }} (ficha v{{ $item['revision'] }}) @if ($item['exception_id']) - substituição local @endif</li>@endforeach</ul>
                    @if ($school)
                        @if ($meal['servido'] === null)<p>Versão servida não confirmada.</p>
                        @else<p><strong>Versão servida confirmada:</strong></p><ul>@foreach ($meal['servido'] as $item)<li>{{ $item['name'] }} (ficha v{{ $item['revision'] }}) @if ($item['exception_id']) - substituição local @endif</li>@endforeach</ul>@endif
                    @else<p>Consulta central: execução por escola não apresentada.</p>@endif
                    @if ($canException && $meal['servido'] === null && $row['dia'] >= $today)
                        <form method="POST" action="{{ route('school.meals.versioned.exception', $params) }}" class="cardapio-form cardapio-controles">
                            @csrf<input type="hidden" name="versao" value="{{ $row['menu_version_id'] }}"><input type="hidden" name="dia" value="{{ $row['dia'] }}"><input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                            <h4>Registrar exceção local</h4>
                            <label>Preparação a substituir <select class="entrada" name="posicao" required><option value="">Selecione</option>@foreach ($meal['previsto'] as $item)@if ($item['exception_id'] === null)<option value="{{ $item['position'] }}">{{ $item['name'] }}</option>@endif @endforeach</select></label>
                            <label>Preparação substituta <select class="entrada" name="ficha" required><option value="">Selecione</option>@foreach ($recipes as $recipe)<option value="{{ $recipe->id }}">{{ $recipe->name }} - v{{ $recipe->revision }}</option>@endforeach</select></label>
                            <label>Motivo <select class="entrada" name="motivo" required><option value="">Selecione</option>@foreach ($reasons as $code => $reason)<option value="{{ $code }}">{{ $reason }}</option>@endforeach</select></label>
                            <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a substituição local por ficha previamente validada pela RT.</label>
                            <div class="cozinha-acoes"><button type="submit">Registrar exceção local</button></div>
                        </form>
                    @endif
                    @if ($canConfirm && $meal['servido'] === null && $row['dia'] <= $today)
                        <form method="POST" action="{{ route('school.meals.versioned.confirm', $params) }}" class="cardapio-form cardapio-controles">
                            @csrf<input type="hidden" name="versao" value="{{ $row['menu_version_id'] }}"><input type="hidden" name="dia" value="{{ $row['dia'] }}"><input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                            @foreach ($meal['previsto'] as $item)<input type="hidden" name="fichas[]" value="{{ $item['recipe_id'] }}">@endforeach
                            <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo que as preparações previstas acima foram efetivamente servidas, sem inferir quantidade.</label>
                            <div class="cozinha-acoes"><button type="submit">Confirmar versão servida</button></div>
                        </form>
                    @endif
                </article>
            @empty<p>Nenhuma oferta publicada registrada nesta categoria e data.</p>@endforelse
        </div></section>
    @empty<section class="folha"><div class="folha-corpo"><p>Nenhum ano letivo disponível.</p></div></section>@endforelse
</main>
</body>
</html>
