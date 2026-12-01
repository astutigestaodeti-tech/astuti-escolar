@foreach ($records as $record)
    @php($decision = $record->equivalences->first())
    <p class="boletim-nota-externa">
        <span><strong>{{ $record->component_name }}</strong> · {{ $record->period_label }}</span>
        <span>Escola de origem: {{ $record->source_school }}</span>
        <span>Nota original: {{ $record->source_grade }} ({{ $record->source_scale }})</span>
        <span>Documento de origem: {{ $record->source_document }}</span>
        <span>
            @if ($decision)
                Equivalência decidida pela direção: {{ $decision->equivalent_grade ?? 'Sem equivalência' }}.
            @else
                Equivalência pendente de decisão da direção.
            @endif
        </span>
    </p>
@endforeach
