@extends('layouts.municipal')
@section('title', 'Cardápio versionado')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
<link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
<script src="{{ asset('js/cardapio-versionado.js') }}" defer></script>
@endpush
@php($params = ['municipio' => $municipality->slug])
@section('content')
<div class="folha-titulo"><div><span class="contexto">Alimentação escolar</span><h1>Cardápio versionado</h1><p>Planejamento central e fichas técnicas sob responsabilidade da RT.</p></div></div>
@include('alimentacao.cardapio-mensagens')
<section class="folha"><div class="folha-cabecalho"><div><h2>Consultar cardápio publicado</h2></div></div><div class="folha-corpo">
    <div class="alimentacao-links"><a class="botao secundario" href="{{ route('meals.versioned.week', $params) }}">Cardápio da semana e versão A4</a></div>
    @if ($canManageCatalog)
        <h3>Consultar uma unidade e confirmar versão servida</h3>
        <ul>@forelse ($schools as $school)<li><a href="{{ route('school.meals.versioned.index', [...$params, 'escola' => $school->id]) }}">{{ $school->name }}</a></li>@empty<li>Nenhuma escola ativa.</li>@endforelse</ul>
    @else
        <p>A QT vigente consulta a publicação central. Validação de fichas, rascunhos e publicação são reservados à RT vigente.</p>
    @endif
</div></section>
@if ($canManageCatalog)
<section class="folha"><div class="folha-cabecalho"><div><h2>Gêneros alimentícios</h2></div></div><div class="folha-corpo">
    <p>Lista controlada pela rede. Registre apenas nomes de gêneros, sem dados de estudantes.</p>
    <ul>@forelse ($genres as $genre)<li>{{ $genre->name }}</li>@empty<li>Nenhum gênero cadastrado.</li>@endforelse</ul>
    <form method="POST" action="{{ route('meals.versioned.genre', $params) }}" class="alimentacao-form">@csrf<label>Nome do gênero <input class="entrada" name="nome" maxlength="100" required></label><button class="botao" type="submit">Incluir gênero</button></form>
</div></section>
<section class="folha"><div class="folha-cabecalho"><div><h2>Fichas técnicas</h2></div></div><div class="folha-corpo">
    <ul>@forelse ($recipes as $entry)<li><a href="{{ route('meals.versioned.recipe', [...$params, 'serie' => $entry->series_id]) }}">{{ $entry->name }} - versão {{ $entry->revision }} ({{ $entry->status === 'draft' ? 'Rascunho' : 'Publicada' }})</a></li>@empty<li>Nenhuma ficha técnica cadastrada.</li>@endforelse</ul>
    @if ($genres->isNotEmpty())<h3>Criar ficha técnica</h3>@include('alimentacao.cardapio-ficha-form')@else<p>Cadastre um gênero antes de criar uma ficha.</p>@endif
</div></section>
<section class="folha"><div class="folha-cabecalho"><div><h2>Cardápios centrais</h2></div></div><div class="folha-corpo">
    <ul>@forelse ($menus as $entry)<li><a href="{{ route('meals.versioned.menu', [...$params, 'serie' => $entry->series_id]) }}">{{ $categories[$entry->category_code] }} - {{ $entry->valid_from }} a {{ $entry->valid_until }} (fim exclusivo), versão {{ $entry->revision }} ({{ $entry->status === 'draft' ? 'Rascunho' : 'Publicada' }})</a></li>@empty<li>Nenhum cardápio central cadastrado.</li>@endforelse</ul>
    @if ($published->isNotEmpty() && $years->isNotEmpty())<h3>Criar cardápio central</h3>@include('alimentacao.cardapio-menu-form')@else<p>É necessário ter ficha técnica publicada e ano letivo disponível.</p>@endif
</div></section>
@endif
@endsection
