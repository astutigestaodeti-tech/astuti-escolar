@extends('layouts.documento')

@section('title', 'Relatório mensal de gestão educacional')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equipe-multiprofissional.css') }}?v={{ filemtime(public_path('css/equipe-multiprofissional.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/relatorio-secretaria.css') }}?v={{ filemtime(public_path('css/relatorio-secretaria.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug];
    $money = fn ($value) => $value === null ? 'Não informado' : 'R$ '.number_format($value, 2, ',', '.');
    $cents = fn ($value) => $value === null ? 'Não informado' : $money($value / 100);
    $percent = fn ($value) => $value === null ? 'Sem dados' : number_format($value, 1, ',', '.').'%';
    $monthLabel = $month->locale('pt_BR')->isoFormat('MMMM [de] YYYY');
    $voltarDocumento = route('secretariat.monthly.index', [...$params, 'mes' => $month->format('Y-m'), 'ano' => $year->id]);
    $identificacaoDocumento = ['Competência' => ucfirst($monthLabel), 'Ano letivo' => $year->year.' · '.$reference->label()];
    $perfil = \App\Models\Tenant\InstitutionProfile::current();
@endphp

@section('content')
    @include('reports.partials.secretariat-monthly-data')
@endsection
