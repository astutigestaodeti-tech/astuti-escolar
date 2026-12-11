@extends('layouts.municipal')
@section('title', $recipe ? 'Ficha técnica versionada' : 'Cardápio central versionado')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
<link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
<script src="{{ asset('js/cardapio-versionado.js') }}" defer></script>
@endpush
@php($params = ['municipio' => $municipality->slug])
@section('content')
<div class="folha-titulo"><div><span class="contexto">Nutrição PNAE</span><h1>{{ $recipe ? 'Ficha técnica versionada' : 'Cardápio central versionado' }}</h1><p>Versão {{ $head['revision'] }} - {{ $head['estado'] }}. Edição cria outra versão e preserva as anteriores.</p></div><div class="alimentacao-links"><a class="botao secundario" href="{{ route('meals.versioned.index', $params) }}">Voltar ao cardápio versionado</a></div></div>
@include('alimentacao.cardapio-mensagens')
<section class="folha"><div class="folha-cabecalho"><div><h2>{{ $head['status'] === 'draft' ? 'Editar rascunho' : 'Criar revisão em rascunho' }}</h2></div></div><div class="folha-corpo">
    @if ($recipe)@include('alimentacao.cardapio-ficha-form')@else @include('alimentacao.cardapio-menu-form')@endif
</div></section>
@if ($head['status'] === 'draft')
<section class="folha"><div class="folha-cabecalho"><div><h2>{{ $recipe ? 'Validar e publicar ficha' : 'Publicar cardápio' }}</h2></div></div><div class="folha-corpo">
    <p>A publicação usa exatamente o rascunho salvo, sem incorporar alterações não gravadas. Confira a adequação técnica e sanitária.</p>
    <form method="POST" action="{{ route($recipe ? 'meals.versioned.recipe.publish' : 'meals.versioned.menu.publish', $params) }}" class="cardapio-form">
        @csrf<input type="hidden" name="rascunho" value="{{ $head['id'] }}">
        <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a validação técnica e a publicação desta versão.</label>
        <div class="alimentacao-links"><button class="botao" type="submit">Publicar versão</button></div>
    </form>
</div></section>
@endif
@if ($recipe)
    <div class="alimentacao-links"><a class="botao secundario" href="{{ route('meals.versioned.recipe', [...$params, 'serie' => $series, 'imprimir' => 1]) }}">Impressão A4 da ficha técnica</a></div>
@endif
<section class="folha"><div class="folha-cabecalho"><div><h2>Histórico imutável</h2></div></div><div class="folha-corpo">
    @foreach ($history as $version)
        <article class="cardapio-row">
            <h3>Versão {{ $version['revision'] }} - {{ $version['estado'] }}</h3>
            @if ($recipe)
                <p>{{ $version['name'] }} | Rendimento: {{ $version['yield_portions'] }} porções.</p>
                <p>{{ $version['preparation'] }}</p>
                <ul>@foreach ($version['ingredients'] as $ingredient)<li>{{ $genres->firstWhere('id', $ingredient['genre_id'])?->name ?? 'Gênero indisponível' }}: {{ $ingredient['per_capita'] }} {{ $ingredient['unit'] }}</li>@endforeach</ul>
            @else
                <p>{{ $version['valid_from'] }} a {{ $version['valid_until'] }} (fim exclusivo).</p>
                <ul>@foreach ($version['slots'] as $mealSlot)<li>{{ $mealSlot['day'] }} | {{ $meals[$mealSlot['meal']] }}: @foreach ($mealSlot['recipes'] as $id){{ $published->firstWhere('id', $id)?->name ?? 'Ficha indisponível' }} (v{{ $published->firstWhere('id', $id)?->revision }})@unless($loop->last), @endunless @endforeach</li>@endforeach</ul>
            @endif
        </article>
    @endforeach
</div></section>
@endsection
