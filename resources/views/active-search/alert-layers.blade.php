@php($annual = $summary['annual'] ?? null)
@foreach(\App\Attendance\AttendanceAlertLayers::LABELS as $key => $label)
    @if($summary[$key] ?? false)
        <p><strong>{{ $label }}</strong></p>
    @endif
@endforeach
@if($annual)
    @if($annual['legal_review'])<p><strong>Possível gatilho legal - conferir dados anuais</strong></p>@endif
    <p>F: {{ $annual['absent'] }}; J: {{ $annual['justified'] }}. Frequência registrada: {{ $annual['frequency'] === null ? 'Sem marcas' : number_format($annual['frequency'], 2, ',', '.').'%' }}.</p>
    <p>Cobertura: {{ $annual['marks'] }} de {{ $annual['expected'] }} dias esperados; {{ $annual['remaining'] }} dias letivos restantes.</p>
    @if($annual['minimum'] !== null)
        <p>Mínimo anual: {{ $annual['minimum'] }}%. Tolerância: {{ $annual['allowed_absences'] === null ? 'A conferir' : number_format($annual['allowed_absences'], 2, ',', '.') }} faltas; gatilho acima de {{ $annual['legal_limit'] === null ? 'limite a conferir' : number_format($annual['legal_limit'], 2, ',', '.') }}.</p>
    @endif
    @if($annual['absence_balance'] !== null)<p>Saldo de faltas até o mínimo anual: {{ $annual['absence_balance'] }}.</p>@endif
    @if($annual['maximum_possible'] !== null)
        <p>Máximo possível nas marcas e dias restantes: {{ number_format($annual['maximum_possible'], 2, ',', '.') }}%; presenças ainda necessárias: {{ $annual['needed_remaining'] }}.</p>
    @endif
    @if($annual['pending'])<p>Apuração anual a conferir: trajetória, calendário ou mínimo não comprovado. Limite eventualmente exibido é referência do calendário do destino, não conclusão legal.</p>@endif
    @if($annual['annual_unreachable'])<p>Mesmo com presença nos dias restantes, o recorte de marcas conhecido não alcançaria o mínimo. Confira a cobertura antes de concluir.</p>@endif
    @if($annual['no_retention'])<p>Educação infantil: acompanhamento sem retenção.</p>@endif
@endif
