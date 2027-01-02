@extends($print ? 'layouts.documento' : 'layouts.municipal')

@section('title', 'Apuração de aulas - '.($class?->name ?? $school->name))
@section('body-class', $print ? 'impressao-apuracao-aulas' : 'pagina-apuracao-aulas')
@if ($print)
    @section('timbre-proprio', 'sim')
@endif

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apuracao-aulas.css') }}?v={{ filemtime(public_path('css/apuracao-aulas.css')) }}">
@endpush

@php
    $selection = [...$params, 'ano' => $year?->id, 'periodo' => $period?->id, 'componente' => $component ?? 'dia'];
    $number = fn ($value) => $value === null ? 'Desconhecido' : (string) $value;
    $hours = fn ($minutes) => $minutes === null ? 'Desconhecido' : number_format($minutes / 60, 2, ',', '.');
    $reasons = \App\Models\Tenant\LessonConfirmation::REASONS;
    if ($print) {
        $voltarDocumento = route($indexRoute, $selection);
        $orientacaoDocumento = 'landscape';
        $identificacaoDocumento = ['Ano letivo' => $year?->year, 'Turma' => $class?->name, 'Período' => $period ? $period->number.'º '.$period->kind : null, 'Componente' => $component === null ? 'Unidade diária' : $options[$component], 'Corte' => $cutoff->format('d/m/Y')];
    }
@endphp

@section('content')
    @unless ($print)
    <div class="folha-titulo apuracao-acoes">
        <div><span class="contexto">Acompanhamento pedagógico</span><h1>{{ $print ? 'Relatório A4 de apuração de aulas' : 'Apuração de aulas' }}</h1>
            <p>{{ $school->name }} @if ($class) | {{ $class->name }} @endif</p>
            @unless ($print)<p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>@endunless</div>
        <div class="acoes-titulo">
                @if ($period && $data && count($data['classes']) > 0)
                    <a class="botao" href="{{ route($reportRoute, $selection) }}">Relatório A4</a>
                @endif
                @if ($class && $schoolAccess)
                    <a class="botao secundario" href="{{ route('school.lesson-reconciliation.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year?->id]) }}">Apuração da escola</a>
                @endif
        </div>
    </div>
        <section class="folha" aria-labelledby="apuracao-filtros">
            <div class="folha-cabecalho"><h2 id="apuracao-filtros">Seleção</h2></div>
            <div class="folha-corpo apuracao-filtros">
                @if (! $class && $years->isNotEmpty())
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="apuracao-form">
                        <label>Ano letivo
                            <select class="entrada" name="ano" required>
                                @if ($year === null)
                                    <option value="" selected>Selecione o ano</option>
                                @endif
                                @foreach ($years as $item)
                                    <option value="{{ $item->id }}" @selected($year?->id === $item->id)>{{ $item->year }}</option>
                                @endforeach
                            </select>
                        </label>
                        <button class="botao secundario" type="submit">Selecionar ano</button>
                    </form>
                @endif
                @if ($periods->isNotEmpty())
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="apuracao-form">
                        <input type="hidden" name="ano" value="{{ $year->id }}">
                        <label>Período
                            <select class="entrada" name="periodo">@foreach ($periods as $item)<option value="{{ $item->id }}" @selected($period?->id === $item->id)>{{ $item->number }}º {{ $item->kind }} ({{ $item->starts_on->format('d/m') }} a {{ $item->ends_on->format('d/m') }})</option>@endforeach</select>
                        </label>
                        <label>Componente ou unidade
                            <select class="entrada" name="componente">
                                @if ($daily)<option value="dia" @selected($component === null)>Unidade diária</option>@endif
                                @foreach ($options as $id => $name)<option value="{{ $id }}" @selected($component === $id)>{{ $name }}</option>@endforeach
                            </select>
                        </label>
                        <button class="botao secundario" type="submit">Consultar</button>
                    </form>
                @else
                    <p>Não há períodos cadastrados.</p>
                @endif
            </div>
        </section>
    @endunless
    <article class="folha apuracao-relatorio" aria-labelledby="apuracao-titulo">
        <div class="folha-cabecalho"><h2 id="apuracao-titulo">Apuração de aulas</h2></div>
        <div class="folha-corpo">
            @if ($data !== null && $period !== null)
                <p><strong>{{ $school->name }}</strong> @if ($class) | {{ $class->name }} @endif | Ano letivo {{ $year->year }} | {{ $period->number }}º {{ $period->kind }} ({{ $period->starts_on->format('d/m/Y') }} a {{ $period->ends_on->format('d/m/Y') }})</p>
                <p>Componente: {{ $component === null ? 'Unidade diária' : $options[$component] }}. Corte: {{ $cutoff->format('d/m/Y') }}.</p>
                @if ($data['classes'] === [])
                    <p>Nenhuma turma com esta unidade ou componente.</p>
                @elseif ($data['unit'] === 'day')
                    <p><strong>{{ $data['totals']['planned_days'] }} {{ $class ? 'dias previstos' : 'dias-turma previstos' }}.</strong> Unidade diária: não há confirmação de aulas por componente. Chamada e conteúdo não comprovam aulas ministradas.</p>
                @else
                    @php
                        $totals = $data['totals'];
                    @endphp
                    <dl class="apuracao-totais">
                        <div><dt>Aulas previstas</dt><dd>{{ $number($totals['planned']) }}</dd></div>
                        <div><dt>Aulas dadas confirmadas</dt><dd>{{ $totals['given'] }}</dd></div>
                        <div><dt>Aulas não dadas confirmadas</dt><dd>{{ $totals['not_given'] }}</dd></div>
                        <div><dt>Reposições (incluídas nas dadas)</dt><dd>{{ $totals['replacement'] }}</dd></div>
                        <div><dt>Extras (incluídas nas dadas)</dt><dd>{{ $number($totals['extra']) }}</dd></div>
                        <div><dt>Compensação na origem (informativa)</dt><dd>{{ $totals['compensated'] }}</dd></div>
                        <div><dt>Pendentes de confirmação, anteriores a hoje</dt><dd>{{ $number($totals['pending_confirmation']) }}</dd></div>
                        <div><dt>Pendentes de hoje</dt><dd>{{ $number($totals['pending_today']) }}</dd></div>
                        <div><dt>Previsão futura</dt><dd>{{ $number($totals['future_planned']) }}</dd></div>
                        <div><dt>A conferir pela direção</dt><dd>{{ \App\Support\Plural::de($totals['pending_review'], 'registro', 'registros') }}: {{ $totals['pending_review_given'] }} aulas dadas e {{ $totals['pending_review_not_given'] }} não dadas</dd></div>
                        <div><dt>Horas-relógio previstas</dt><dd>{{ $hours($totals['planned_minutes']) }}</dd></div>
                        <div><dt>Horas-relógio dadas confirmadas</dt><dd>{{ $hours($totals['given_minutes']) }}</dd></div>
                    </dl>
                    @if (! $class && $data['annual'] !== null)
                        <p>Soma anual das turmas: previsão {{ $hours($data['annual']['planned_minutes']) }} h; carga das matrizes {{ $data['annual']['matrix_hours'] === null ? 'Desconhecida' : number_format($data['annual']['matrix_hours'], 2, ',', '.').' h' }}; diferença {{ $data['annual']['difference'] === null ? 'Não calculada' : number_format($data['annual']['difference'], 2, ',', '.').' h' }}. Nenhuma carga oficial é alterada.</p>
                    @endif
                    <p>Motivos das não dadas confirmadas: @foreach ($reasons as $code => $label){{ $label }}: {{ $totals['reasons'][$code] }}@unless ($loop->last); @endunless @endforeach.</p>
                    <p class="texto-ajuda">Reposições e aulas extras já estão somadas nas dadas. O que está a conferir ainda não entra nas confirmadas. @if ($totals['unclassified_given'] > 0){{ \App\Support\Plural::de($totals['unclassified_given'], 'aula dada não pode', 'aulas dadas não podem') }} ser separadas em regular ou extra porque a turma não tem grade de horários. @endif @if ($totals['unknown_confirmation_days'] > 0){{ \App\Support\Plural::de($totals['unknown_confirmation_days'], 'dia está', 'dias estão') }} sem aula prevista e sem confirmação. @endif As horas-relógio usam a duração da aula em cada data.</p>
                @endif
                @if (! $class)<p>{{ \App\Support\Plural::de(count($data['classes']), 'turma', 'turmas') }} na seleção@if ($data['excluded'] > 0); {{ $data['excluded'] }} fora desta escola ou componente@endif.</p>@endif
                @foreach ($data['classes'] as $report)
                    <section class="apuracao-turma">
                        <h3>{{ $report['class_name'] }}</h3>
                        @if ($report['unit'] === 'lesson')
                            <p>Previsão do período: {{ $number($report['totals']['planned']) }}; dadas confirmadas: {{ $report['totals']['given'] }}; não dadas confirmadas: {{ $report['totals']['not_given'] }}.</p>
                            <p>Matriz anual vigente @if ($report['matrix_version'] !== null)(versão {{ $report['matrix_version'] }})@endif: {{ $report['matrix_hours'] === null ? 'Não informada' : number_format($report['matrix_hours'], 2, ',', '.').' h' }}. Previsão anual: {{ $hours($report['annual_minutes']) }} h. Diferença anual: {{ $report['annual_difference'] === null ? 'Não calculada' : number_format($report['annual_difference'], 2, ',', '.').' h' }}. A carga oficial não é alterada.</p>
                        @else
                            <p>{{ $report['totals']['planned_days'] }} dias previstos.</p>
                        @endif
                        <p class="texto-ajuda apuracao-datas-omitidas" data-omitted-dates="{{ $report['omitted_dates'] }}">{{ $report['omitted_dates'] }} {{ $report['omitted_dates'] === 1 ? 'data omitida' : 'datas omitidas' }} sem previsão de aula/dia letivo e sem registro pertinente.</p>
                        <table class="apuracao-tabela">
                            <caption class="sr-only">Apuração por data da turma {{ $report['class_name'] }}</caption>
                            <thead><tr><th scope="col">Data</th>@if ($report['unit'] === 'lesson')<th scope="col">Prev.</th><th scope="col">Dadas</th><th scope="col">Não dadas</th><th scope="col">Repos./extra</th><th scope="col">Horas prev. / dadas</th><th scope="col">Situação e detalhes</th>@else<th scope="col">Situação</th>@endif</tr></thead>
                            <tbody>
                            @forelse ($report['rows'] as $row)
                                <tr data-apuracao-date="{{ $row['date'] }}">
                                    <th scope="row">{{ \Illuminate\Support\Carbon::parse($row['date'])->format('d/m/Y') }}</th>
                                    @if ($report['unit'] === 'lesson')
                                        <td>{{ $number($row['planned']) }}</td><td>{{ $row['given'] }}</td>
                                        <td>{{ $row['not_given'] }} @if ($row['reason'])<small>{{ $reasons[$row['reason']] }}</small>@endif</td>
                                        <td>{{ $row['replacement'] }} / {{ $number($row['extra']) }}</td><td>{{ $hours($row['planned_minutes']) }}<small>{{ $hours($row['given_minutes']) }}</small></td>
                                        <td>{{ $row['state'] }}
                                            @if ($row['pending_confirmation'] !== 0)<small>Pendente: {{ $number($row['pending_confirmation']) }}</small>@endif
                                            @if ($row['pending_today'] !== 0)<small>Hoje: {{ $number($row['pending_today']) }}</small>@endif
                                            @if ($row['pending_review'])<small>A conferir: {{ $row['pending_review_given'] }} dadas, {{ $row['pending_review_not_given'] }} não dadas.@if ($row['pending_review_reason']) {{ $reasons[$row['pending_review_reason']] }}.@endif</small>@endif
                                            @if ($row['replacement_date'])<small>Origem: {{ \Illuminate\Support\Carbon::parse($row['replacement_date'])->format('d/m/Y') }}</small>@endif
                                            @if ($row['compensated_on'])<small>Compensadas {{ $row['compensated'] }} em {{ \Illuminate\Support\Carbon::parse($row['compensated_on'])->format('d/m/Y') }}.</small>@endif
                                        </td>
                                    @else
                                        <td>{{ $row['state'] }}</td>
                                    @endif
                                </tr>
                            @empty
                                <tr><td colspan="{{ $report['unit'] === 'lesson' ? 7 : 2 }}">Nenhuma data na seleção.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </section>
                @endforeach
            @else
                <p>Selecione um período para consultar a apuração.</p>
            @endif
        </div>
    </article>
@endsection
