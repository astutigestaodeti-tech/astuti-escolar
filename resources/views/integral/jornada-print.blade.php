@extends('layouts.documento')

@section('title', 'Jornada comprovada')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/tempo-integral.css') }}?v={{ filemtime(public_path('css/tempo-integral.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route($school ? 'integral.jornada.school' : 'integral.jornada', [
        'municipio' => $municipality->slug,
        ...($school ? ['escola' => $school->id] : []),
        'ano' => $jornada['ano'], 'corte' => $jornada['corte'],
    ]).'#jornada-comprovada';
    $identificacaoDocumento = [
        'Ano letivo' => $jornada['ano'],
        'Referência' => \Illuminate\Support\Carbon::parse($jornada['corte'])->format('d/m/Y'),
        'Escopo' => $school?->name ?? 'Rede municipal',
    ];
@endphp

@section('content')
    <p>Consulta institucional restrita.</p>
    @include('integral.jornada-data')
    @include('integral.jornada-operacional')
@endsection
