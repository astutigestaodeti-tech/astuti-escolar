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
