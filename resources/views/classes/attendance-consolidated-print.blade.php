@extends('layouts.documento')

@section('title', 'Relatório de frequência consolidada')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/frequencia-consolidada.css') }}?v={{ filemtime(public_path('css/frequencia-consolidada.css')) }}">
@endpush

@php
    $pct = fn ($value) => $value === null ? 'Não informado' : number_format($value, 1, ',', '.').'%';
    $voltarDocumento = route($indexRoute, [...$params, ...$selection]);
    $identificacaoDocumento = [
        'Recorte' => $scopeName,
        'Escola' => $schools->firstWhere('id', $selectedSchool ?? $classOptions->firstWhere('id', $selectedClass)?->school_id)?->name,
        'Turma' => $classOptions->firstWhere('id', $selectedClass)?->name,
        'Ano letivo' => $year?->year,
        'Período' => $periodLabel,
        'Intervalo' => $from && $until ? $from->format('d/m/Y').' a '.$until->format('d/m/Y') : null,
        'Corte' => $cutoff->format('d/m/Y'),
        'Etapa' => $stage === null ? 'Todas' : $stages[$stage],
    ];
@endphp

@section('content')
    @include('classes.partials.attendance-consolidated-data')
@endsection
