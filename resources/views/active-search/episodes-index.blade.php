@extends('layouts.municipal')
@section('title', 'Episódios de busca ativa da escola')
@section('body-class', 'pagina-apoio')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/episodios-busca-ativa.css') }}?v={{ filemtime(public_path('css/episodios-busca-ativa.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp
@section('content')
    <div class="folha-titulo"><div><span class="contexto">{{ $school->name }}</span><h1>Episódios de busca ativa em andamento</h1><p>Acesso restrito à própria escola.</p></div>
        <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.active-search.index', [...$params, 'ano' => $year?->year]) }}">Voltar à busca ativa</a></div>
    </div>
    @include('active-search.episodes-notice')
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Ano letivo e lista de episódios</h2><p>Somente episódios ainda não encerrados.</p></div></div>
        <div class="folha-corpo apoio-corpo">
            <form class="apoio-form" method="GET" action="{{ route('school.active-search.episodes.index', $params) }}">
                <label>Ano letivo <select class="entrada" name="ano" required>
                    @if ($year === null)<option value="">Selecione</option>@endif
                    @foreach ($years as $option)<option value="{{ $option->year }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>@endforeach
                </select></label>
                <div class="acoes-linha"><button type="submit" class="botao">Consultar</button></div>
            </form>
            @if ($year !== null)
                <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.active-search.episodes.print', [...$params, 'ano' => $year->year, 'page' => $currentPage]) }}">Imprimir lista A4</a></div>
                @include('active-search.episodes-rows')
                <nav class="acoes-linha" aria-label="Páginas da lista">
                    @if ($currentPage > 1)<a class="botao secundario" href="{{ route('school.active-search.episodes.index', [...$params, 'ano' => $year->year, 'page' => $currentPage - 1]) }}">Página anterior</a>@endif
                    @if ($currentPage < $lastPage)<a class="botao secundario" href="{{ route('school.active-search.episodes.index', [...$params, 'ano' => $year->year, 'page' => $currentPage + 1]) }}">Próxima página</a>@endif
                </nav>
            @else
                <p>Nenhum ano letivo selecionado.</p>
            @endif
        </div>
    </section>
@endsection
