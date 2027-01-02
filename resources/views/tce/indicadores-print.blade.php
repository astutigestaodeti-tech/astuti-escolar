@extends('layouts.documento')

@section('title', 'Indicadores para o TCE-SP (IEG-M i-Educ)')
@section('documento-classe', 'impressao-tce')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte']]);
    $identificacaoDocumento = [
        'Ano letivo' => $consulta['ano'],
        'Data de referência' => \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y'),
        'Abrangência' => $consulta['titulo_escopo'] ?? 'Rede municipal',
    ];
@endphp

@section('content')
    <div class="equidade-indicadores-protegidos">
        @include('tce.indicadores-data')
    </div>
@endsection
