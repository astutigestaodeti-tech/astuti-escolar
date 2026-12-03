@extends('layouts.municipal')

@section('title', 'Selecionar vínculo do boletim')
@section('body-class', 'pagina-boletim')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $studentParams = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('school.students.show', $studentParams) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Selecionar vínculo do boletim</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Boletim escolar</h1>
            <p>{{ $student->full_name }} · {{ $school->name }}</p></div>
    </div>
    <section class="folha" aria-labelledby="titulo-selecao-boletim">
        <div class="folha-cabecalho"><div><h2 id="titulo-selecao-boletim">Escolha o vínculo e o ano letivo</h2>
            <p>Referência: {{ $reference->label() }} · {{ $reference->year?->year ?? 'não definido' }}. A seleção evita abrir automaticamente um ano em planejamento.</p></div></div>
        <div class="folha-corpo politica-avaliacao-form">
            <form method="GET" action="{{ route('school.students.report-card.show', $studentParams) }}" class="notas-filtros">
                <label for="matricula-boletim">Vínculo e ano letivo
                    <select id="matricula-boletim" name="matricula" required>
                        @foreach ($reportEnrollments as $candidate)
                            <option value="{{ $candidate->id }}">{{ $candidate->schoolYear->year }} · {{ $candidate->schoolClass->name }}</option>
                        @endforeach
                    </select>
                </label>
                <button class="botao" type="submit">Abrir boletim</button>
            </form>
        </div>
    </section>
@endsection
