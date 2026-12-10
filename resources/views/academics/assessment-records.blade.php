@extends('layouts.municipal')

@section('title', 'Parecer e transferências')
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $enrollment->student_id, 'matricula' => $enrollment->id];
    $action = route('school.students.assessment-records.store', $params);
    $latest = $opinions->first();
@endphp

@section('trilha')
    <a href="{{ route('school.students.report-card.show', $params) }}">Boletim escolar</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Parecer e transferências</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Parecer e transferências</h1>
            <p>{{ $enrollment->student->full_name }} · {{ $class->name }} · {{ $year->year }}</p></div>
        <div class="acoes-titulo">
            @if (app(\App\Academics\LessonAccess::class)->canViewOpinions(auth()->user(), $municipality, $school, $class))
                <a class="botao secundario" href="{{ route('school.classes.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id, 'periodo' => $period->id]) }}#matricula-{{ $enrollment->id }}">Pareceres por turma</a>
            @endif
            <a class="botao secundario" href="{{ route('school.students.report-card.show', $params) }}">Voltar ao boletim</a>
        </div>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif

    <section class="folha" aria-labelledby="periodo-avaliacao">
        <div class="folha-cabecalho"><div><h2 id="periodo-avaliacao">Período avaliativo</h2><p>{{ $state['yearClosed'] ? 'Ano encerrado' : ($period->closed_at ? 'Período fechado' : 'Período aberto') }}</p></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('school.students.assessment-records.index', $params) }}" class="notas-filtros">
                <label for="periodo">Período
                    <select id="periodo" name="periodo">
                        @foreach ($periods as $item)<option value="{{ $item->id }}" @selected($item->id === $period->id)>{{ $item->number }}º {{ $item->kind }}</option>@endforeach
                    </select>
                </label>
                <button class="botao secundario" type="submit">Consultar</button>
            </form>
            @include('academics.partials.launch-window')
            @if ($window['closed'])<p class="texto-ajuda">Parecer fechado para autoria. Revisão exige motivo e segundo fator recente.</p>@endif
            @if ($period->closed_at)<p class="texto-ajuda">Recepção de documento externo e equivalência exigem motivo e segundo fator recente.</p>@endif
        </div>
    </section>
    <section class="folha notas-secao" aria-labelledby="titulo-parecer-descritivo">
        <div class="folha-cabecalho"><div><h2 id="titulo-parecer-descritivo">Parecer descritivo</h2><p>Registro pedagógico do período, distinto do parecer reservado do conselho de classe.</p></div></div>
        <div class="folha-corpo politica-avaliacao-form">
            @if (! $hasOpinion)
                <p>A forma de avaliação da etapa não prevê parecer no boletim.</p>
            @endif
            @if ($latest)
                <p class="parecer-texto">{{ $latest->opinion }}</p>
                <p>Versão {{ $latest->revision }} · {{ $latest->created_at->format('d/m/Y H:i') }} · {{ $latest->reviewed_at ? 'Revisado pela coordenação' : 'Revisão opcional pendente' }}</p>
            @else
                <p>Não há parecer registrado neste período.</p>
            @endif
            @if ($hasOpinion && $canAuthor)
                <form class="politica-avaliacao-form" method="POST" action="{{ $action }}">
                    @csrf
                    @include('academics.partials.assessment-record-fields', ['operation' => 'author'])
                    <input type="hidden" name="revision" value="{{ $latest?->revision ?? 0 }}">
                    <label class="rotulo" for="opinion">Parecer (até 4.000 caracteres)
                        <textarea class="entrada" name="opinion" id="opinion" maxlength="4000" rows="8" required>{{ old('opinion', $latest?->opinion) }}</textarea>
                    </label>
                    <div class="formulario-acoes"><button class="botao" type="submit">Registrar nova versão do parecer</button></div>
                </form>
            @endif
            @if ($hasOpinion && $canReview && $latest && ! $latest->reviewed_at)
                <form class="politica-avaliacao-form" method="POST" action="{{ $action }}">
                    @csrf
                    @include('academics.partials.assessment-record-fields', ['operation' => 'review'])
                    <input type="hidden" name="revision" value="{{ $latest->revision }}">
                    @if ($window['closed'])
                        <label class="rotulo" for="review-reason">Motivo da revisão
                            <textarea class="entrada" name="reason" id="review-reason" minlength="10" maxlength="500" rows="2" required></textarea>
                        </label>
                    @endif
                    <div class="formulario-acoes"><button class="botao" type="submit">Registrar revisão da coordenação</button></div>
                </form>
            @endif
            @foreach ($opinions->skip(1) as $previous)
                <details><summary>Versão anterior {{ $previous->revision }} · {{ $previous->created_at->format('d/m/Y') }}</summary><p class="parecer-texto">{{ $previous->opinion }}</p></details>
            @endforeach
        </div>
    </section>

    <section class="folha notas-secao" aria-labelledby="titulo-transferencia-externa">
        <div class="folha-cabecalho"><div><h2 id="titulo-transferencia-externa">Notas recebidas de outra rede</h2><p>Documento de origem preservado, sem conversão automática. A direção decide a equivalência.</p></div></div>
        <div class="folha-corpo politica-avaliacao-form">
            @forelse ($external as $record)
                @php($decision = $record->equivalences->first())
                <div class="politica-avaliacao-form">
                    <h3>{{ $record->component_name }}</h3>
                    @include('academics.partials.external-assessments-print', ['records' => collect([$record])])
                    @foreach ($record->equivalences->skip(1) as $previous)
                        <p class="texto-ajuda">Equivalência anterior {{ $previous->revision }}: {{ $previous->equivalent_grade ?? 'Sem equivalência' }}.</p>
                    @endforeach
                    @if ($canDecide)
                        <form class="politica-avaliacao-form" method="POST" action="{{ $action }}">
                            @csrf
                            @include('academics.partials.assessment-record-fields', ['operation' => 'equivalence'])
                            <input type="hidden" name="external_id" value="{{ $record->id }}">
                            <input type="hidden" name="revision" value="{{ $decision?->revision ?? 0 }}">
                            <label class="rotulo" for="equiv-{{ $record->id }}">Equivalência na política atual (vazio: sem equivalência)
                                @if ($policy['form'] === 'concept')
                                    <select class="entrada" name="equivalent_grade" id="equiv-{{ $record->id }}">
                                        <option value="">Sem equivalência</option>
                                        @foreach ($policy['concepts'] as $concept)<option @selected($decision?->equivalent_grade === $concept)>{{ $concept }}</option>@endforeach
                                    </select>
                                @else
                                    <input class="entrada" name="equivalent_grade" id="equiv-{{ $record->id }}" maxlength="40" value="{{ $decision?->equivalent_grade }}">
                                @endif
                            </label>
                            <label class="rotulo" for="reason-{{ $record->id }}">Motivo da decisão
                                <textarea class="entrada" name="reason" id="reason-{{ $record->id }}" minlength="10" maxlength="500" rows="3" required></textarea>
                            </label>
                            <div class="formulario-acoes"><button class="botao" type="submit">Registrar decisão de equivalência</button></div>
                        </form>
                    @endif
                </div>
            @empty
                <p>Nenhuma nota externa registrada neste período.</p>
            @endforelse
            @if ($canIntake)
                <h3>Registrar documento de origem</h3>
                <form class="politica-avaliacao-form" method="POST" action="{{ $action }}">
                    @csrf
                    @include('academics.partials.assessment-record-fields', ['operation' => 'intake'])
                    <div class="politica-avaliacao-grid">
                        <label class="rotulo" for="component">Componente
                            <select class="entrada" name="component" id="component" required>
                                @foreach ($components->where('active', true) as $component)<option value="{{ $component->id }}">{{ $component->name }}</option>@endforeach
                            </select>
                        </label>
                        <label class="rotulo" for="source-school">Escola de origem<input class="entrada" name="source_school" id="source-school" maxlength="180" required></label>
                        <label class="rotulo" for="source-document">Referência do documento<input class="entrada" name="source_document" id="source-document" maxlength="180" required></label>
                        <label class="rotulo" for="source-grade">Nota ou conceito original<input class="entrada" name="source_grade" id="source-grade" maxlength="40" required></label>
                        <label class="rotulo" for="source-scale">Escala original<input class="entrada" name="source_scale" id="source-scale" maxlength="80" required placeholder="Ex.: 0 a 20"></label>
                    </div>
                    @if ($period->closed_at)
                        <label class="rotulo" for="intake-reason">Motivo da recepção após fechamento
                            <textarea class="entrada" name="reason" id="intake-reason" minlength="10" maxlength="500" rows="3" required></textarea>
                        </label>
                    @endif
                    <div class="formulario-acoes"><button class="botao" type="submit">Registrar nota externa original</button></div>
                </form>
            @endif
        </div>
    </section>
@endsection
