@extends('layouts.municipal')

@section('title', 'Sessões diárias do AEE')
@section('body-class', 'pagina-apoio')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Sessões diárias do AEE</span>
@endsection

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Atendimento educacional especializado</span><h1>Sessões diárias do AEE</h1><p>{{ $school->name }} | {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}</p></div>
    </div>
    @include('educacao-especial.aee-aviso')
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->has('sessao_aee'))<div class="status-erro" role="alert">{{ $errors->first('sessao_aee') }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Agenda do dia</h2><p>Aparecem os estudantes com atendimento do AEE marcado para o dia.</p></div></div>
        <div class="folha-corpo apoio-corpo">
            <form method="GET" action="{{ route('school.aee.daily', $params) }}" class="apoio-form">
                <label>Dia <input class="entrada" type="date" name="dia" value="{{ $day }}" required></label>
                <div class="acoes-linha"><button class="botao" type="submit">Consultar sessões</button></div>
            </form>
            <p>{{ \App\Support\Plural::de($total, 'estudante com atendimento no dia', 'estudantes com atendimento no dia') }}.@if ($lastPage > 1) Página {{ $currentPage }} de {{ $lastPage }}.@endif</p>
            @if ($day > today('America/Sao_Paulo')->toDateString())<p role="status">Data futura: somente agenda prevista. Não é permitido registrar resultado.</p>@endif
            <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.aee.print', [...$params, 'dia' => $day, 'page' => $currentPage]) }}">Imprimir página da agenda A4</a></div>
        </div>
    </section>
    @include('educacao-especial.dia-fora-do-ano', ['rotaDia' => 'school.aee.daily'])
    @forelse ($rows as $row)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>{{ $row['student'] }}</h2><p>Ano letivo {{ $row['year'] }}</p></div></div>
            <div class="folha-corpo apoio-corpo">
                <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.aee.show', [...$row['params'], 'dia' => $day]) }}">Atendimento e histórico do estudante</a></div>
                @foreach ($row['sessions'] as $session)
                    <article class="apoio-funcao">
                        <h3>Sessão prevista - {{ $session['time'] }}</h3>
                        @include('educacao-especial.aee-situacao')
                        @if ($session['session'] !== null)
                            <p>Versão do resultado: {{ $session['session']['revision'] }}. Uma correção cria nova versão.</p>
                            @if ($session['session']['pedagogical_note'] !== null)<p>Observação pedagógica: {{ $session['session']['pedagogical_note'] }}</p>@endif
                        @endif
                        @if ($row['canWrite'])
                            @include('educacao-especial.aee-sessao-form', ['outcome' => 1])
                            @include('educacao-especial.aee-sessao-form', ['outcome' => 2])
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhuma oferta aplicável nesta página e dia. Isso não comprova ausência de necessidade de AEE.</p></div></section>
    @endforelse
    <nav class="acoes-linha" aria-label="Páginas da agenda">
        @if ($currentPage > 1)<a class="botao secundario" href="{{ route('school.aee.daily', [...$params, 'dia' => $day, 'page' => $currentPage - 1]) }}">Página anterior</a>@endif
        @if ($currentPage < $lastPage)<a class="botao secundario" href="{{ route('school.aee.daily', [...$params, 'dia' => $day, 'page' => $currentPage + 1]) }}">Próxima página</a>@endif
    </nav>
@endsection
