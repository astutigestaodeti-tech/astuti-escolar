@extends('layouts.municipal')

@section('title', 'Conferência de chamadas')

@php
    $percentage = fn ($value) => $value === null ? 'Não informado' : number_format($value, 1, ',', '.').'%';
    $selection = ['ano' => $year?->id, 'mes' => $month?->format('Y-m')];
@endphp

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Frequência escolar</span><h1>Conferência de chamadas</h1>
            <p>{{ $class?->name ?? $school?->name ?? 'Rede municipal' }} | Apuração somente de leitura.</p></div>
        <div class="acoes-titulo">
            <a class="botao" href="{{ route(match (true) { $class !== null => 'school.classes.attendance-conference.consolidated', $school !== null => 'school.attendance-conference.consolidated', default => 'attendance-conference.consolidated' }, [...$params, ...$selection]) }}">Relatório consolidado</a>
        @if ($class && $canSchool)
            <a class="botao secundario" href="{{ route('school.attendance-conference.index', ['municipio' => $municipality->slug, 'escola' => $school->id, ...$selection]) }}">Resumo da escola</a>
        @endif
        </div>
    </div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Período de consulta</h2></div>
        <div class="folha-corpo">
            <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
            @if ($years->isNotEmpty())
                <form method="GET" action="{{ route($indexRoute, $params) }}" class="chamada-consulta-data">
                    <label for="conferencia-ano">Ano letivo</label>
                    <select class="entrada" id="conferencia-ano" name="ano" required>
                        @if ($year === null)
                            <option value="" selected>Selecione o ano</option>
                        @endif
                        @foreach ($years as $item)
                            <option value="{{ $item->id }}" @selected($year?->id === $item->id)>{{ $item->year }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="botao secundario">Selecionar ano</button>
                </form>
                @if ($year && $month)
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="chamada-consulta-data">
                        <input type="hidden" name="ano" value="{{ $year->id }}">
                        <label for="conferencia-mes">Mês</label>
                        <input id="conferencia-mes" type="month" name="mes" value="{{ $month->format('Y-m') }}">
                        <button type="submit" class="botao secundario">Consultar</button>
                    </form>
                @endif
            @else
                <p>Ano letivo sem calendário cadastrado.</p>
            @endif
            <p class="texto-ajuda">Cobertura: dias com chamada / dias letivos esperados até hoje{{ $class ? '' : ' (dias-turma)' }}. Hoje ainda pode receber chamada. Não ter chamada não é falta. A conferência não impede fechamento.</p>
            <p class="texto-ajuda">Frequência registrada: P / (P + F + J), somente as marcas lançadas na matrícula. J é falta justificada e permanece ausência. Registros em dia não letivo aparecem como exceção e não aumentam a cobertura. Não altera frequência oficial, resultado ou documentos emitidos.</p>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Resumo</h2></div>
        <div class="folha-corpo">
            <p><strong>Cobertura: {{ $totals['registered'] }}/{{ $totals['expected'] }} ({{ $percentage($totals['coverage']) }})</strong> | Frequência registrada: {{ $percentage($totals['frequency']) }}</p>
            <p>P: {{ $totals['present'] }} | F: {{ $totals['absent'] }} | J: {{ $totals['justified'] }} | Marcas: {{ $totals['marks'] }}</p>
            <p>Sem chamada: {{ $totals['missing'] }} | Incompletas: {{ $totals['incomplete'] }} | Em revisão offline: {{ $totals['review'] }} | Hoje em curso: {{ $totals['today_pending'] }} | Fora do calendário: {{ $totals['outside_calendar'] }}</p>
            @if ($totals['uncertain_links'] > 0)
                <p>Vínculos com janela incerta: {{ $totals['uncertain_links'] }}. Conferir cadastro; cobertura individual não informada quando incerta.</p>
            @endif
        </div>
        @if ($rows !== [])
            <div class="rolagem"><table class="tabela">
                <thead><tr><th scope="col">{{ $school ? 'Turma' : 'Escola' }}</th><th scope="col">Cobertura</th><th scope="col">Frequência registrada</th><th scope="col">Sem chamada</th><th scope="col">Incompletas</th><th scope="col">Revisão offline</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr><td>
                            @if ($school)
                                <a href="{{ route('school.classes.attendance-conference.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $row['id'], ...$selection]) }}">{{ $row['name'] }}</a>
                            @else
                                <a href="{{ route('school.attendance-conference.index', ['municipio' => $municipality->slug, 'escola' => $row['id'], ...$selection]) }}">{{ $row['name'] }}</a>
                            @endif
                        </td><td>{{ $row['totals']['registered'] }}/{{ $row['totals']['expected'] }}</td><td>{{ $percentage($row['totals']['frequency']) }}</td><td>{{ $row['totals']['missing'] }}</td><td>{{ $row['totals']['incomplete'] }}</td><td>{{ $row['totals']['review'] }}</td></tr>
                    @endforeach
                </tbody>
            </table></div>
        @endif
    </section>
    @if ($detail !== null)
        @php
            $visibleDays = array_filter($detail['days'], fn (array $day): bool => $day['review']
                || in_array($day['state'], ['missing', 'incomplete', 'expected', 'review'], true)
                || ($day['state'] === 'complete' && $day['marked'] > 0)
                || ($day['state'] === 'interrupted' && $day['registered']));
            $omittedDays = count($detail['days']) - count($visibleDays);
        @endphp
        <section class="folha">
            <div class="folha-cabecalho"><h2>Dias e pendências de conferência</h2></div>
            <div class="folha-corpo"><p class="texto-ajuda">Datas anteriores incompletas ou sem chamada exigem conferência. Revisão offline não acrescenta marcas à sessão existente.</p></div>
            <div class="rolagem"><table class="tabela">
                <thead><tr><th scope="col">Data</th><th scope="col">Estado</th><th scope="col">Marcas / alunos</th><th scope="col">P</th><th scope="col">F</th><th scope="col">J</th></tr></thead>
                <tbody>
                    @forelse ($visibleDays as $day)
                        <tr data-conference-date="{{ $day['date'] }}"><td>{{ \Illuminate\Support\Carbon::parse($day['date'])->format('d/m/Y') }}</td><td>{{ \App\Attendance\DailyAttendanceReconciliation::STATES[$day['state']] }} @if ($day['review'] && $day['state'] !== 'review') (revisão offline) @endif @if ($day['incomplete'] && $day['state'] === 'expected') (incompleta, dia em curso) @endif</td><td>{{ $day['marked'] }}/{{ $day['roster'] }}</td><td>{{ $day['present'] }}</td><td>{{ $day['absent'] }}</td><td>{{ $day['justified'] }}</td></tr>
                    @empty
                        <tr><td colspan="6">Nenhum dia com registro ou pendência neste intervalo.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
            @if ($omittedDays > 0)
                <div class="folha-corpo"><p class="texto-ajuda" data-omitted-days="{{ $omittedDays }}">{{ $omittedDays }} {{ $omittedDays === 1 ? 'dia omitido' : 'dias omitidos' }} sem registro ou pendência relevante (datas futuras, não letivas ou completas sem marcas).</p></div>
            @endif
        </section>
        <section class="folha">
            <div class="folha-cabecalho"><h2>Frequência registrada por matrícula</h2></div>
            <div class="folha-corpo"><p class="texto-ajuda">A frequência do ano conta só as matrículas confirmadas e as chamadas lançadas até hoje. Aluno vindo de outra escola, ou com data de entrada ou saída incerta, precisa de conferência. Os totais mensais acima não incluem chamadas de outras escolas.</p></div>
            <div class="rolagem"><table class="tabela">
                <thead><tr><th scope="col">Aluno</th><th scope="col">Cobertura</th><th scope="col">P / F / J</th><th scope="col">Frequência registrada</th><th scope="col">Referência da etapa</th><th scope="col">Percurso anual registrado</th></tr></thead>
                <tbody>
                    @forelse ($detail['links'] as $link)
                        <tr><td>{{ $link['name'] }} @if ($canViewJustifications && isset($link['student_id']))<br><a href="{{ route('school.students.justifications.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $link['student_id']]) }}">Justificativas</a> @endif</td><td>{{ $link['window_uncertain'] ? 'Janela a conferir' : $link['registered'].'/'.$link['expected'] }}</td><td>{{ $link['present'] }} / {{ $link['absent'] }} / {{ $link['justified'] }}</td><td>{{ $percentage($link['frequency']) }}</td><td>{{ $percentage($link['minimum']) }} @if ($link['below_minimum'] === true) (abaixo da referência) @endif @if ($link['no_retention']) (sem retenção) @endif</td><td>@if ($link['annual_path']['state'] === 'complete') {{ $percentage($link['annual_path']['percentage']) }} ({{ $link['annual_path']['present'] }}/{{ $link['annual_path']['marks'] }}) @if ($link['annual_path']['origin_marks'] > 0)<br><span class="texto-suave">Origem: {{ $link['annual_path']['origin_present'] }}/{{ $link['annual_path']['origin_marks'] }}</span>@endif @else Não informado (percurso a conferir) @endif</td></tr>
                    @empty
                        <tr><td colspan="6">Nenhuma matrícula no período escolhido.</td></tr>
                    @endforelse
                </tbody>
            </table></div>
        </section>
    @endif
@endsection
