@extends('layouts.documento')

@section('title', 'Cardápio versionado da semana')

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
    <p>Planejamento e confirmação da versão servida são distintos. Sem confirmação não significa ausência de refeição. Nenhuma informação individual de estudante integra este cardápio.</p>
    @include('alimentacao.cardapio-dia-dados')
@endsection
