@if (isset($year['frequency_source']) && $year['frequency_source']['source'] === 'faltas_por_componente')
    @foreach ($year['frequency_source']['component_totals'] as $component)
        <small>{{ $component['component'] }}: {{ $component['percentage'] === null ? 'Não informado' : number_format($component['percentage'], 1, ',', '.').'%' }} @if ($component['lessons'] !== null)({{ $component['absences'] }} faltas em {{ $component['lessons'] }} aulas)@endif</small>
    @endforeach
@else
    {{ $year['frequency'] === null ? (isset($year['frequency_source']) ? 'Não informado' : '-') : number_format((float) $year['frequency'], 1, ',', '.').'%' }}
    @if (isset($year['frequency_source']) && $year['frequency_source']['source'] === 'chamada_diaria')
        <small>Chamada diária: {{ $year['frequency_source']['present_days'] }}/{{ $year['frequency_source']['recorded_days'] }} dias registrados</small>
    @endif
@endif
