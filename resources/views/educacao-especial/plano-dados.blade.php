<dl class="pei-dados">
    <div><dt>Versão</dt><dd>{{ $versao['revision'] }}</dd></div>
    <div><dt>Início da vigência</dt><dd>{{ \Illuminate\Support\Carbon::parse($versao['valid_from'])->format('d/m/Y') }}</dd></div>
    <div><dt>Revisão prevista</dt><dd>{{ \Illuminate\Support\Carbon::parse($versao['review_due_on'])->format('d/m/Y') }}</dd></div>
    <div><dt>Periodicidade de revisão</dt><dd>{{ $versao['review_interval_days'] }} dias</dd></div>
    @foreach ($texts as $field => $label)
        <div class="pei-texto"><dt>{{ $label }}</dt><dd>{{ $versao[$field] }}</dd></div>
    @endforeach
    @foreach ($participants as $field => $label)
        <div><dt>{{ $label }}</dt><dd>{{ $versao[$field] ? 'Registrada' : 'Não registrada' }}</dd></div>
    @endforeach
    @if ($versao['closed_on'] !== null)
        <div><dt>Fim exclusivo</dt><dd>{{ \Illuminate\Support\Carbon::parse($versao['closed_on'])->format('d/m/Y') }}</dd></div>
    @endif
</dl>
<p class="pei-nota">Participação declarada por função. Ciência familiar não equivale a consentimento, assinatura ou comprovação de atendimento. Não registrada não significa recusa.</p>
