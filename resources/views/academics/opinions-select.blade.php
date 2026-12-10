@extends('layouts.municipal')

@section('title', 'Pareceres por turma')

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Pareceres por turma</h1><p>{{ $school->name }}. Escolha uma turma autorizada.</p></div>
    </div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Turmas</h2></div>
        <div class="folha-corpo">
            @forelse ($classes as $class)
                <p><a href="{{ route('school.classes.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id]) }}">{{ $class->name }} - {{ $class->schoolYear?->year }}</a></p>
            @empty
                <p>Nenhuma turma ativa autorizada.</p>
            @endforelse
        </div>
    </section>
@endsection
