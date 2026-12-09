<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cobertura diária de apoio PAE/AVE - A4</title>
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    @include('components.documento.estilos-avulso')
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="documento-avulso apoio-impressao">
    <main>
        <nav class="apoio-imprimir-acoes">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <a href="{{ route('school.support.daily', ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $day, 'page' => $currentPage]) }}">Voltar à cobertura</a>
            <p>Selecione A4, paisagem, escala 100% e desative os cabeçalhos e rodapés do navegador.</p>
        </nav>
        <x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" />
        <header>
            <h1>Cobertura diária de apoio PAE/AVE</h1>
            <p>Data de referência: {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Página {{ $currentPage }} de {{ $lastPage }}. {{ $total }} vínculo(s) no recorte.</p>
            <p>Uso institucional restrito. Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}. Somente necessidade registrada; não comprova atendimento ou presença.</p>
        </header>
        @include('educacao-especial.apoio-aviso')
        <table class="apoio-tabela">
            <thead><tr><th scope="col">Estudante / ano</th><th scope="col">Função</th><th scope="col">Titular</th><th scope="col">Ausência do titular</th><th scope="col">Substituto</th><th scope="col">Situação</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    @forelse ($row['functions'] as $function)
                        <tr><td>{{ $row['student'] }} / {{ $row['year'] }}</td><td>{{ $function['label'] }}</td><td>{{ $function['holder'] ?? 'Sem profissional atribuído' }}</td><td>{{ ! $function['assigned'] ? 'Não aplicável - sem atribuição' : ($function['absent'] ? 'Registrada' : 'Não registrada') }}</td><td>{{ $function['replacement'] ?? 'Sem substituição registrada' }}@if ($function['replacementAbsent']) (ausência registrada)@endif</td><td>{{ $function['pending'] ? 'Pendência: ' : '' }}{{ $function['state'] }}</td></tr>
                    @empty
                        <tr><td>{{ $row['student'] }} / {{ $row['year'] }}</td><td colspan="5">Vínculo fora do recorte na conferência. Refaça a consulta.</td></tr>
                    @endforelse
                @empty
                    <tr><td colspan="6">Nenhum vínculo com necessidade registrada nesta página e dia.</td></tr>
                @endforelse
            </tbody>
        </table>
    </main>
</body>
</html>
