@extends('layouts.documento')

@section('title', 'Conferência do Presença')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/presenca-conferencia.css') }}?v={{ filemtime(public_path('css/presenca-conferencia.css')) }}">
@endpush

@php
    $voltarDocumento = route('presence.conference', $parametros);
    $identificacaoDocumento = [
        'Escola' => $tituloEscopo,
        'Exercício' => $ano ?? 'Sem ano letivo',
        'Período' => 'P'.$periodo,
    ];
@endphp

@section('content')
    <h2>Frequência mensal para conferência</h2>
    @include('presence.conference-data')
    <p>Emissão: {{ $emissao }}. Uso institucional restrito.</p>
@endsection
