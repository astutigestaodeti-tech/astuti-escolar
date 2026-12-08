<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Jornada comprovada - impressão A4</title>
    <link rel="stylesheet" href="{{ asset('css/tempo-integral.css') }}?v={{ filemtime(public_path('css/tempo-integral.css')) }}">
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="integral-jornada-impressao">
    <main>
        <div class="integral-jornada-imprimir">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <p>Selecione A4, paisagem e escala de 100%. Desative cabeçalhos e rodapés do navegador.</p>
        </div>
        <header><p>{{ $municipality->legal_name }}</p><h1>Jornada comprovada</h1><p>Consulta institucional restrita, emitida em {{ now()->format('d/m/Y H:i') }}.</p></header>
        @include('integral.jornada-data')
        @include('integral.jornada-operacional')
    </main>
</body>
</html>
