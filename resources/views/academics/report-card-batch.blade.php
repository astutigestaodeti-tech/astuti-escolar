@extends('layouts.documento')

@section('documento-classe', 'pagina-boletim')

@section('title')Boletins da turma {{ $class->name }}@endsection
@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $perfil = \App\Models\Tenant\InstitutionProfile::current();
    $voltarDocumento = route('school.classes.report-publications.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id]);
    $identificacaoDocumento = [
        'Ano letivo' => $class->schoolYear->year, 'Turma' => $class->name, 'Período' => $period->number.'º '.$period->kind,
        'Versão' => $publication->version.($superseded ? ' (substituída)' : ' (vigente)'),
        'Boletins' => \App\Support\Plural::de($snapshots->count(), 'aluno', 'alunos'),
    ];
@endphp

@section('content')
    @forelse ($snapshots as $snapshot)
        <article class="boletim-lote-pagina">
            @unless ($loop->first)
                <x-documento.timbre :municipality="$municipality" :school-name="$snapshot->content['school']" :school-inep="$school->inep_code" :perfil="$perfil" />
            @endunless
            @include('academics.partials.report-card-published-body', ['content' => $snapshot->content, 'publication' => $publication, 'superseded' => $superseded, 'tituloId' => $loop->iteration])
        </article>
    @empty
        <p>Esta versão não tem boletins.</p>
    @endforelse
@endsection
