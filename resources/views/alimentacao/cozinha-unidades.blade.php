<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Unidades da cozinha escolar</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    @include('navigation.assets')
</head>
<body class="cozinha-operacional">
<main class="cozinha-pagina">
    @include('navigation.compact')
    <h1>Unidades da cozinha escolar</h1>
    <section class="folha"><div class="folha-corpo">
        <p>Escolha a unidade em que vai trabalhar.</p>
        <ul>
            @forelse ($schools as $school)
                <li><a href="{{ route('school.meals.operational', ['municipio' => $municipio, 'escola' => $school->id]) }}">{{ $school->name }}</a> | <a href="{{ route('school.meals.versioned.index', ['municipio' => $municipio, 'escola' => $school->id]) }}">Cardápio do dia</a> | <a href="{{ route('school.meals.execution.index', ['municipio' => $municipio, 'escola' => $school->id]) }}">Execução das refeições</a></li>
            @empty
                <li>Nenhuma unidade ativa disponível.</li>
            @endforelse
        </ul>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">Sair</button>
        </form>
    </div></section>
</main>
</body>
</html>
