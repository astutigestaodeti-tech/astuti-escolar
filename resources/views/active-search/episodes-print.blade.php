<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Lista de episódios de busca ativa - A4</title>
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/episodios-busca-ativa.css') }}?v={{ filemtime(public_path('css/episodios-busca-ativa.css')) }}">
    @include('components.documento.estilos-avulso')
    <script src="{{ asset('js/equidade-indicadores-print.js') }}" defer></script>
</head>
<body class="documento-avulso apoio-impressao">
    <main>
        <nav class="apoio-imprimir-acoes">
            <button type="button" data-action="print-equidade-indicadores">Imprimir / salvar PDF A4</button>
            <a href="{{ route('school.active-search.episodes.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year?->year, 'page' => $currentPage]) }}">Voltar à lista</a>
            <p>Selecione A4, paisagem, escala 100% e desative cabeçalhos e rodapés do navegador.</p>
        </nav>
        <x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" />
        <header>
            <h1>Lista de episódios de busca ativa em andamento</h1>
            <p>Ano letivo: {{ $year?->year ?? 'Não selecionado' }}. Página {{ $currentPage }} de {{ $lastPage }}. {{ $total }} episódio(s) selecionado(s).</p>
            <p>Uso institucional restrito. Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}. Ordem alfabética.</p>
        </header>
        @include('active-search.episodes-notice')
        <table class="apoio-tabela">
            <thead><tr><th scope="col">Estudante</th><th scope="col">Situação</th><th scope="col">Responsável</th><th scope="col">Próxima ação</th><th scope="col">Prazo interno</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr><td>{{ $row['student'] }}</td><td>{{ $row['state'] }}@if ($row['transferred']) | Transferência sem resolução automática @endif</td><td>{{ $row['responsible'] }}</td><td>{{ $row['action'] }}</td><td>{{ \Illuminate\Support\Carbon::parse($row['due'])->format('d/m/Y') }} @if ($row['overdue'])<strong class="episodio-prazo-vencido">Prazo vencido</strong>@endif</td></tr>
                @empty
                    <tr><td colspan="5">Nenhum episódio em andamento nesta página e ano letivo.</td></tr>
                @endforelse
            </tbody>
        </table>
    </main>
</body>
</html>
