<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Agenda diária do AEE - A4</title>
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    @include('components.documento.estilos-avulso')
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="documento-avulso apoio-impressao">
    <main>
        <nav class="apoio-imprimir-acoes">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <a href="{{ route('school.aee.daily', ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $day, 'page' => $currentPage]) }}">Voltar à agenda</a>
            <p>Selecione A4, paisagem, escala 100% e desative cabeçalhos e rodapés do navegador.</p>
        </nav>
        <x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" />
        <header>
            <h1>Agenda diária do AEE</h1>
            <p>Data: {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Página {{ $currentPage }} de {{ $lastPage }}. {{ $total }} vínculo(s) selecionado(s).</p>
            <p>Uso institucional restrito. Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}. Agenda não comprova atendimento realizado.</p>
        </header>
        @include('educacao-especial.aee-aviso')
        <table class="apoio-tabela">
            <thead><tr><th scope="col">Estudante / ano</th><th scope="col">Horário</th><th scope="col">Espaço</th><th scope="col">Professor AEE</th><th scope="col">Resultado</th><th scope="col">Presença / cancelamento</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    @foreach ($row['sessions'] as $session)
                        <tr><td>{{ $row['student'] }} / {{ $row['year'] }}</td><td>{{ $session['time'] }}</td><td>{{ $session['space'] }}</td><td>{{ $session['teacher'] }}</td><td>{{ $session['state'] }}</td><td>{{ $session['presence'] ?? $session['reason'] ?? 'Não registrado' }}</td></tr>
                    @endforeach
                @empty
                    <tr><td colspan="6">Nenhuma oferta aplicável nesta página e dia.</td></tr>
                @endforelse
            </tbody>
        </table>
    </main>
</body>
</html>
