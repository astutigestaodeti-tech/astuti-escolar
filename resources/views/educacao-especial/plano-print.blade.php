@extends('layouts.documento')

@section('title', $title)

@push('head')
    <link rel="stylesheet" href="{{ asset('css/plano-pedagogico.css') }}?v={{ filemtime(public_path('css/plano-pedagogico.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.students.plans.show', $params);
    $identificacaoDocumento = ['Estudante' => $student->full_name, 'Ano letivo' => $year];
@endphp

@section('content')
    <div>
        <p><strong>Estudante:</strong> {{ $student->full_name }} | Ano letivo {{ $year }}</p>
        <p>@if ($impressaoAgendada) Vigência a partir de {{ \Illuminate\Support\Carbon::parse($versaoImpressa['valid_from'])->format('d/m/Y') }}. Ainda não está vigente. @else Versão vigente na emissão. @endif Documento pedagógico de uso institucional restrito.</p>
        </div>
    @include('educacao-especial.plano-aviso')
    @include('educacao-especial.plano-dados', ['versao' => $versaoImpressa])
@endsection
