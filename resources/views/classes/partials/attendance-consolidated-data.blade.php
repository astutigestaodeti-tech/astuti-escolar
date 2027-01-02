<article class="folha consolidado-papel">
    <div class="folha-cabecalho"><h2>Consolidação do período</h2></div>
    <div class="folha-corpo">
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
                        <tr><td colspan="7">Nenhuma turma com os filtros escolhidos. Confira o ano letivo e a escola.</td></tr>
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
        <div class="folha-corpo"><p>Consulta agregada, sem identificação individual.</p></div>
    @endif
</article>
