@extends('layouts.municipal')

@section('title', 'Correções administrativas de matrículas')

@section('trilha')
    <a href="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Matrículas de {{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Correções administrativas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Direção e gestão autorizada</span><h1>Correções administrativas de matrículas</h1><p>{{ $school->name }}. Apenas para erro comprovado, com justificativa e segundo fator recente.</p></div>
    </div>
    <div class="nota"><x-icon name="info" /><div><strong>Retorno real não é correção</strong><p>Depois de saída da rede, abandono ou transferência, <a href="{{ route('school.enrollments.ingress.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">matricule o aluno já cadastrado</a> criando uma nova matrícula. A restauração abaixo corrige somente arquivamento indevido de matrícula ativa.</p>@if ($canCorrectDeath)<p>Óbito lançado por erro: a direção encerra o registro como corrigido, sem reativá-lo. A data anterior e a auditoria permanecem.</p>@endif</div></div>
    @if (session('status'))
        <div class="status-sucesso" role="status"><x-icon name="info" :size="18" /> {{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="nota" role="alert"><x-icon name="alerta" /><div>@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div></div>
    @endif

    @forelse ($entries as $entry)
        @php
            $archived = $entry->trashed();
            $corrected = $entry->status === \App\Models\Tenant\StudentEnrollment::CORRECTED_DEATH;
            $parentsAvailable = $entry->student !== null && ! $entry->student->trashed()
                && $entry->schoolYear !== null && ! $entry->schoolYear->trashed()
                && (! $archived || (in_array($entry->schoolYear->status, ['active', 'planned'], true)
                    && ($entry->school_class_id === null || ($entry->schoolClass !== null && ! $entry->schoolClass->trashed()
                        && in_array($entry->schoolClass->status, ['active', 'planned'], true)
                        && $entry->schoolClass->school_id === $entry->school_id && $entry->schoolClass->school_year_id === $entry->school_year_id))));
            $action = $archived ? 'restore' : 'death';
        @endphp
        <section class="folha" aria-labelledby="correcao-{{ $loop->index }}">
            <div class="folha-cabecalho"><div><h2 id="correcao-{{ $loop->index }}">{{ $entry->student?->full_name ?? 'Aluno indisponível' }}</h2><p>Ano letivo {{ $entry->schoolYear?->year ?? 'não informado' }} · Início {{ $entry->started_at?->format('d/m/Y') ?? 'não informado' }}</p></div></div>
            <div class="folha-corpo">
                @if ($corrected)
                    <p>Encerramento administrativo (óbito corrigido). Saída preservada: {{ $entry->ended_at?->format('d/m/Y') ?? 'não informada' }}. Não foi criada nova matrícula.</p>
                @elseif (! $parentsAvailable)
                    <p>Registros vinculados indisponíveis. Confira aluno, ano letivo e turma antes da correção. Não haverá restauração automática de registros pais.</p>
                @elseif (! $archived && $entry->ended_at === null)
                    <p>Encerramento sem data informada. É necessária conferência antes da correção.</p>
                @else
                    <p><strong>{{ $archived ? 'Matrícula ativa arquivada' : 'Óbito registrado' }}</strong> @if (! $archived) · Saída {{ $entry->ended_at?->format('d/m/Y') }} @endif</p>
                    <form method="POST" action="{{ route('school.enrollments.corrections.store', ['municipio' => $municipality->slug, 'escola' => $school->id, 'matricula' => $entry->id]) }}">
                        @csrf
                        <input type="hidden" name="acao" value="{{ $action }}">
                        <input type="hidden" name="versao" value="{{ $entry->row_token }}">
                        <div class="formulario-campo largo">
                            <label class="rotulo" for="motivo-{{ $loop->index }}">Justificativa administrativa (15 a 1000 caracteres)</label>
                            <textarea class="entrada" id="motivo-{{ $loop->index }}" name="motivo" minlength="15" maxlength="1000" rows="3" required></textarea>
                            <p>Descreva a conferência do erro, sem informações médicas ou documentos pessoais.</p>
                        </div>
                        <label class="confirmacao">
                            <input type="checkbox" name="confirmar" value="1" required>
                            <span>Conferi o erro administrativo e confirmo {{ $archived ? 'a restauração técnica da matrícula original' : 'a correção do óbito, sem reativar a matrícula' }}.</span>
                        </label>
                        <div class="formulario-acoes"><button class="botao" type="submit">{{ $archived ? 'Restaurar matrícula' : 'Corrigir óbito lançado por erro' }}</button></div>
                    </form>
                @endif
            </div>
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhuma matrícula disponível para correção neste escopo.</p></div></section>
    @endforelse
    {{ $entries->links('pagination.astuti', ['rotulo' => 'Páginas de correções administrativas']) }}
@endsection
