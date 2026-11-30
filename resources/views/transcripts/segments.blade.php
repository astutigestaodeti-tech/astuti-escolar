@if (isset($year['segments']))
    @foreach ($year['segments'] as $segment)
        <div class="historico-nota">
            <strong>{{ $segment['stage'] }}</strong>
            <small>{{ $segment['school'] }}</small>
            @php
                $start = isset($segment['started_at']) ? \Illuminate\Support\Carbon::parse($segment['started_at'])->format('d/m/Y') : null;
                $end = isset($segment['ended_at']) ? \Illuminate\Support\Carbon::parse($segment['ended_at'])->format('d/m/Y') : null;
            @endphp
            @if ($start && $end)
                <small>{{ $start }} a {{ $end }}</small>
            @elseif ($start)
                <small>desde {{ $start }}</small>
            @elseif ($end)
                <small>até {{ $end }}</small>
            @endif
            <small>{{ $segment['status'] }}</small>
        </div>
    @endforeach
@else
    <strong>{{ $year['stage'] }}</strong><small>{{ $year['school'] }}</small>
@endif
