@extends('layouts.documento')

@section('title', 'Ficha técnica versionada')

@php
    $voltarDocumento = route('meals.versioned.recipe', ['municipio' => $municipality->slug, 'serie' => $series]);
    $identificacaoDocumento = ['Preparação' => $head['name'], 'Última versão' => $head['revision'], 'Situação' => $head['estado']];
@endphp

@section('content')
    <p>Histórico imutável. Rascunhos não equivalem a fichas publicadas e validadas.</p>
    @foreach ($history as $version)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Versão {{ $version['revision'] }} - {{ $version['estado'] }}</h2></div>
            <div class="folha-corpo">
                <p>{{ $version['name'] }} | Rendimento: {{ $version['yield_portions'] }} porções.</p>
                <p>{{ $version['preparation'] }}</p>
                <ul>@foreach ($version['ingredients'] as $ingredient)<li>{{ $genres->firstWhere('id', $ingredient['genre_id'])?->name ?? 'Gênero indisponível' }}: {{ $ingredient['per_capita'] }} {{ $ingredient['unit'] }}</li>@endforeach</ul>
            </div>
        </section>
    @endforeach
@endsection
