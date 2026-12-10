@extends('layouts.documento')

@section('title', 'Rubrica publicada')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route('literacy.rubrics.show', ['municipio' => $municipality->slug, 'versao' => $version->id]);
    $identificacaoDocumento = ['Versão' => $version->version, 'Situação' => 'Publicada - somente consulta'];
@endphp

@section('content')
    <div class="equidade-indicadores-protegidos">
        <h2>Rubrica versão {{ $version->version }}</h2>
        <p><strong>{{ $rotulo }}</strong></p>
        <p>O código 0 significa Não observado. Os códigos não são notas nem uma escala de desempenho.</p>
        <p>Consulta institucional restrita.</p>
        @include('alfabetizacao.rubrica-niveis')
    </div>
@endsection
