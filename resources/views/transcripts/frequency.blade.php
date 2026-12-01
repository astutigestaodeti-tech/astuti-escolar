{{ $year['frequency'] === null ? (isset($year['frequency_source']) ? 'Não informado' : '-') : number_format((float) $year['frequency'], 1, ',', '.').'%' }}
@if (isset($year['frequency_source']) && $year['frequency_source']['source'] === 'chamada_diaria' && $year['frequency'] !== null)
    <small>Chamada diária: {{ $year['frequency_source']['present_days'] }}/{{ $year['frequency_source']['recorded_days'] }} dias registrados</small>
@endif
