@extends('layouts.municipal')
@section('title', 'Frequência consolidada')
@section('body-class', $print ? 'impressao-frequencia-consolidada' : 'pagina-frequencia-consolidada')
@if($print)
    @section('timbre-proprio', 'sim')
@endif
@push('head')
    <link rel="stylesheet" href="{{ asset('css/frequencia-consolidada.css') }}?v={{ filemtime(public_path('css/frequencia-consolidada.css')) }}">
    @if($print)<script type="module" src="{{ asset('js/lesson-report-print.js') }}"></script>@endif
@endpush
@php
    $pct = fn ($value) => $value === null ? 'Não informado' : number_format($value, 1, ',', '.').'%';
@endphp
@section('content')
    <div class="folha-titulo consolidado-acoes">
        <div><span class="contexto">Frequência escolar</span><h1>Frequência consolidada</h1><p>{{ $scopeName }} | Consulta somente de leitura</p></div>
        <div class="acoes-titulo">
            @if($print)
                <a class="botao secundario" href="{{ route($indexRoute, [...$params, ...$selection]) }}">Voltar à consulta</a>
                <button type="button" class="botao" data-action="print-lesson-report">Imprimir</button>
            @else
                @if($year && $from)<a class="botao" href="{{ route($indexRoute, [...$params, ...$selection, 'imprimir' => 1]) }}">Relatório A4 agregado</a>@endif
            @endif
        </div>
    </div>
    @unless($print)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Filtros</h2></div>
            <div class="folha-corpo">
                <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
                @if($years->isNotEmpty())
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="consolidado-form">
                        <label>Ano letivo <select class="entrada" name="ano" required>
                            @if ($year === null)
                                <option value="" selected>Selecione o ano</option>
                            @endif
                            @foreach ($years as $item)
                                <option value="{{ $item->id }}" @selected($year?->id === $item->id)>{{ $item->year }}</option>
                            @endforeach
                        </select></label>
                        <button class="botao secundario" type="submit">Selecionar ano</button>
                    </form>
                @endif
                @if ($year)
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="consolidado-form">
                        <input type="hidden" name="ano" value="{{ $year->id }}">
                        <label>Período <select name="periodo" class="entrada"><option value="mes" @selected($periodType === 'mes')>Mês</option>@if($periods->isNotEmpty())<option value="bimestre" @selected($periodType === 'bimestre')>Bimestre</option>@endif<option value="ano" @selected($periodType === 'ano')>Ano letivo</option></select></label>
                        <label>Mês (se mensal) <input class="entrada" name="mes" type="month" value="{{ $month?->format('Y-m') }}"></label>
                        @if($periods->isNotEmpty())<label>Bimestre (se bimestral) <select class="entrada" name="bimestre">@foreach($periods as $item)<option value="{{ $item->number }}" @selected($bimester?->id === $item->id)>{{ $item->number }}º ({{ $item->starts_on->format('d/m') }} a {{ $item->ends_on->format('d/m') }})</option>@endforeach</select></label>@endif
                        @unless($school)
                            <label>Escola <select class="entrada" name="escola_id"><option value="">Todas</option>@foreach($schools as $item)<option value="{{ $item->id }}" @selected($selectedSchool === $item->id)>{{ $item->name }}</option>@endforeach</select></label>
                        @endunless
                        @unless($class)
                            <label>Turma <select class="entrada" name="turma_id"><option value="">Todas</option>@foreach($classOptions as $item)<option value="{{ $item->id }}" @selected($selectedClass === $item->id)>{{ $schools->firstWhere('id', $item->school_id)?->name }} | {{ $item->name }}</option>@endforeach</select></label>
                        @endunless
                        <label>Etapa <select class="entrada" name="etapa"><option value="">Todas</option>@foreach($stages as $key => $label)<option value="{{ $key }}" @selected($stage === $key)>{{ $label }}</option>@endforeach</select></label>
                        <button class="botao" type="submit">Consultar</button>
                    </form>
                @else
                    <p>Nenhum ano letivo cadastrado.</p>
                @endif
            </div>
        </section>
    @endunless
    <article class="folha consolidado-papel">
        <div class="folha-cabecalho"><h2>Consolidação do período</h2></div>
        <div class="folha-corpo">
            @if($print)
                <x-documento.timbre :municipality="$municipality" :school-name="$school?->name" />
                <h2>Relatório de frequência consolidada</h2>
            @endif
            @if($from && $until)
                <p><strong>{{ $scopeName }}</strong> | Ano letivo {{ $year->year }} | {{ $periodLabel }}: {{ $from->format('d/m/Y') }} a {{ $until->format('d/m/Y') }}. Corte: {{ $cutoff->format('d/m/Y') }}.</p>
                <p>Etapa: {{ $stage === null ? 'Todas' : $stages[$stage] }}. Unidade da cobertura: dias-turma com chamada / dias-turma letivos esperados até o corte.</p>
                <p class="consolidado-resumo"><strong>Cobertura: {{ $totals['registered'] }}/{{ $totals['expected'] }} ({{ $pct($totals['coverage']) }})</strong> | <strong>Frequência registrada: {{ $totals['present'] }}/{{ $totals['marks'] }} ({{ $pct($totals['frequency']) }})</strong></p>
                <p>P: {{ $totals['present'] }} | F: {{ $totals['absent'] }} | J: {{ $totals['justified'] }} | Marcas: {{ $totals['marks'] }}</p>
                <p>Chamadas completas: {{ $totals['complete'] }} | Sem chamada: {{ $totals['missing'] }} | Incompletas: {{ $totals['incomplete'] }} | Revisão offline: {{ $totals['review'] }} | Hoje em curso: {{ $totals['today_pending'] }} | Fora do calendário: {{ $totals['outside_calendar'] }} | Vínculos incertos: {{ $totals['uncertain_links'] }}.</p>
                <p class="texto-ajuda">P = presença, F = falta, J = falta justificada (não é presença). Frequência = P/(P+F+J); os totais somam marcas, não médias de percentuais. Ausência de chamada e datas futuras não viram faltas. Marcas fora do calendário são exceções da conferência e não aumentam a cobertura. O percurso de origem não é somado novamente aos consolidados.</p>
            @else
                <p>Ano letivo sem calendário cadastrado.</p>
            @endif
        </div>
        @if($from && $until)
            <div class="rolagem consolidado-rolagem">
                <table class="tabela consolidado-tabela">
                    <thead><tr><th scope="col">{{ $byClass ? 'Turma' : 'Escola' }}</th><th scope="col">P</th><th scope="col">F</th><th scope="col">J</th><th scope="col">Marcas</th><th scope="col">Cobertura</th><th scope="col">Frequência registrada</th></tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr data-consolidado-row><th scope="row">
                                @if($print || $class){{ $row['name'] }}
                                @elseif($byClass)<a href="{{ route('school.classes.attendance-conference.consolidated', ['municipio' => $municipality->slug, 'escola' => $row['school_id'], 'turma' => $row['id'], ...\Illuminate\Support\Arr::except($selection, ['escola_id', 'turma_id'])]) }}">{{ $row['name'] }}</a>
                                @else<a href="{{ route('school.attendance-conference.consolidated', ['municipio' => $municipality->slug, 'escola' => $row['id'], ...\Illuminate\Support\Arr::except($selection, ['escola_id', 'turma_id'])]) }}">{{ $row['name'] }}</a>@endif
                            </th><td>{{ $row['totals']['present'] }}</td><td>{{ $row['totals']['absent'] }}</td><td>{{ $row['totals']['justified'] }}</td><td>{{ $row['totals']['marks'] }}</td><td>{{ $row['totals']['registered'] }}/{{ $row['totals']['expected'] }} ({{ $pct($row['totals']['coverage']) }})</td><td>{{ $row['totals']['present'] }}/{{ $row['totals']['marks'] }} ({{ $pct($row['totals']['frequency']) }})</td></tr>
                        @empty
                            <tr><td colspan="7">Nenhuma turma ou escola no recorte.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
        @if($days !== [])
            <div class="folha-corpo"><h3>Conferência diária da turma (agregada)</h3><p>As datas futuras e não letivas são identificadas; dias sem chamada mantêm marcas em branco, sem presumir faltas.</p></div>
            <div class="rolagem consolidado-rolagem"><table class="tabela consolidado-tabela consolidado-dias">
                <thead><tr><th scope="col">Data</th><th scope="col">Estado</th><th scope="col">Marcas / alunos</th><th scope="col">P</th><th scope="col">F</th><th scope="col">J</th></tr></thead>
                <tbody>@foreach($days as $day)
                    <tr data-consolidado-dia="{{ $day['date'] }}"><th scope="row">{{ \Illuminate\Support\Carbon::parse($day['date'])->format('d/m/Y') }}</th><td>{{ \App\Attendance\DailyAttendanceReconciliation::STATES[$day['state']] }} @if($day['incomplete'] && $day['state'] === 'expected')(incompleta, dia em curso)@endif</td><td>{{ $day['marked'] }}/{{ $day['roster'] }}</td><td>{{ $day['marked'] > 0 ? $day['present'] : '-' }}</td><td>{{ $day['marked'] > 0 ? $day['absent'] : '-' }}</td><td>{{ $day['marked'] > 0 ? $day['justified'] : '-' }}</td></tr>
                @endforeach</tbody>
            </table></div>
        @endif
        @if($print)
            <div class="folha-corpo"><p>Consulta agregada, sem identificação individual.</p><x-documento.rodape :municipality="$municipality" :school="$school" /></div>
        @endif
    </article>
    @if($detail !== null)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Detalhe por vínculo autorizado</h2></div>
            <div class="folha-corpo"><p>O percurso anual comprovado aparece separadamente, apenas como referência. Origem externa ou fronteira ambígua: a conferir.</p><a href="{{ route('school.classes.attendance-conference.index', [...$params, 'ano' => $year->id, 'mes' => $month?->format('Y-m')]) }}">Conferir chamadas e dias individualmente</a></div>
            <div class="rolagem"><table class="tabela consolidado-tabela">
                <thead><tr><th scope="col">Aluno</th><th scope="col">P / F / J</th><th scope="col">Cobertura</th><th scope="col">Frequência registrada</th><th scope="col">Percurso anual</th></tr></thead>
                <tbody>@forelse($detail['links'] as $link)
                    <tr><th scope="row">{{ $link['name'] }}</th><td>{{ $link['present'] }} / {{ $link['absent'] }} / {{ $link['justified'] }}</td><td>{{ $link['window_uncertain'] ? 'Janela a conferir' : $link['registered'].'/'.$link['expected'] }}</td><td>{{ $pct($link['frequency']) }}</td><td>@if($link['annual_path']['state'] === 'complete'){{ $link['annual_path']['present'] }}/{{ $link['annual_path']['marks'] }} ({{ $pct($link['annual_path']['percentage']) }}) | Origem: {{ $link['annual_path']['origin_present'] }}/{{ $link['annual_path']['origin_marks'] }}@else A conferir @endif</td></tr>
                @empty<tr><td colspan="5">Sem vínculos no período.</td></tr>@endforelse</tbody>
            </table></div>
        </section>
    @endif
@endsection
