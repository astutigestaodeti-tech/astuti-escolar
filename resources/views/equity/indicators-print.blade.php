@extends('layouts.documento')

@section('title', 'Indicadores de equidade')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = $voltarIndicadores;
    $identificacaoDocumento = [
        'Ano letivo' => $anoIndicadores->year,
        'Referência' => \Illuminate\Support\Carbon::parse($referenciaIndicadores)->format('d/m/Y'),
        'Mês da frequência' => sprintf('%02d/%04d', $mesIndicadores, $anoIndicadores->year),
        'Escopo' => $municipalManager ? 'Rede municipal' : 'Própria escola',
    ];
@endphp

@section('content')
    <div class="equidade-indicadores-protegidos">
        <p>Consulta institucional restrita.</p>
        @include('equity.indicators-data')
    </div>
@endsection
