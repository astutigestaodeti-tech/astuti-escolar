@foreach ($records as $record)
    @php($decision = $record->equivalences->first())
    <p class="parecer-texto"><strong>{{ $record->component_name }}</strong> · {{ $record->period_label }} · {{ $record->source_school }} · original: {{ $record->source_grade }} ({{ $record->source_scale }}) · documento: {{ $record->source_document }}.
        @if ($decision)
            Equivalência decidida pela direção: {{ $decision->equivalent_grade ?? 'Sem equivalência' }}.
        @else
            Equivalência pendente de decisão da direção.
        @endif
    </p>
@endforeach
