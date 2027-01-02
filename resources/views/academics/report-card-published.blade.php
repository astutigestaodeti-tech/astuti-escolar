@extends('layouts.documento')

@section('documento-classe', 'pagina-boletim')

@section('title', 'Boletim publicado')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush
@php
    $studentParams = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp
@php
    $voltarDocumento = route('school.students.show', $studentParams);
    $identificacaoDocumento = ['Ano letivo' => $content['year'], 'Turma' => $content['class'], 'Período' => $content['through']];
@endphp

@section('documento-timbre')
    <x-documento.timbre :municipality="$municipality" :school-name="$content['school']" :school-inep="$school->inep_code" />
@endsection
@section('documento-acoes-extra')
    @include('academics.partials.report-card-year-picker')
@endsection

@section('content')
    @include('academics.partials.report-card-published-body', ['content' => $content, 'publication' => $publication, 'superseded' => $superseded])
@endsection
@section('documento-controles')
    <div class="folha"><div class="folha-corpo">
@include('academics.partials.report-publication-navigation')
    
    </div></div>
@endsection
