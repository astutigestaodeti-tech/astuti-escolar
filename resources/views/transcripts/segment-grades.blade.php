@if (isset($year['segments']) && collect($year['segments'])->contains(fn ($segment) => array_key_exists('components', $segment)))
    @foreach ($year['segments'] as $segment)
        <strong>{{ $segment['school'] }}</strong>
        @if (isset($segment['policy']))
            <small>{{ $segment['policy']['form'] === 'concept' ? 'Conceitos' : 'Política v'.$segment['policy']['version'] }}@if (in_array($segment['policy']['form'], ['numeric', 'numeric_opinion'], true)) - escala 0 a {{ $segment['policy']['maximum'] }}@endif</small>
        @endif
        @foreach ($segment['components'] ?? [] as $component)
            <span class="historico-nota">{{ $component['name'] }}: {{ $component['grade'] ?? 'Não informado' }} ({{ $component['hours'] === null ? 'Carga não informada' : number_format($component['hours'], 2, ',', '.').' h' }})</span>
        @endforeach
        @if ($segment['descriptive'] ?? false)<span class="historico-nota">Avaliação descritiva</span>@endif
        @foreach ($segment['external_assessments'] ?? [] as $external)
            <span class="historico-nota">{{ $external['component'] }}: {{ $external['grade'] }} (escala original {{ $external['scale'] }}, {{ $external['source_school'] }}, {{ $external['source_document'] }}). Equivalência: {{ $external['equivalence_decided'] ? ($external['equivalence'] ?? 'Sem conversão') : 'Pendente' }}</span>
        @endforeach
        @if (array_key_exists('matrix', $segment))
            <small>Matriz: {{ $segment['matrix'] ? 'versão '.$segment['matrix']['version'] : 'Não informada' }}</small>
        @endif
    @endforeach
    <strong>Carga anual prevista: {{ isset($year['workload_hours']) ? number_format($year['workload_hours'], 2, ',', '.').' h' : 'Não informada' }}</strong>
@else
@if (isset($year['segments']) && count($year['segments']) > 1 && $year['result'] !== null)
    @foreach ($year['segments'] as $segment)
        <strong>{{ $segment['school'] }}</strong>
        @forelse ($segment['grades'] as $component => $grade)
            <span class="historico-nota">{{ $component }}: {{ $grade }}</span>
        @empty
            <span>Não informado</span>
        @endforelse
    @endforeach
@else
    @forelse ($year['grades'] as $component => $grade)
        <span class="historico-nota">{{ $component }}: {{ $grade }}</span>
    @empty
        <span>Não informado</span>
    @endforelse
@endif
    @if ($year['source'] === 'anterior' && isset($year['academic_sources_version']))
        <small>Carga horária: {{ isset($year['workload_hours']) ? number_format($year['workload_hours'], 2, ',', '.').' h' : 'Não informada' }}</small>
        <small>Escala original: {{ $year['original_scale'] ?? 'Não informada' }}</small>
    @endif
@endif
