<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Conferência do Presença - impressão A4</title>
    <link rel="stylesheet" href="{{ asset('css/presenca-conferencia.css') }}?v={{ filemtime(public_path('css/presenca-conferencia.css')) }}">
    <script src="{{ asset('js/presenca-conferencia-print.js') }}" defer></script>
</head>
<body class="presenca-conferencia-impressao">
    <main>
        <div class="presenca-conferencia-imprimir">
            <a href="{{ route('presence.conference', $parametros) }}">Voltar à conferência</a>
            <button type="button" data-action="print-presenca-conferencia">Imprimir</button>
            <p>Selecione A4, retrato e escala de 100%. Desative os cabeçalhos e rodapés do navegador.</p>
        </div>
        <header>
            <p>{{ $municipality->legal_name }}</p>
            <h1>Conferência do Presença</h1>
            <p>Escola: {{ $tituloEscopo }}</p>
            <p>Exercício: {{ $ano ?? 'Sem ano letivo' }} · Período: P{{ $periodo }}</p>
        </header>
        <h2>Frequência mensal para conferência</h2>
        @include('presence.conference-data')
        <footer>Emissão: {{ $emissao }}. Uso institucional restrito.</footer>
    </main>
</body>
</html>
