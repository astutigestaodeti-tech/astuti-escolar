@foreach ($records as $record)
    <p class="parecer-texto"><strong>{{ $record['component'] }}</strong> · {{ $record['period'] }} · {{ $record['school'] }} · original: {{ $record['grade'] }} ({{ $record['scale'] }}) · documento: {{ $record['document'] }}.
        @if ($record['decided'])
            Equivalência decidida pela direção: {{ $record['equivalence'] ?? 'Sem equivalência' }}.
        @else
            Equivalência pendente de decisão da direção.
        @endif
    </p>
@endforeach
