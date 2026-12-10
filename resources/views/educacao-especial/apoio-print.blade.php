@extends('layouts.documento')

@section('title', 'Cobertura diária de apoio PAE/AVE')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.support.daily', ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $day, 'page' => $currentPage]);
    $identificacaoDocumento = ['Data' => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y'), 'Página da consulta' => $currentPage.' de '.$lastPage];
    $orientacaoDocumento = 'landscape';
@endphp

@section('content')
    <div>
        <p>Data de referência: {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Página {{ $currentPage }} de {{ $lastPage }}. {{ $total }} vínculo(s) no recorte.</p>
        <p>Uso institucional restrito. Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}. Somente necessidade registrada; não comprova atendimento ou presença.</p>
    </div>
    @include('educacao-especial.apoio-aviso')
    <table class="apoio-tabela">
        <thead><tr><th scope="col">Estudante / ano</th><th scope="col">Função</th><th scope="col">Titular</th><th scope="col">Ausência do titular</th><th scope="col">Substituto</th><th scope="col">Situação</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                @forelse ($row['functions'] as $function)
                    <tr><td>{{ $row['student'] }} / {{ $row['year'] }}</td><td>{{ $function['label'] }}</td><td>{{ $function['holder'] ?? 'Sem profissional atribuído' }}</td><td>{{ ! $function['assigned'] ? 'Não aplicável - sem atribuição' : ($function['absent'] ? 'Registrada' : 'Não registrada') }}</td><td>{{ $function['replacement'] ?? 'Sem substituição registrada' }}@if ($function['replacementAbsent']) (ausência registrada)@endif</td><td>{{ $function['pending'] ? 'Pendência: ' : '' }}{{ $function['state'] }}</td></tr>
                @empty
                    <tr><td>{{ $row['student'] }} / {{ $row['year'] }}</td><td colspan="5">Vínculo fora do recorte na conferência. Refaça a consulta.</td></tr>
                @endforelse
            @empty
                <tr><td colspan="6">Nenhum vínculo com necessidade registrada nesta página e dia.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
