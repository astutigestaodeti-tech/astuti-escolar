<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} - versão vigente</title>
    <link rel="stylesheet" href="{{ asset('css/plano-pedagogico.css') }}?v={{ filemtime(public_path('css/plano-pedagogico.css')) }}">
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="pei-impressao">
    <main>
        <nav class="pei-imprimir-acoes" aria-label="Opções de impressão">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <a href="{{ route('school.students.plans.show', $params) }}">Voltar ao planejamento</a>
            <p>Selecione A4, retrato, escala 100% e desative cabeçalhos e rodapés do navegador.</p>
        </nav>
        <header>
            <p>{{ $municipality->legal_name }} | {{ $school->name }}</p>
            <h1>{{ $title }}</h1>
            <p><strong>Estudante:</strong> {{ $student->full_name }} | Ano letivo {{ $year }}</p>
            <p>Versão vigente na emissão. Documento pedagógico de uso institucional restrito.</p>
            <p>Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}.</p>
        </header>
        @include('educacao-especial.plano-aviso')
        @include('educacao-especial.plano-dados', ['versao' => $vigente])
    </main>
</body>
</html>
