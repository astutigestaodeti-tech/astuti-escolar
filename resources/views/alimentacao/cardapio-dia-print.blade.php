@extends('layouts.documento')

@section('title', 'Cardápio da semana')
@section('documento-classe', 'cardapio-versionado-dia cardapio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route($route, [...$params, 'ano' => $year?->year, 'data' => $day, 'categoria' => $category, 'semana' => 1]);
    $identificacaoDocumento = ['Ano letivo' => $year?->year, 'Etapa/modalidade' => $categories[$category], 'Data selecionada' => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y')];
@endphp

@section('content')
    <p>O cardápio mostra o que a nutricionista planejou e, depois que a cozinha confirma, o que foi servido. Quando ainda não há confirmação, isso não quer dizer que a refeição faltou. O cardápio não traz nenhum dado de aluno.</p>
    @include('alimentacao.cardapio-dia-dados')
@endsection
