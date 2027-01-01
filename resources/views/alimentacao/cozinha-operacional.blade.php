<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Orientações alimentares do dia</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <script src="{{ asset('js/cozinha-operacional.js') }}?v={{ filemtime(public_path('js/cozinha-operacional.js')) }}" defer></script>
    @include('navigation.assets')
</head>
<body class="cozinha-operacional cozinha-consulta">
<main class="cozinha-pagina" data-cozinha-expira="{{ $seconds }}">
    @include('navigation.compact')
    <nav class="cozinha-acoes" aria-label="Ações da consulta">
        <a href="{{ $url }}">Atualizar consulta</a>
        <a href="{{ route('school.meals.versioned.index', ['municipio' => request()->route('municipio'), 'escola' => request()->route('escola')]) }}">Cardápio do dia</a>
        <a href="{{ $url }}?imprimir=1">Impressão A4 do dia</a>
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit">Sair</button>
        </form>
    </nav>
    <p class="cozinha-expirada" data-cozinha-aviso hidden>Confirmação de segurança expirada. Atualize a consulta e confirme o segundo fator.</p>
    <p class="cozinha-so-impressao">Abra a opção de impressão A4 do dia para gerar uma consulta auditada.</p>
    <noscript><p>Ative JavaScript para consultar com bloqueio de exposição após o prazo de segurança.</p></noscript>
    <div data-cozinha-dados hidden>
        <header>
            <h1>Orientações alimentares do dia</h1>
            <p><strong>{{ $consulta['escola'] }}</strong></p>
            <p>Consulta emitida em {{ $consulta['emitido'] }}. Uso restrito à equipe autorizada.</p>
        </header>
        @include('alimentacao.cozinha-operacional-data')
    </div>
</main>
</body>
</html>
