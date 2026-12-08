<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Indicadores protegidos de educação especial - impressão A4</title>
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="equidade-impressao">
    <main class="equidade-indicadores-protegidos">
        <div class="equidade-imprimir-acoes">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <p>Selecione A4, paisagem e escala de 100%. Desative os cabeçalhos e rodapés do navegador.</p>
            <a href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte']]) }}">Voltar aos indicadores</a>
        </div>
        <header>
            <p>{{ $municipality->legal_name }}</p>
            <h1>Indicadores protegidos de educação especial</h1>
            <p>Consulta institucional restrita, emitida em {{ now()->format('d/m/Y H:i') }}.</p>
        </header>
        @include('educacao-especial.indicadores-data')
    </main>
</body>
</html>
