<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Pareceres da turma {{ $class->name }}</title>
    @include('components.documento.estilos-avulso')
    <link rel="stylesheet" href="{{ asset('css/pareceres-turma.css') }}?v={{ filemtime(public_path('css/pareceres-turma.css')) }}">
</head>
<body class="documento-avulso pareceres-turma-impressao">
    <div class="pareceres-voltar"><a href="{{ route('school.classes.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id, 'periodo' => $period?->id]) }}">Voltar aos pareceres</a> · Use a impressão do navegador.</div>
    @forelse ($rows as $row)
        <article class="parecer-pagina">
            <x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" />
            <h1>Parecer descritivo</h1>
            <p><strong>Aluno:</strong> {{ $row['entry']->student->full_name }}</p>
            <p><strong>Turma:</strong> {{ $class->name }} · Ano letivo {{ $year->year }} · {{ $period->number }}º {{ $period->kind }}</p>
            <p>Versão {{ $row['latest']->revision }} · {{ $row['latest']->created_at->format('d/m/Y H:i') }} · {{ $row['latest']->reviewed_at ? 'Revisado pela coordenação' : 'Revisão opcional pendente' }}</p>
            <div class="parecer-corpo">{{ $row['latest']->opinion }}</div>
        </article>
    @empty
        <p>Nenhum parecer vigente para impressão neste período.</p>
    @endforelse
</body>
</html>
