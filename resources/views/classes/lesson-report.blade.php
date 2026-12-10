@extends('layouts.documento')

@section('title')Conteúdos ministrados - {{ $class->name }}@endsection

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
@endphp

@push('head')
    <link rel="stylesheet" href="{{ asset('css/conteudo-aula.css') }}?v={{ filemtime(public_path('css/conteudo-aula.css')) }}">

@endpush


@php
    $voltarDocumento = route('school.classes.show', $params);
    $identificacaoDocumento = ['Ano letivo' => $class->schoolYear->year, 'Turma' => $class->name, 'Período' => $period ? $period->number.'º '.$period->kind : null];
@endphp

@section('content')
    <section class="folha aula-relatorio">
        <header class="folha-cabecalho"><div><h2>{{ $school->name }} | {{ $class->name }}</h2><p>{{ $municipality->legal_name }} | Ano letivo {{ $class->schoolYear->year }}</p></div></header>
        <div class="folha-corpo aula-campos">
            
            @if ($period)
                <h3>Conteúdos ministrados | {{ $period->number }}º {{ $period->kind }}</h3>
                <p>{{ $period->starts_on->format('d/m/Y') }} a {{ $period->ends_on->format('d/m/Y') }} | {{ $records->count() }} registro(s)</p>
                @forelse ($records as $record)
                    <article class="aula-relatorio-item">
                        <h4>{{ $record->lesson_date->format('d/m/Y') }} | {{ $record->component?->name ?? 'Polivalente (sem componente)' }}</h4>
                        <p class="aula-texto">{{ $record->content }}</p>
                        @if ($record->activity)<p class="aula-texto"><strong>Atividade:</strong> {{ $record->activity }}</p>@endif
                        @if ($record->bncc_codes !== [])<p><strong>BNCC:</strong> {{ implode(', ', $record->bncc_codes) }}</p>@endif
                    </article>
                @empty
                    <p>Nenhum conteúdo registrado neste período.</p>
                @endforelse
            @else
                <p>Não há períodos acadêmicos cadastrados.</p>
            @endif
        </div>
    </section>
@endsection
@section('documento-controles')
    <div class="folha"><div class="folha-corpo">
<form method="GET" action="{{ route('school.classes.lessons.report', $params) }}" class="aula-filtros aula-relatorio-acoes">
                <label>Período <select class="entrada" name="periodo" @disabled($periods->isEmpty())>
                    @foreach ($periods as $p)<option value="{{ $p->id }}" @selected($period?->id === $p->id)>{{ $p->number }}º {{ $p->kind }}</option>@endforeach
                </select></label>
                <button type="submit" class="botao secundario" @disabled($periods->isEmpty())>Consultar</button>
            </form>
    </div></div>
@endsection
