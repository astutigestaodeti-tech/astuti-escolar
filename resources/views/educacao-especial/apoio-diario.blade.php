@extends('layouts.municipal')

@section('title', 'Cobertura diária de apoio PAE/AVE')
@section('body-class', 'pagina-apoio')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Cobertura diária PAE/AVE</span>
@endsection

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Apoio escolar funcional</span><h1>Cobertura diária de apoio PAE/AVE</h1><p>{{ $school->name }} | {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}</p></div>
    </div>
    @include('educacao-especial.apoio-aviso')
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->has('apoio_escolar'))<div class="status-erro" role="alert">{{ $errors->first('apoio_escolar') }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Estudantes com apoio no dia</h2><p>Aparecem os estudantes com necessidade de apoio PAE/AVE registrada para o dia.</p></div></div>
        <div class="folha-corpo apoio-corpo">
            <form method="GET" action="{{ route('school.support.daily', $params) }}" class="apoio-form">
                <label>Dia <input class="entrada" type="date" name="dia" value="{{ $day }}" required></label>
                <div class="acoes-linha"><button class="botao" type="submit">Consultar cobertura</button></div>
            </form>
            <p>{{ $total }} {{ $total === 1 ? 'estudante' : 'estudantes' }}.@if ($lastPage > 1) Página {{ $currentPage }} de {{ $lastPage }}.@endif</p>
            @if ($day > today('America/Sao_Paulo')->toDateString())<p role="status">Data futura: somente escala prevista. Ausências e substituições não podem ser registradas.</p>@endif
            <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.support.print', [...$params, 'dia' => $day, 'page' => $currentPage]) }}">Imprimir página da cobertura A4</a></div>
        </div>
    </section>
    @include('educacao-especial.dia-fora-do-ano', ['rotaDia' => 'school.support.daily'])
    @forelse ($rows as $row)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>{{ $row['student'] }}</h2><p>Ano letivo {{ $row['year'] }}</p></div></div>
            <div class="folha-corpo apoio-corpo">
                <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.support.show', [...$row['params'], 'dia' => $day]) }}">Gerenciar apoio deste estudante</a></div>
                @forelse ($row['functions'] as $function)
                    <article class="apoio-funcao">
                        <h3>{{ $function['label'] }}</h3>
                        <p @class(['apoio-pendencia' => $function['pending']])><strong>{{ $function['pending'] ? 'Pendência: ' : '' }}{{ $function['state'] }}</strong></p>
                        <p>Titular: {{ $function['holder'] ?? 'Sem profissional atribuído' }}.</p>
                        <p>Ausência do titular: {{ ! $function['assigned'] ? 'Não aplicável - sem atribuição' : ($function['absent'] ? 'Registrada' : 'Não registrada') }}.</p>
                        <p>Substituto: {{ $function['replacement'] ?? 'Sem substituição registrada' }}.</p>
                        @if ($function['replacementAbsent'])<p class="apoio-pendencia">Ausência do substituto registrada.</p>@endif
                        @if ($function['canRecord'])
                            @if (! $function['absent'] || ($function['replacementId'] !== null && ! $function['replacementAbsent']))
                                <form method="POST" action="{{ route('school.students.support.absence', $row['params']) }}" class="apoio-form apoio-subform">
                                    @csrf
                                    <input type="hidden" name="necessidade" value="{{ $function['need'] }}">
                                    <input type="hidden" name="atribuicao" value="{{ $function['assignment'] }}">
                                    <input type="hidden" name="dia" value="{{ $day }}">
                                    <h4>Registrar ausência</h4>
                                    <label>Profissional <select class="entrada" name="profissional" required>
                                        @if (! $function['absent'])<option value="{{ $function['holderId'] }}">Titular - {{ $function['holder'] }}</option>@endif
                                        @if ($function['replacementId'] !== null && ! $function['replacementAbsent'])<option value="{{ $function['replacementId'] }}">Substituto - {{ $function['replacement'] }}</option>@endif
                                    </select></label>
                                    <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a ausência deste profissional nesta escola e dia. O fato vale para as suas atribuições nesta unidade; não há estorno neste fluxo.</label>
                                    <div class="acoes-linha"><button class="botao" type="submit">Registrar ausência</button></div>
                                </form>
                            @endif
                            @if ($function['absent'])
                                <form method="POST" action="{{ route('school.students.support.substitute', $row['params']) }}" class="apoio-form apoio-subform">
                                    @csrf
                                    <input type="hidden" name="necessidade" value="{{ $function['need'] }}">
                                    <input type="hidden" name="atribuicao" value="{{ $function['assignment'] }}">
                                    <input type="hidden" name="dia" value="{{ $day }}">
                                    @if ($function['previous'] !== null)<input type="hidden" name="anterior" value="{{ $function['previous'] }}">@endif
                                    <h4>{{ $function['previous'] === null ? 'Registrar substituição' : 'Registrar nova substituição' }}</h4>
                                    <label>Substituto <select class="entrada" name="profissional" required><option value="">Selecione</option>@foreach ($staff as $professional)@if ($professional->id !== $function['holderId'])<option value="{{ $professional->id }}">{{ $professional->full_name }}</option>@endif @endforeach</select></label>
                                    <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a designação explícita deste substituto para esta função e dia, sem presumir execução.</label>
                                    <div class="acoes-linha"><button class="botao" type="submit">Registrar substituição</button></div>
                                </form>
                            @endif
                        @endif
                    </article>
                @empty
                    <p role="status">A situação deste estudante mudou durante a consulta. Abra a tela de novo.</p>
                @endforelse
            </div>
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhum estudante tem necessidade de apoio PAE/AVE registrada para {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Para registrar, abra a ficha do estudante e use o botão Apoio escolar PAE/AVE.</p></div></section>
    @endforelse
    <nav class="acoes-linha" aria-label="Páginas da cobertura">
        @if ($currentPage > 1)<a class="botao secundario" href="{{ route('school.support.daily', [...$params, 'dia' => $day, 'page' => $currentPage - 1]) }}">Página anterior</a>@endif
        @if ($currentPage < $lastPage)<a class="botao secundario" href="{{ route('school.support.daily', [...$params, 'dia' => $day, 'page' => $currentPage + 1]) }}">Próxima página</a>@endif
    </nav>
@endsection
