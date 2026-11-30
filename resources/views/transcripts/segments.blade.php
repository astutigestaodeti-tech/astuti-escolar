@if (isset($year['segments']))
    @foreach ($year['segments'] as $segment)
        <div class="historico-nota">
            <strong>{{ $segment['stage'] }}</strong>
            <small>{{ $segment['school'] }}</small>
            <small class="historico-matricula">Matrícula: {{ $segment['enrollment_id'] }}</small>
            <small>{{ $segment['started_at'] ?? 'Início não informado' }} a {{ $segment['ended_at'] ?? 'Término não informado' }}</small>
            <small>{{ $segment['status'] }}</small>
        </div>
    @endforeach
@else
    <strong>{{ $year['stage'] }}</strong><small>{{ $year['school'] }}</small>
@endif
