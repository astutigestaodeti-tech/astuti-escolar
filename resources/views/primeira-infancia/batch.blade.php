@extends('layouts.municipal')

@section('title', 'Lote de encaminhamento')

@section('content')
    <div class="folha-titulo"><div><span class="contexto">Primeira infância</span><h1>Lote de {{ \Carbon\Carbon::parse($batch->reference_month)->format('m/Y') }}</h1><p>{{ \App\Support\Plural::de($batch->quantity, 'ficha registrada', 'fichas registradas') }}.</p></div></div>
    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><h2>Prazos do lote</h2></div>
        <div class="folha-corpo">
            <p>Organização até {{ \Carbon\Carbon::parse($batch->preparation_due)->format('d/m/Y') }} (prazo de referência: {{ \App\PrimeiraInfancia\Followup::deadline($batch->preparation_due) }}; execução não registrada). Envio até {{ \Carbon\Carbon::parse($batch->sending_due)->format('d/m/Y') }} ({{ $batch->sent_on ? 'Envio registrado' : \App\PrimeiraInfancia\Followup::deadline($batch->sending_due) }}). Devolutiva até {{ \Carbon\Carbon::parse($batch->feedback_due)->format('d/m/Y') }}. Consulte a situação de cada ficha no painel.</p>
            <p>{{ $batch->entry_role === 'education' ? 'Recebido em' : 'Enviado em' }} {{ \Carbon\Carbon::parse($batch->received_on ?? $batch->sent_on)->format('d/m/Y') }}. @if ($batch->receipt_method) Forma: {{ \App\PrimeiraInfancia\Intake::RECEIPT_METHODS[$batch->receipt_method] }}. @endif Retenção até {{ \Carbon\Carbon::parse($batch->expires_on)->format('d/m/Y') }}.</p>
            @if ($entryAuthor)
                <p>Registrado por {{ $entryAuthor->actor_name }} / {{ \App\PrimeiraInfancia\History::sector($entryAuthor->sector) }} em {{ \App\PrimeiraInfancia\History::dateTime($entryAuthor->recorded_at) }}.</p>
            @endif
            @if ($expired)
                <p>Prazo de retenção encerrado. A consulta individual está indisponível.</p>
            @elseif ($role === 'social')
                <p>Encaminhamento recebido. A Educação confere as fichas. As informações escolares não estão disponíveis neste perfil; as devolutivas registradas estão disponíveis abaixo.</p>
            @endif
        </div>
    </section>
    @if (! $expired)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Documentos do lote</h2></div>
            <div class="folha-corpo">
                <p>Impressão sem envio automático. A devolutiva inclui somente versões registradas.</p>
                @if ($role === 'education')
                    <p><a class="botao secundario" href="{{ route('primeira-infancia.print.batch', ['municipio' => $municipality->slug, 'lote' => $batch->id, 'tipo' => 'encaminhamento']) }}">Anexo I - Fichas</a></p>
                    <p><a class="botao secundario" href="{{ route('primeira-infancia.print.batch', ['municipio' => $municipality->slug, 'lote' => $batch->id, 'tipo' => 'quadro']) }}">Anexo III - Quadro de acompanhamento</a></p>
                @endif
                @if ($role === 'education' || count($feedbacks) > 0)
                    <p><a class="botao secundario" href="{{ route('primeira-infancia.print.batch', ['municipio' => $municipality->slug, 'lote' => $batch->id, 'tipo' => 'devolutiva']) }}">Anexo II - Devolutivas registradas</a></p>
                @endif
                @foreach ($feedbacks as $item)
                    <p><a href="{{ route('primeira-infancia.print.referral', ['municipio' => $municipality->slug, 'ficha' => $item->id, 'tipo' => 'devolutiva']) }}">Devolutiva {{ $item->protocol }}</a></p>
                @endforeach
            </div>
        </section>
    @endif
    @if ($referrals !== null)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Conferir fichas</h2><p>Abra uma ficha para revisar as sugestões. Nenhuma delas é uma decisão automática.</p></div></div>
            @if ($referrals->isEmpty())
                <div class="folha-corpo"><p>Nenhuma ficha disponível.</p></div>
            @else
                <div class="rolagem">
                    <table class="tabela">
                        <thead><tr><th>Protocolo</th><th>Criança</th><th>Faixa</th><th>Território</th><th>Situação registrada</th><th>Conferência</th></tr></thead>
                        <tbody>
                            @foreach ($referrals as $referral)
                                <tr>
                                    <td>{{ $referral->protocol }}</td><td>{{ $referral->name }}</td>
                                    <td>{{ $referral->age_band === 'creche' ? 'Creche' : 'Pré-escola' }}</td>
                                    <td>{{ \App\PrimeiraInfancia\Intake::territoryLabel($referral->territory) }}</td>
                                    <td>{{ \App\PrimeiraInfancia\Records::STATUSES[$referral->status] ?? 'A verificar' }}</td>
                                    <td><a class="botao secundario" href="{{ route('primeira-infancia.show', ['municipio' => $municipality->slug, 'ficha' => $referral->id]) }}">Conferir</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="folha-corpo">@include('primeira-infancia.pagination', ['pages' => $referrals])</div>
            @endif
        </section>
    @endif
    <a class="botao" href="{{ route('primeira-infancia.create', ['municipio' => $municipality->slug]) }}">Registrar outro lote</a>
    <a class="botao secundario" href="{{ route('primeira-infancia.index', ['municipio' => $municipality->slug]) }}">Voltar aos lotes</a>
@endsection
