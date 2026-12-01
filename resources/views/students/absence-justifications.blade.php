@extends('layouts.municipal')

@section('title', 'Justificativas de falta')

@php
    use App\Attendance\AbsenceJustifications;
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">{{ $school->name }}</span><h1>Justificativas de falta</h1><p>{{ $student->full_name }}. Somente protocolo e conferência; o documento permanece na escola.</p></div>
        <a class="botao secundario" href="{{ route('school.students.show', $params) }}">Ficha do aluno</a>
    </div>
    @if ($errors->any())
        <section class="folha"><div class="folha-corpo"><p class="status-erro" role="alert">Confira os campos e tente novamente.</p><ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div></section>
    @endif
    @if ($canRegister)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Receber documento</h2></div>
            <div class="folha-corpo">
                <p class="texto-ajuda">Não informe CID, diagnóstico, texto clínico ou dados do documento além do protocolo. Justificar não é abonar: J continua falta.</p>
                <form method="POST" action="{{ route('school.students.justifications.store', $params) }}" class="politica-avaliacao-form">
                    @csrf
                    <label for="just-vinculo">Vínculo</label>
                    <select class="entrada" id="just-vinculo" name="enrollment" required>
                        @foreach ($entries as $entry)
                            <option value="{{ $entry->id }}">{{ $entry->schoolYear?->year }} - {{ $entry->schoolClass?->name }}</option>
                        @endforeach
                    </select>
                    <label for="just-inicio">Início das faltas</label><input class="entrada" id="just-inicio" type="date" name="starts_on" required value="{{ old('starts_on') }}">
                    <label for="just-fim">Fim das faltas</label><input class="entrada" id="just-fim" type="date" name="ends_on" required value="{{ old('ends_on') }}">
                    <label for="just-tipo">Tipo de documento</label>
                    <select class="entrada" id="just-tipo" name="document_type" required>
                        @foreach (AbsenceJustifications::TYPES as $key => $name)
                            <option value="{{ $key }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    <label for="just-protocolo">Número do protocolo</label><input class="entrada" id="just-protocolo" name="protocol" maxlength="40" required autocomplete="off">
                    <label for="just-recebido">Data de recebimento</label><input class="entrada" id="just-recebido" type="date" name="received_on" required value="{{ today()->toDateString() }}">
                    <div class="formulario-acoes"><button class="botao" type="submit">Registrar recebimento</button></div>
                </form>
            </div>
        </section>
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><h2>Protocolos e revisões</h2></div>
        <div class="folha-corpo">
            @forelse ($items as $item)
                @php($history = $revisions->get($item->id, collect()))
                @php($current = $history->first())
                <article>
                    <h3>{{ $item->protocol }} - {{ AbsenceJustifications::TYPES[$item->document_type] }}</h3>
                    <p>{{ \Illuminate\Support\Carbon::parse($item->starts_on)->format('d/m/Y') }} a {{ \Illuminate\Support\Carbon::parse($item->ends_on)->format('d/m/Y') }}. Recebimento: {{ \Illuminate\Support\Carbon::parse($item->received_on)->format('d/m/Y') }}. {{ AbsenceJustifications::STATES[$current->status] }}. Recebido por {{ $authors->get($item->received_by, 'Servidor identificado na auditoria') }}.</p>
                    <details><summary>Revisões ({{ $history->count() }})</summary>
                        @foreach ($history as $rev)
                            <p>Versão {{ $rev->version }} - {{ AbsenceJustifications::STATES[$rev->status] }}, {{ \Illuminate\Support\Carbon::parse($rev->created_at)->format('d/m/Y H:i') }}, por {{ $authors->get($rev->author_id, 'Servidor identificado na auditoria') }}. @if ($rev->refusal_reason) {{ AbsenceJustifications::REFUSALS[$rev->refusal_reason] }} @endif</p>
                        @endforeach
                    </details>
                    @if ($current->status !== 'refused' && ($canRegister || $canCorrectClosed))
                        <form method="POST" action="{{ route('school.students.justifications.decide', [...$params, 'justificativa' => $item->id]) }}" class="politica-avaliacao-form">
                            @csrf
                            <input type="hidden" name="version" value="{{ $current->version }}">
                            <label for="decisao-{{ $item->id }}">Decisão</label>
                            <select class="entrada" id="decisao-{{ $item->id }}" name="status">
                                @if ($current->status === 'received')<option value="confirmed">Conferir</option>@endif
                                <option value="refused">Recusar / revogar</option>
                            </select>
                            <label for="recusa-{{ $item->id }}">Motivo de recusa ou revogação</label>
                            <select class="entrada" id="recusa-{{ $item->id }}" name="refusal_reason"><option value="">Não se aplica</option>
                                @foreach (AbsenceJustifications::REFUSALS as $key => $name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
                            </select>
                            @if ($canCorrectClosed)
                                <label for="fechado-{{ $item->id }}">Motivo administrativo (período fechado, exige 2FA recente)</label>
                                <select class="entrada" id="fechado-{{ $item->id }}" name="closed_reason"><option value="">Não se aplica</option>
                                    @foreach (AbsenceJustifications::CLOSED as $key => $name)<option value="{{ $key }}">{{ $name }}</option>@endforeach
                                </select>
                            @endif
                            <div class="formulario-acoes"><button class="botao secundario" type="submit">Registrar decisão</button></div>
                        </form>
                    @endif
                </article>
            @empty
                <p>Nenhuma justificativa registrada.</p>
            @endforelse
        </div>
    </section>
@endsection
