<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rubrica versão {{ $version->version }} - impressão A4</title>
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="equidade-impressao">
    <main class="equidade-indicadores-protegidos">
        <div class="equidade-imprimir-acoes">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <p>Selecione A4, paisagem e escala de 100%. Desative os cabeçalhos e rodapés do navegador.</p>
            <a href="{{ route('literacy.rubrics.show', ['municipio' => $municipality->slug, 'versao' => $version->id]) }}">Voltar à rubrica</a>
        </div>
        <header>
            <p>{{ $municipality->legal_name }}</p>
            <h1>Rubrica versão {{ $version->version }}</h1>
            <p>Publicada - somente consulta</p>
            <p><strong>{{ $rotulo }}</strong></p>
            <p>O código 0 significa Não observado. Os códigos não são notas nem uma escala de desempenho.</p>
            <p>Consulta institucional restrita, emitida em {{ now()->format('d/m/Y H:i') }}.</p>
        </header>
        @include('alfabetizacao.rubrica-niveis')
    </main>
</body>
</html>
