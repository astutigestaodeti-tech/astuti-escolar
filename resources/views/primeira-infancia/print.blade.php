@extends('layouts.documento')

@section('title', ['encaminhamento' => 'Anexo I - Ficha de Encaminhamento', 'devolutiva' => 'Anexo II - Ficha de Devolutiva à Assistência Social', 'quadro' => 'Anexo III - Quadro de Acompanhamento do lote'][$type])
@section('documento-classe', 'documento-primeira-infancia')
@php
    $orientacaoDocumento = $type === 'quadro' ? 'landscape' : 'portrait';
    $voltarDocumento = route('primeira-infancia.batch', ['municipio' => $municipality->slug, 'lote' => $batch->id]);
    $emissao = now('America/Sao_Paulo')->format('d/m/Y H:i');
    $emissor = auth()->user()->name;
    $data = fn ($value) => $value ? \Carbon\Carbon::parse($value)->format('d/m/Y') : 'Não informado';
    $momento = fn ($value) => $value ? \Carbon\Carbon::parse($value)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') : 'Não registrada';
    $age = ['creche' => 'Creche (0 a 3)', 'pre_escola' => 'Pré-escola (4 e 5)'];
    $status = \App\PrimeiraInfancia\Records::STATUSES;
    $month = \Carbon\Carbon::parse($batch->reference_month)->format('m/Y');
@endphp
@push('head')
    <link rel="stylesheet" href="{{ asset('css/primeira-infancia-print.css') }}?v={{ filemtime(public_path('css/primeira-infancia-print.css')) }}">
@endpush
@section('content')
    @if ($type === 'quadro')
        <p><strong>Lote:</strong> {{ $month }} | Preparação: {{ $data($batch->preparation_due) }} | Envio: {{ $data($batch->sending_due) }} | Devolutiva: {{ $data($batch->feedback_due) }}.</p>
        <p>Pré-escola: matrícula obrigatória. Uso institucional restrito.</p>
        <table class="pi-print-table">
            <thead><tr><th>Protocolo</th><th>Criança</th><th>Faixa</th><th>Território</th><th>Envio / recebimento</th><th>Situação atual</th><th>Devolutiva (data e resumo)</th></tr></thead>
            <tbody>
                @foreach ($rows as $item)
                    @php($row = $item['row'])
                    <tr>
                        <td>{{ $row->protocol }}</td><td>{{ $item['name'] }}</td>
                        <td>{{ $age[$row->age_band] }} @if ($row->age_band === 'pre_escola')<strong>Obrigatória</strong>@endif</td>
                        <td>{{ \App\PrimeiraInfancia\Intake::territoryLabel($row->territory) }}</td>
                        <td>{{ $data($row->received_on ?? $row->sent_on) }}</td><td>{{ $status[$row->status] }}</td>
                        <td>{{ $momento($item['feedback']?->recorded_at) }} @if ($item['feedback']) - {{ $item['feedback']->snapshot['status'] }} / {{ $item['feedback']->snapshot['contact']['action'] ?? 'Sem contato registrado' }} @endif
                            <strong>{{ \App\PrimeiraInfancia\Followup::deadline($row->feedback_due, \App\PrimeiraInfancia\Followup::feedbackCurrent($row)) }}</strong>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        @foreach ($rows as $item)
            @php
                $row = $item['row'];
                $snapshot = $item['feedback']?->snapshot;
                $contact = $snapshot['contact'] ?? [];
            @endphp
            <article class="pi-print-sheet">
                @if (! $loop->first)
                    <h2>{{ $municipality->legal_name }} - {{ $type === 'encaminhamento' ? 'Anexo I - Ficha de Encaminhamento' : 'Anexo II - Ficha de Devolutiva' }}</h2>
                @endif
                <p><strong>Protocolo:</strong> {{ $row->protocol }} | <strong>Lote:</strong> {{ $month }}</p>
                <p><strong>Criança:</strong> {{ $item['name'] }}</p>
                <p><strong>Faixa:</strong> {{ $age[$row->age_band] }} @if ($row->age_band === 'pre_escola') - matrícula obrigatória @endif</p>
                <p><strong>Território:</strong> {{ \App\PrimeiraInfancia\Intake::territoryLabel($row->territory) }}</p>
                <p><strong>{{ $row->received_on ? 'Recebimento' : 'Envio' }}:</strong> {{ $data($row->received_on ?? $row->sent_on) }}</p>
                @if ($type === 'encaminhamento')
                    <p><strong>Nascimento:</strong> {{ $data($item['identity']['data_nascimento']) }}</p>
                    <p><strong>Responsável:</strong> {{ $item['identity']['responsavel'] ?: 'Não informado' }}</p>
                    <p><strong>Contato:</strong> {{ $item['identity']['telefone'] ?: 'Não informado' }}</p>
                    <p><strong>Endereço:</strong> {{ $item['identity']['endereco'] ?: 'Não informado' }}</p>
                    <p><strong>NIS:</strong> {{ $item['nis'] }}</p>
                    <p><strong>Situação informada:</strong> {{ \App\PrimeiraInfancia\Intake::REASONS[$item['reason']] }}</p>
                @else
                    <p><strong>Situação escolar registrada:</strong> {{ $snapshot['status'] }}</p>
                    <p><strong>Providência:</strong> {{ $contact['action'] ?? 'Não registrada' }}</p>
                    <p><strong>Contato:</strong> {{ $contact['result'] ?? 'Não registrado' }} @if ($contact) - {{ $contact['method'] }} em {{ $data($contact['date']) }} @endif</p>
                    <p><strong>Unidade indicada:</strong> {{ $contact['school'] ?? 'Não indicada' }}</p>
                    <p><strong>Observações:</strong> {{ ($contact['observation'] ?? '') ?: 'Sem observações' }}</p>
                    <p><strong>Responsável pela informação:</strong> {{ $snapshot['responsible'] }} | <strong>Data:</strong> {{ $momento($item['feedback']->recorded_at) }} | Versão {{ $item['feedback']->version }}</p>
                @endif
                <p class="pi-signature">________________________________________<br>Responsável pela informação / assinatura</p>
                <footer class="pi-print-footer">Impressão sem envio automático. Uso institucional restrito. {{ $emissao }} - {{ $emissor }}</footer>
            </article>
        @endforeach
    @endif
@endsection
@section('documento-rodape')
    @if ($type === 'quadro')
        <footer class="doc-rodape">Impressão sem envio automático. Uso institucional restrito. {{ $emissao }} - {{ $emissor }}</footer>
    @endif
@endsection
