@extends('layouts.municipal')
@section('timbre-proprio', '1')
@section('title', $document->legal_trigger_key ? 'Ofício ao Conselho Tutelar' : 'Encaminhamento ao Conselho Tutelar')
@section('body-class', 'impressao-declaracao pagina-busca-ativa')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/busca-ativa.css') }}?v={{ filemtime(public_path('css/busca-ativa.css')) }}">
@endpush
@php
    $legal = $document->legal_trigger_key !== null;
    $summary = $document->referral_snapshot['summary'];
    $contacts = $document->referral_snapshot['contacts'];
    $channels = \App\Models\Tenant\ActiveSearchContact::CHANNELS;
    $outcomes = \App\Models\Tenant\ActiveSearchContact::OUTCOMES;
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'matricula' => $entry->id];
@endphp
@section('content')
    <div class="folha-titulo declaracao-acoes"><div><span class="contexto">Documento restrito</span><h1>{{ $legal ? 'Ofício ao Conselho Tutelar' : 'Encaminhamento ao Conselho Tutelar' }}</h1><p>Imprima em A4, colha a assinatura da direção e encaminhe por canal institucional protegido.</p></div><button type="button" class="botao" data-action="print-declaration">Imprimir</button></div>
    @if(session('status'))<div class="status-sucesso declaracao-acoes" role="status">{{ session('status') }}</div>@endif
    <section class="folha declaracao-papel" data-fundamento="{{ $legal ? 'ldb_12_viii' : 'eca_56_ii' }}">
        <div class="folha-corpo">
            <x-documento.timbre :municipality="$municipality" :municipality-name="$document->snapshot_municipality_name"
                :school-name="$document->snapshot_school_name" :school-inep="$school->inep_code" />
            <h2 class="declaracao-titulo">{{ $legal ? 'Ofício ao Conselho Tutelar' : 'Encaminhamento ao Conselho Tutelar' }}</h2>
            @if($document->revoked_at)<p class="declaracao-revogada">DOCUMENTO REVOGADO - sem validade</p>@endif
            @if($legal)
                <p>Ao Conselho Tutelar. Fundamento: LDB, art. 12, VIII. Comunicação de frequência escolar por faltas acima do limite legal.</p>
                <p>Estudante: <strong>{{ $document->snapshot_student_name }}</strong>. Escola: {{ $document->snapshot_school_name }}. Ano letivo: {{ $document->snapshot_school_year }}.</p>
                <p>Período: {{ \Illuminate\Support\Carbon::parse($summary['period_start'])->format('d/m/Y') }} a {{ \Illuminate\Support\Carbon::parse($summary['period_end'])->format('d/m/Y') }}. Total de faltas: {{ $summary['absences_total'] }}. Dias letivos previstos no ano: {{ $summary['school_days'] }}. Dias letivos transcorridos: {{ $summary['expected_days'] }}. Dias com marca registrada: {{ $summary['registered_days'] }}.</p>
            @else
            <p>Fundamento: ECA, art. 56, II. Encaminhamento pela busca ativa, após conferência da direção sobre o esgotamento dos recursos escolares.</p>
            <p>Documento de acesso restrito, para avaliação e providências de proteção da frequência escolar. Estudante: <strong>{{ $document->snapshot_student_name }}</strong>. Ano letivo: {{ $document->snapshot_school_year }}. Turma: {{ $document->snapshot_class_name ?? 'Não informada' }}.</p>
            <p>Faltas não justificadas no período: {{ $summary['absences'] }}. Justificadas: {{ $summary['justified'] }}. Sequência de faltas não justificadas: {{ $summary['streak'] }}. Frequência no mês de referência ({{ $summary['month'] ?? 'não informado' }}): {{ $summary['monthly'] === null ? 'Sem chamada' : number_format($summary['monthly'], 2, ',', '.').'%' }}.</p>
            @endif
            <h3>Providências de contato com a família</h3>
            @if($contacts === [])<p>Não há tentativa registrada até a emissão. O gatilho legal independe da busca ativa.</p>@endif
            <div class="rolagem busca-ativa-rolagem"><table class="tabela busca-ativa-tabela">
                <thead><tr><th scope="col">Data</th><th scope="col">Meio</th><th scope="col">Resultado</th></tr></thead>
                <tbody>@foreach($contacts as $contact)<tr><td>{{ \Illuminate\Support\Carbon::parse($contact['date'])->format('d/m/Y') }}</td><td>{{ $channels[$contact['channel']] }}</td><td>{{ $legal ? (\App\Attendance\AttendanceCommunication::OUTCOMES[$contact['outcome']] ?? $outcomes[$contact['outcome']]) : $outcomes[$contact['outcome']] }}</td></tr>@endforeach</tbody>
            </table></div>
            <p>Solicita-se a avaliação das providências pertinentes, sem caracterização automática de abandono ou responsabilização familiar.</p>
            <p class="declaracao-data">{{ $document->issued_at->format('d/m/Y') }}.</p>
            <div class="declaracao-assinatura"><span>Assinatura da direção</span></div>
            <footer class="declaracao-rodape"><div class="declaracao-verificacao"><strong>Verificação de autenticidade</strong><p>Código: {{ $document->verification_code }}</p><p>Endereço: <span class="declaracao-url">{{ $verificationUrl }}</span></p></div><div class="declaracao-qr">{!! $qrSvg !!}</div></footer>
            <x-documento.rodape :municipality="$municipality" :school="$school" />
        </div>
    </section>
    @if($legal && !$document->revoked_at)
        <section class="folha declaracao-acoes">
            <div class="folha-cabecalho"><div><h2>Registro de envio e recibo</h2><p>Registre somente providências já realizadas. Dados de protocolo não saem no ofício.</p></div></div>
            <div class="folha-corpo">
                @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
                @if($document->sent_on)<p>Envio registrado: {{ $document->sent_on->format('d/m/Y') }}.</p>@else
                    <form method="POST" action="{{ route('school.active-search.delivery', [...$params, 'documento' => $document->id]) }}" class="busca-ativa-form">
                        @csrf
                        <input type="hidden" name="etapa" value="sent">
                        <label>Data do envio <input class="entrada" type="date" name="data" value="{{ old('data', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></label>
                        <button class="botao" type="submit">Registrar envio</button>
                    </form>
                @endif
                @if($document->received_on)<p>Recibo: {{ $document->received_on->format('d/m/Y') }}. Protocolo: {{ $document->receipt_protocol }}.</p>@elseif($document->sent_on)
                    <form method="POST" action="{{ route('school.active-search.delivery', [...$params, 'documento' => $document->id]) }}" class="busca-ativa-form">
                        @csrf
                        <input type="hidden" name="etapa" value="received">
                        <label>Data do recibo <input class="entrada" type="date" name="data" value="{{ old('data', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></label>
                        <label>Número de protocolo <input class="entrada" name="protocolo" maxlength="64" value="{{ old('protocolo') }}" required></label>
                        <button class="botao" type="submit">Registrar recibo</button>
                    </form>
                @endif
            </div>
        </section>
    @endif
    @if(!$document->revoked_at && (!$legal || ($canIssueLegal && !$document->sent_on)))
        <section class="folha declaracao-acoes">
            <div class="folha-cabecalho"><div><h2>Revogar encaminhamento</h2><p>O documento permanece no histórico, marcado como inválido.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('school.active-search.revoke', [...$params, 'documento' => $document->id]) }}" class="busca-ativa-confirmar">
                    @csrf
                    <label><input type="checkbox" name="confirmar" value="1" required> Confirmo a revogação do documento.</label>
                    <button type="submit" class="botao secundario">Revogar documento</button>
                </form>
            </div>
        </section>
    @endif
    <script type="module" src="{{ asset('js/declaracao-imprimir.js') }}"></script>
@endsection
