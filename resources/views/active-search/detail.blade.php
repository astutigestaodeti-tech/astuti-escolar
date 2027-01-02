@extends('layouts.municipal')
@section('title', 'Ficha de busca ativa')
@section('body-class', 'pagina-busca-ativa')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/busca-ativa.css') }}?v={{ filemtime(public_path('css/busca-ativa.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'matricula' => $entry->id];
    $statuses = \App\Models\Tenant\ActiveSearchCase::STATUSES;
    $reasons = \App\Models\Tenant\ActiveSearchCase::REASONS;
    $channels = \App\Models\Tenant\ActiveSearchContact::CHANNELS;
    $outcomes = \App\Models\Tenant\ActiveSearchContact::OUTCOMES;
@endphp
@section('content')
    <div class="folha-titulo"><div><span class="contexto">Acesso restrito - {{ $school->name }}</span><h1>Ficha de busca ativa</h1><p>{{ $entry->student->full_name }} | {{ $entry->schoolYear->year }} | {{ $entry->schoolClass?->name }}</p></div></div>
    <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.episodes.show', [...$params, 'aluno' => $entry->student_id]) }}">Episódios de busca ativa</a></div>
    @if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Frequência e situação</h2><p>Triagem, sem presumir abandono. Dados familiares são restritos.</p></div></div>
        <div class="folha-corpo">
            @if($summary)
                <p>Faltas não justificadas no ano letivo: <strong>{{ $summary['absences'] }}</strong>. Faltas justificadas: {{ $summary['justified'] }}. Sequência atual: {{ $summary['streak'] }}. Frequência mensal: {{ $summary['monthly'] === null ? 'Sem chamada' : number_format($summary['monthly'], 2, ',', '.').'%' }}.</p>
                @include('active-search.alert-layers', ['summary' => $summary])
            @endif
            <p>Situação: <strong>{{ $case ? $statuses[$case->status] : 'Sem caso aberto' }}</strong>@if($case) | Abertura: {{ $case->opened_at->format('d/m/Y') }}@endif.</p>
            <form method="POST" action="{{ route('school.active-search.save', $params) }}" class="busca-ativa-form">
                @csrf
                <label>Situação <select name="situacao" class="entrada" required>
                    @if($case?->status === 'referred')<option value="referred" selected>Encaminhado</option>@endif
                    <option value="open" @selected(!$case || $case->status === 'open')>Aberto</option>
                    @if($case && (($summary['regular_return'] ?? false) || in_array($case->status, ['returned', 'closed'], true)))<option value="returned" @selected($case->status === 'returned')>Retornou</option><option value="closed" @selected($case->status === 'closed')>Encerrado</option>@endif
                </select></label>
                <label>Motivo informado (opcional) <select name="motivo" class="entrada"><option value="">Não informado</option>@foreach($reasons as $key => $label)<option value="{{ $key }}" @selected(old('motivo', $case?->reason_category) === $key)>{{ $label }}</option>@endforeach</select></label>
                @if($case && ($summary['regular_return'] ?? false))
                    <label>Motivo de encerramento <select class="entrada" name="encerramento"><option value="">Selecione</option><option value="regular_return">Retorno regular comprovado</option></select></label>
                @endif
                <button type="submit" class="botao">{{ $case ? 'Salvar ficha' : 'Abrir caso' }}</button>
            </form>
            <p class="texto-ajuda">Não registre laudos, diagnósticos ou relatos pessoais. A situação encaminhado é registrada na emissão do documento. A revogação invalida o papel; a equipe deve atualizar a situação do caso separadamente.</p>
        </div>
    </section>
    @if ($canReferTeam)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Equipe multiprofissional</h2><p>Abrir pedido para Serviço Social, sem copiar motivos ou contatos.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('school.team.active-search', $params) }}" class="busca-ativa-form">
                    @csrf
                    <button class="botao secundario" type="submit">Encaminhar à assistente social</button>
                </form>
            </div>
        </section>
    @endif
    @if($entry->status === 'active' && $case?->status !== 'closed' && ($case || ($summary['requires_review'] ?? false)))
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Registrar contato com a família</h2><p>Somente responsável autorizado, data, meio e resultado em categorias fechadas. Nenhuma mensagem é enviada.</p></div></div>
            <div class="folha-corpo">
                @if($recipients->isNotEmpty())
                    <form method="POST" action="{{ route('school.active-search.contact', $params) }}" class="busca-ativa-form">
                        @csrf
                        <input type="hidden" name="operacao" value="{{ old('operacao', (string) \Illuminate\Support\Str::uuid()) }}">
                        <label>Responsável autorizado <select name="responsavel" class="entrada" required><option value="">Selecione</option>@foreach($recipients as $recipient)<option value="{{ $recipient->guardian_id }}" @selected(old('responsavel') === $recipient->guardian_id)>{{ $recipient->guardian->full_name }}</option>@endforeach</select></label>
                        <label>Data <input name="data" class="entrada" type="date" max="{{ today()->toDateString() }}" value="{{ old('data', today()->toDateString()) }}" required></label>
                        <label>Meio <select name="meio" class="entrada" required>@foreach(\App\Attendance\AttendanceCommunication::CHANNELS as $key => $label)<option value="{{ $key }}" @selected(old('meio') === $key)>{{ $label }}</option>@endforeach</select></label>
                        <label>Resultado <select name="resultado" class="entrada" required>@foreach(\App\Attendance\AttendanceCommunication::OUTCOMES as $key => $label)<option value="{{ $key }}" @selected(old('resultado') === $key)>{{ $label }}</option>@endforeach</select></label>
                        <button type="submit" class="botao">Registrar contato</button>
                    </form>
                @else
                    <p>Nenhum responsável autorizado disponível. Confira os responsáveis e as restrições com a equipe responsável.</p>
                @endif
            </div>
        </section>
    @endif
    @if($case)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Histórico de contatos</h2><p>Registros preservados para acompanhar a busca ativa.</p></div></div>
            <div class="rolagem busca-ativa-rolagem"><table class="tabela busca-ativa-tabela">
                <thead><tr><th scope="col">Data</th><th scope="col">Meio</th><th scope="col">Resultado</th></tr></thead>
                <tbody>@forelse($contacts as $contact)<tr><td>{{ $contact->contact_date->format('d/m/Y') }}</td><td>{{ $channels[$contact->channel] }}</td><td>{{ $outcomes[$contact->outcome] }}</td></tr>@empty<tr><td colspan="3">Nenhum contato registrado.</td></tr>@endforelse</tbody>
            </table></div>
        </section>
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Comunicação ao Conselho Tutelar</h2><p>Duas bases independentes: ECA, art. 56, II, pela busca ativa; LDB, art. 12, VIII, pelo gatilho legal de faltas.</p></div></div>
        <div class="folha-corpo">
            <h3>Encaminhamento pela busca ativa (ECA, art. 56, II)</h3>
            @if($canIssueLegal && $case && in_array($case->status, ['open', 'referred'], true) && $contacts->isNotEmpty() && (($summary['absences'] ?? 0) + ($summary['justified'] ?? 0) > 0))
                <form method="POST" action="{{ route('school.active-search.issue', $params) }}" class="busca-ativa-confirmar">
                    @csrf
                    <label><input type="checkbox" name="confirmar" value="1" required> Confirmo que foram conferidas as faltas reiteradas injustificadas ou a evasão e esgotados os recursos escolares, inclusive as tentativas com a família.</label>
                    <button type="submit" class="botao">Emitir encaminhamento pela busca ativa (ECA)</button>
                </form>
            @else
                <p>Requer caso em acompanhamento, faltas registradas, tentativas com a família e confirmação da direção.</p>
            @endif
            <h3>Comunicação de frequência (LDB, art. 12, VIII)</h3>
            <p>A emissão não depende de tentativa anterior com a família.</p>
            @if($canIssueLegal && ($summary['legal_trigger'] ?? false) && !$documents->contains(fn ($document) => $document->legal_trigger_key !== null))
                <form method="POST" action="{{ route('school.active-search.issue-legal', $params) }}" class="busca-ativa-confirmar">
                    @csrf
                    <label><input type="checkbox" name="confirmar" value="1" required> Confirmo a conferência das faltas registradas e do gatilho legal.</label>
                    <button type="submit" class="botao">Emitir ofício ao Conselho Tutelar</button>
                </form>
            @elseif(!($summary['legal_trigger'] ?? false))
                <p>Sem gatilho legal ativo e conferido para nova emissão.</p>
            @endif
            <p class="texto-ajuda">Emissão, envio e recibo são etapas distintas. A unidade deve encaminhar o ofício por canal institucional protegido. Nenhum envio automático.</p>
            @foreach($documents as $document)
                <p><a href="{{ route('school.active-search.document', [...$params, 'documento' => $document->id]) }}">{{ $document->legal_trigger_key ? 'Ofício (LDB)' : 'Encaminhamento (ECA)' }} de {{ $document->issued_at->format('d/m/Y H:i') }}</a>{{ $document->revoked_at ? ' (revogado)' : '' }}</p>
            @endforeach
        </div>
    </section>
@endsection
