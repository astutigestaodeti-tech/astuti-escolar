@extends('layouts.municipal')

@section('title', 'Pareceres por turma')
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Pareceres por turma</h1><p>{{ $school->name }}. Escolha uma turma autorizada.</p></div>
    </div>
    @forelse ($groups as $rows)
        @php
            $year = $rows->first()['class']->schoolYear;
        @endphp
        <section class="folha">
            <div class="folha-cabecalho"><h2>Ano letivo {{ $year->year }} · {{ \App\Academics\SchoolYearReference::forYear($year)->label() }}</h2></div>
            <div class="folha-corpo">
                @foreach ([true, false] as $eligible)
                    @php
                        $subset = $rows->filter(fn ($row) => $row['hasOpinion'] === $eligible);
                    @endphp
                    @if ($subset->isNotEmpty())
                        <h3>{{ $eligible ? 'Turmas com parecer previsto' : 'Sem parecer nesta etapa' }}</h3>
                        @foreach ($subset as $row)
                            <div class="politica-avaliacao-form">
                                <strong>
                                    @if ($eligible)
                                        <a href="{{ route('school.classes.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $row['class']->id, 'periodo' => $row['period']?->id]) }}">{{ $row['class']->name }}</a>
                                    @else
                                        {{ $row['class']->name }}
                                    @endif
                                </strong>
                                <p>{{ $row['class']->stage }} · {{ \App\Support\Plural::de($row['total'], 'aluno matriculado', 'alunos matriculados') }}.
                                    @if ($eligible && $row['period'])
                                        {{ $row['period']->number }}º {{ $row['period']->kind }}: {{ $row['completed'] }} de {{ $row['eligible'] }} com parecer.
                                    @elseif ($eligible)
                                        Nenhum período cadastrado.
                                    @endif
                                </p>
                            </div>
                        @endforeach
                    @endif
                @endforeach
            </div>
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhuma turma ativa autorizada.</p></div></section>
    @endforelse
@endsection
