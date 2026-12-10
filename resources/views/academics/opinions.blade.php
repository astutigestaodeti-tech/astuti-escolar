@extends('layouts.municipal')

@section('title', 'Pareceres da turma '.$class->name)
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
@endphp

@section('trilha')
    <a href="{{ route('school.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Pareceres por turma</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">{{ $class->name }}</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Pareceres da turma {{ $class->name }}</h1><p>{{ $school->name }} · {{ $year->year }}</p></div>
        <div class="acoes-titulo">
            <a class="botao secundario" href="{{ route('school.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Trocar de turma</a>
            @if ($period && $completed > 0)
                <a class="botao secundario" href="{{ route('school.classes.opinions.index', [...$params, 'periodo' => $period->id, 'imprimir' => 1]) }}">Imprimir pareceres A4</a>
            @endif
        </div>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Período avaliativo</h2><p>{{ $period?->closed_at ? 'Período fechado' : ($period ? 'Período aberto' : 'Sem período cadastrado') }}</p></div></div>
        <div class="folha-corpo">
            <form class="notas-filtros" method="GET" action="{{ route('school.classes.opinions.index', $params) }}">
                <label for="periodo">Período<select id="periodo" name="periodo">
                    @foreach ($periods as $item)<option value="{{ $item->id }}" @selected($item->id === $period?->id)>{{ $item->number }}º {{ $item->kind }}</option>@endforeach
                </select></label>
                <label for="sem-parecer"><input type="checkbox" id="sem-parecer" name="sem_parecer" value="1" @checked($missingOnly)> Somente sem parecer</label>
                <button type="submit" class="botao secundario">Consultar</button>
            </form>
            @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
            @if (! $hasOpinion)
                <p>A política da etapa não prevê parecer descritivo.</p>
            @elseif (! $period)
                <p>Cadastre os períodos avaliativos antes de registrar pareceres.</p>
            @else
                <p><strong>{{ $completed }} de {{ $total }} com parecer</strong></p>
                @if ($period->closed_at)<p class="texto-ajuda">Período fechado para autoria. A revisão da coordenação exige motivo e segundo fator recente.</p>@endif
            @endif
        </div>
    </section>
    @if ($hasOpinion && $period)
        @forelse ($rows as $row)
            @php
                $entry = $row['entry'];
                $latest = $row['latest'];
            @endphp
            <section class="folha notas-secao" id="matricula-{{ $entry->id }}" aria-labelledby="nome-{{ $entry->id }}">
                <div class="folha-cabecalho"><div><h2 id="nome-{{ $entry->id }}">{{ $entry->student->full_name }}</h2>
                    <p>{{ $latest ? 'Parecer vigente - versão '.$latest->revision.' · '.$latest->created_at->format('d/m/Y H:i') : 'Sem parecer' }}{{ $period->closed_at ? ' · Período fechado' : '' }}</p></div></div>
                <div class="folha-corpo politica-avaliacao-form">
                    @if ($latest)<p class="parecer-texto">{{ $latest->opinion }}</p><p>{{ $latest->reviewed_at ? 'Revisado pela coordenação' : 'Revisão opcional pendente' }}</p>@endif
                    <a href="{{ route('school.students.assessment-records.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $entry->student_id, 'matricula' => $entry->id, 'periodo' => $period->id]) }}">Registro individual e histórico</a>
                    @if ($canAuthor)
                        <form class="politica-avaliacao-form" method="POST" action="{{ route('school.classes.opinions.store', $params) }}">
                            @csrf
                            @include('academics.partials.opinions-fields', ['operation' => 'author'])
                            <label class="rotulo" for="opinion-{{ $entry->id }}">Parecer (até 4.000 caracteres)
                                <textarea class="entrada" id="opinion-{{ $entry->id }}" name="opinion" rows="6" maxlength="4000" required>{{ $latest?->opinion }}</textarea>
                            </label>
                            <p class="texto-ajuda">Use linguagem pedagógica, sem CID ou conteúdo clínico.</p>
                            <div class="formulario-acoes"><button type="submit" class="botao">Registrar nova versão do parecer</button></div>
                        </form>
                    @endif
                    @if ($canReview && $latest && ! $latest->reviewed_at && $latest->school_class_id === $class->id)
                        <form class="politica-avaliacao-form" method="POST" action="{{ route('school.classes.opinions.store', $params) }}">
                            @csrf
                            @include('academics.partials.opinions-fields', ['operation' => 'review'])
                            @if ($period->closed_at)
                                <label class="rotulo" for="reason-{{ $entry->id }}">Motivo da revisão
                                    <textarea class="entrada" id="reason-{{ $entry->id }}" name="reason" rows="3" minlength="10" maxlength="500" required></textarea>
                                </label>
                            @endif
                            <div class="formulario-acoes"><button class="botao" type="submit">Registrar revisão da coordenação</button></div>
                        </form>
                    @endif
                </div>
            </section>
        @empty
            <section class="folha"><div class="folha-corpo"><p>{{ $missingOnly ? 'Nenhum aluno elegível sem parecer.' : 'Nenhuma matrícula ativa elegível nesta turma.' }}</p></div></section>
        @endforelse
    @endif
@endsection
