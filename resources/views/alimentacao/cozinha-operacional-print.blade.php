@extends('layouts.documento')

@section('title', 'Orientações alimentares do dia')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <script src="{{ asset('js/cozinha-operacional.js') }}?v={{ filemtime(public_path('js/cozinha-operacional.js')) }}" defer></script>
@endpush

@php
    $voltarDocumento = $url;
    $documentoExpira = $seconds;
    $identificacaoDocumento = ['Escola' => $consulta['escola'], 'Data' => \Illuminate\Support\Carbon::parse($consulta['data'])->format('d/m/Y')];
@endphp

@section('content')
    <p class="cozinha-expirada" data-cozinha-aviso hidden>Confirmação de segurança expirada. Atualize a consulta e confirme o segundo fator.</p>
    <noscript><p>Ative JavaScript para consultar com bloqueio de exposição após o prazo de segurança.</p></noscript>
    <div data-cozinha-dados hidden>
        <p>Consulta emitida em {{ $consulta['emitido'] }}. Uso restrito à equipe autorizada.</p>
        @include('alimentacao.cozinha-operacional-data')
    </div>
@endsection
