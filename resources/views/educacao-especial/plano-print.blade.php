<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} - {{ $impressaoAgendada ? 'versão agendada' : 'versão vigente' }}</title>
    <link rel="stylesheet" href="{{ asset('css/plano-pedagogico.css') }}?v={{ filemtime(public_path('css/plano-pedagogico.css')) }}">
    @include('components.documento.estilos-avulso')
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="documento-avulso pei-impressao">
    <main>
        <nav class="pei-imprimir-acoes" aria-label="Opções de impressão">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <a href="{{ route('school.students.plans.show', $params) }}">Voltar ao planejamento</a>
            <p>Selecione A4, retrato, escala 100% e desative cabeçalhos e rodapés do navegador.</p>
        </nav>
        <x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" />
        <header>
            <h1>{{ $title }}</h1>
            <p><strong>Estudante:</strong> {{ $student->full_name }} | Ano letivo {{ $year }}</p>
            <p>@if ($impressaoAgendada) Vigência a partir de {{ \Illuminate\Support\Carbon::parse($versaoImpressa['valid_from'])->format('d/m/Y') }}. Ainda não está vigente. @else Versão vigente na emissão. @endif Documento pedagógico de uso institucional restrito.</p>
            <p>Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}.</p>
        </header>
        @include('educacao-especial.plano-aviso')
        @include('educacao-especial.plano-dados', ['versao' => $versaoImpressa])
    </main>
</body>
</html>
