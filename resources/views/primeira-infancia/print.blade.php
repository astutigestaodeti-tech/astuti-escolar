@extends('layouts.documento')

@section('title', ['encaminhamento' => 'Anexo I - Ficha de Encaminhamento', 'devolutiva' => 'Anexo II - Ficha de Devolutiva à Assistência Social', 'quadro' => 'Anexo III - Quadro de Acompanhamento do lote'][$type])
@section('documento-classe', 'documento-primeira-infancia')
@php
    $orientacaoDocumento = $type === 'quadro' ? 'landscape' : 'portrait';
    $voltarDocumento = route('primeira-infancia.batch', ['municipio' => $municipality->slug, 'lote' => $batch->id]);
    $emissao = now('America/Sao_Paulo')->format('d/m/Y H:i');
    $emissor = auth()->user()->name.' / '.\App\PrimeiraInfancia\History::sector($role);
    $data = fn ($value) => $value ? \Carbon\Carbon::parse($value)->format('d/m/Y') : 'Não informado';
    $momento = fn ($value) => \App\PrimeiraInfancia\History::dateTime($value);
    $age = ['creche' => 'Creche (0 a 3)', 'pre_escola' => 'Pré-escola (4 e 5)'];
    $status = \App\PrimeiraInfancia\Records::STATUSES;
    $month = \Carbon\Carbon::parse($batch->reference_month)->format('m/Y');
    $secretarias = $type === 'encaminhamento' ? 'Gestão do Cadastro Único - Secretaria Municipal de Educação' : 'Secretaria Municipal de Educação - Secretaria Municipal de Assistência Social';
@endphp
@push('head')
    <link rel="stylesheet" href="{{ asset('css/primeira-infancia-print.css') }}?v={{ filemtime(public_path('css/primeira-infancia-print.css')) }}">
@endpush
@section('documento-timbre')
    <header class="doc-timbre pi-print-heading">
        <strong>{{ $municipality->legal_name }}</strong>
        <p>{{ $secretarias }}</p>
    </header>
@endsection
@section('content')
    @if ($type === 'quadro')
        <p><strong>Lote:</strong> {{ $month }} | Preparação: {{ $data($batch->preparation_due) }} | Envio: {{ $data($batch->sending_due) }} | Devolutiva: {{ $data($batch->feedback_due) }}.</p>
        <p>Pré-escola: matrícula obrigatória. Este quadro não deve ser utilizado para divulgação pública.</p>
        <table class="pi-print-table">
            <thead><tr><th>Protocolo</th><th>Criança</th><th>Faixa</th><th>Território</th><th>Envio / recebimento</th><th>Situação atual</th><th>Devolutiva (data e resumo)</th></tr></thead>
            <tbody>
                @foreach ($rows as $item)
                    @php
                        $row = $item['row'];
                    @endphp
                    <tr>
                        <td>{{ $row->protocol }}</td><td>{{ $item['name'] }}</td>
                        <td>{{ $age[$row->age_band] }} @if ($row->age_band === 'pre_escola')<strong>Obrigatória</strong>@endif</td>
                        <td>{{ \App\PrimeiraInfancia\Intake::territoryLabel($row->territory) }}</td>
                        <td>{{ $data($row->received_on ?? $row->sent_on) }}</td><td>{{ $status[$row->status] }}</td>
                        <td>{{ $momento($item['feedback']?->recorded_at) }}
                            @if ($item['feedback'])
                                - {{ $item['feedback']->snapshot['status'] }} / {{ \App\PrimeiraInfancia\Followup::FEEDBACK_RESULTS[$item['feedback']->snapshot['result'] ?? 'pendente_analise'] }}
                                @foreach ($item['feedback']->snapshot['actions'] ?? [] as $action)
                                    / {{ \App\PrimeiraInfancia\Followup::FEEDBACK_ACTIONS[$action] }}
                                @endforeach
                            @endif
                            <strong>{{ \App\PrimeiraInfancia\Followup::deadline($row->feedback_due, \App\PrimeiraInfancia\Followup::feedbackCurrent($row)) }}</strong>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="pi-signature">________________________________________<br>Responsável pelo acompanhamento / assinatura</p>
    @else
        @foreach ($rows as $item)
            @php
                $row = $item['row'];
                $snapshot = $item['feedback']?->snapshot;
                $contact = $snapshot['contact'] ?? [];
                $entry = $item['entry'];
            @endphp
            <article class="pi-print-sheet">
                @if (! $loop->first)
                    <header class="pi-print-heading">
                        <strong>{{ $municipality->legal_name }}</strong>
                        <p>{{ $secretarias }}</p>
                    </header>
                    <h2>{{ $type === 'encaminhamento' ? 'Anexo I - Ficha de Encaminhamento' : 'Anexo II - Ficha de Devolutiva à Assistência Social' }}</h2>
                @endif
                <p><strong>Protocolo:</strong> {{ $row->protocol }} | <strong>Lote:</strong> {{ $month }}</p>
                <table class="pi-print-fields">
                    <tbody>
                        <tr><th scope="row">Identificação</th><td>Nome completo: {{ $item['name'] }}
                            @if ($type === 'encaminhamento')<br>Data de nascimento: {{ $data($item['identity']['data_nascimento']) }} @endif
                            <br>Faixa:
                            @foreach ($age as $key => $label)
                                @include('primeira-infancia.print-choice', ['checked' => $row->age_band === $key, 'label' => $label])
                            @endforeach
                            @if ($row->age_band === 'pre_escola')<br><strong>Matrícula obrigatória</strong>@endif
                        </td></tr>
                        @if ($type === 'encaminhamento')
                            <tr><th scope="row">Responsável familiar</th><td>Nome: {{ $item['identity']['responsavel'] ?: 'Não informado' }}</td></tr>
                            <tr><th scope="row">Contato e território</th><td>Telefone: {{ $item['identity']['telefone'] ?: 'Não informado' }}<br>Bairro: {{ $item['identity']['bairro'] ?: 'Não informado' }}<br>Território: {{ \App\PrimeiraInfancia\Intake::territoryLabel($row->territory) }}</td></tr>
                            <tr><th scope="row">Endereço</th><td>{{ $item['identity']['endereco'] ?: 'Não informado' }}</td></tr>
                            <tr><th scope="row">NIS</th><td>{{ $item['nis'] }}</td></tr>
                            <tr><th scope="row">Situação a verificar</th><td>
                                @foreach (\App\PrimeiraInfancia\Intake::REASONS as $key => $label)
                                    <div>@include('primeira-infancia.print-choice', ['checked' => $item['reason'] === $key, 'label' => $label])
                                        @if ($key === 'outra' && $item['reason'] === $key) {{ $item['identity']['outra_situacao'] ?? '' }} @endif
                                    </div>
                                @endforeach
                            </td></tr>
                            <tr><th scope="row">Solicitação</th><td>Solicita-se verificar a situação escolar, eventual demanda por vaga e providências cabíveis, com posterior devolutiva à Assistência Social.</td></tr>
                            <tr><th scope="row">Controle</th><td>Data do envio: {{ $data($row->sent_on) }}
                                @if ($row->received_on)<br>Data do recebimento: {{ $data($row->received_on) }} ({{ \App\PrimeiraInfancia\Intake::RECEIPT_METHODS[$batch->receipt_method] }}) @endif
                                <br>Responsável: {{ $entry?->actor_name ?? 'Nome histórico não registrado' }} / {{ \App\PrimeiraInfancia\History::sector($entry?->sector ?? $batch->entry_role) }}
                                <br>Registro em: {{ $momento($entry?->recorded_at ?? $batch->created_at) }}
                            </td></tr>
                        @else
                            <tr><th scope="row">Território</th><td>{{ \App\PrimeiraInfancia\Intake::territoryLabel($row->territory) }}</td></tr>
                            <tr><th scope="row">Situação escolar</th><td>
                                @foreach (\App\PrimeiraInfancia\Followup::SCHOOL_SITUATIONS as $key => $label)
                                    <div>@include('primeira-infancia.print-choice', ['checked' => ($snapshot['school_situation'] ?? null) === $key, 'label' => $label])</div>
                                @endforeach
                            </td></tr>
                            <tr><th scope="row">Providências</th><td>
                                @foreach (\App\PrimeiraInfancia\Followup::FEEDBACK_ACTIONS as $key => $label)
                                    <div>@include('primeira-infancia.print-choice', ['checked' => in_array($key, $snapshot['actions'] ?? [], true), 'label' => $label])</div>
                                @endforeach
                            </td></tr>
                            <tr><th scope="row">Resultado</th><td>
                                @foreach (\App\PrimeiraInfancia\Followup::FEEDBACK_RESULTS as $key => $label)
                                    <div>@include('primeira-infancia.print-choice', ['checked' => ($snapshot['result'] ?? null) === $key, 'label' => $label])
                                        @if ($key === 'outro' && ($snapshot['result'] ?? null) === $key) {{ $snapshot['result_other'] }} @endif
                                    </div>
                                @endforeach
                            </td></tr>
                            <tr><th scope="row">Unidade / demanda</th><td>{{ ($snapshot['unit'] ?? '') ?: 'Não indicada' }}</td></tr>
                            <tr><th scope="row">Observações</th><td>{{ ($snapshot['observation'] ?? '') ?: 'Sem observações' }}</td></tr>
                            @if ($contact)
                                <tr><th scope="row">Contato (apoio)</th><td>{{ $contact['result'] }} / {{ $contact['method'] }} em {{ $data($contact['date']) }}</td></tr>
                            @endif
                            <tr><th scope="row">Responsável</th><td>{{ $snapshot['responsible'] }} / {{ \App\PrimeiraInfancia\History::sector($snapshot['sector'] ?? 'education') }}<br>Data: {{ $momento($item['feedback']->recorded_at) }} | Versão {{ $item['feedback']->version }}</td></tr>
                        @endif
                    </tbody>
                </table>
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
