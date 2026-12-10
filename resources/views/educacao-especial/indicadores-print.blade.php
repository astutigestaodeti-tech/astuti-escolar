@extends('layouts.documento')

@section('title', 'Indicadores protegidos de educação especial')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte']]);
    $identificacaoDocumento = [
        'Ano letivo' => $consulta['ano'],
        'Referência' => \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y'),
        'Escopo' => $consulta['titulo_escopo'] ?? 'Rede municipal',
    ];
@endphp

@section('content')
    <div class="equidade-indicadores-protegidos">
        <p>Consulta institucional restrita.</p>
        @include('educacao-especial.indicadores-data')
    </div>
@endsection
