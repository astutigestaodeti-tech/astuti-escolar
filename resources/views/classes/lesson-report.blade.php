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
                <p>{{ $period->starts_on->format('d/m/Y') }} a {{ $period->ends_on->format('d/m/Y') }}</p>
                @if ($filters !== [])
                    <p class="aula-filtros-aplicados">Filtros: {{ collect($filters)->map(fn ($valor, $rotulo) => $rotulo.': '.$valor)->implode('; ') }}.</p>
                @endif
                @forelse ($records as $record)
                    <article class="aula-relatorio-item">
                        <h4>{{ $record->lesson_date->format('d/m/Y') }} | {{ $record->component?->name ?? 'Polivalente (sem componente)' }} | {{ $record->teacher_name ?? 'Professor sem vínculo na data' }}</h4>
                        <p class="aula-texto">{{ $record->content }}</p>
                        @if ($record->activity)<p class="aula-texto"><strong>Atividade:</strong> {{ $record->activity }}</p>@endif
                        @if ($record->bncc_codes !== [])<p><strong>BNCC:</strong> {{ implode(', ', $record->bncc_codes) }}</p>@endif
                    </article>
                @empty
                    <p>Nenhum conteúdo registrado neste período{{ $filters !== [] ? ' com estes filtros' : '' }}.</p>
                @endforelse
                <p class="aula-total"><strong>Total: {{ $records->count() }} {{ $records->count() === 1 ? 'registro' : 'registros' }}.</strong></p>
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
                <label>Componente <select class="entrada" name="componente">
                    <option value="">Todos</option>
                    @foreach ($components as $item)<option value="{{ $item['id'] }}" @selected($component === $item['id'])>{{ $item['name'] }}</option>@endforeach
                </select></label>
                <label>Professor(a) <select class="entrada" name="professor">
                    <option value="">Todos</option>
                    @foreach ($teacherOptions as $item)<option value="{{ $item['id'] }}" @selected($teacher === $item['id'])>{{ $item['name'] }}</option>@endforeach
                </select></label>
                <button type="submit" class="botao secundario" @disabled($periods->isEmpty())>Consultar</button>
            </form>
    </div></div>
@endsection
