@extends('layouts.documento')

@section('title', 'Fundeb: matrículas ponderadas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route('equity.vaar.index', [
        'municipio' => $municipality->slug, 'fundeb' => 1, 'ano_fundeb' => $fundeb['exercicio'],
    ]).'#fundeb-ponderadas';
    $identificacaoDocumento = [
        'Exercício' => $fundeb['exercicio'],
        'Referência do Censo' => \Illuminate\Support\Carbon::parse($fundeb['referencia'])->format('d/m/Y'),
        'Escopo' => 'Rede municipal',
    ];
@endphp

@section('content')
    <div class="equidade-indicadores-protegidos">
        <p>Consulta institucional restrita.</p>
        @include('equity.fundeb-data')
    </div>
@endsection
