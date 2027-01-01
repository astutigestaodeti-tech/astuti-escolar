@extends('layouts.documento')

@section('title', 'Lista de espera da educação infantil')
@section('documento-classe', 'lista-espera-publicacao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/lista-espera.css') }}?v={{ filemtime(public_path('css/lista-espera.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'portrait';
    $voltarDocumento = route('waitlist.index', ['municipio' => $municipality->slug]);
    $identificacaoDocumento = array_filter([
        'Ano de ingresso' => $year,
        'Escola' => $schoolName,
        'Etapa' => $stageName,
        'Situação em' => now('America/Sao_Paulo')->format('d/m/Y'),
    ]);
    $publicos = array_filter($criteria, fn (array $c): bool => ! $c['sigiloso']);
    $temSigiloso = count($publicos) < count($criteria);
@endphp

@section('content')
    <p>Esta é a lista de espera por vaga na educação infantil da rede municipal, por escola e por etapa, na ordem de colocação. Ela é publicada em cumprimento à LDB (Lei 9.394/1996, art. 5º, § 1º, IV) e à Lei 14.851/2024, art. 3º, § 2º. Para proteger as crianças, a lista mostra o número do protocolo{{ $showGuardian ? ' e o nome do responsável legal' : '' }}, nunca o nome ou a data de nascimento da criança. Em cada escola aparecem o total de vagas da unidade e o turno pedido.</p>

    @include('waitlist.partials.publication-list')

    @include('waitlist.partials.publication-criteria')
@endsection
