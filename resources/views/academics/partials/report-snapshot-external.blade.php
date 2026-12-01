@foreach ($records as $record)
    <p class="boletim-nota-externa">
        <span><strong>{{ $record['component'] }}</strong> · {{ $record['period'] }}</span>
        <span>Escola de origem: {{ $record['school'] }}</span>
        <span>Nota original: {{ $record['grade'] }} ({{ $record['scale'] }})</span>
        <span>Documento de origem: {{ $record['document'] }}</span>
        <span>
            @if ($record['decided'])
                Equivalência decidida pela direção: {{ $record['equivalence'] ?? 'Sem equivalência' }}.
            @else
                Equivalência pendente de decisão da direção.
            @endif
        </span>
    </p>
@endforeach
