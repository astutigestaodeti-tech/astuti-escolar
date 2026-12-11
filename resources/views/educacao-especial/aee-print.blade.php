@extends('layouts.documento')

@section('title', 'Agenda diária do AEE')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.aee.daily', ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $day, 'page' => $currentPage]);
    $identificacaoDocumento = ['Data' => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y'), 'Página da consulta' => $currentPage.' de '.$lastPage];
    $orientacaoDocumento = 'landscape';
@endphp

@section('content')
    <div>
        <p>Data: {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Página {{ $currentPage }} de {{ $lastPage }}. {{ $total }} vínculo(s) selecionado(s).</p>
        <p>Uso institucional restrito. Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}. Agenda não comprova atendimento realizado.</p>
    </div>
    @include('educacao-especial.aee-aviso')
    <table class="apoio-tabela">
        <thead><tr><th scope="col">Estudante / ano</th><th scope="col">Horário</th><th scope="col">Espaço</th><th scope="col">Professor AEE</th><th scope="col">Resultado</th><th scope="col">Presença / cancelamento</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                @foreach ($row['sessions'] as $session)
                    <tr><td>{{ $row['student'] }} / {{ $row['year'] }}</td><td>{{ $session['time'] }}</td><td>{{ $session['space'] }}</td><td>{{ $session['teacher'] }}</td><td>{{ $session['state'] }}</td><td>{{ $session['presence'] ?? $session['reason'] ?? 'Não registrado' }}</td></tr>
                @endforeach
            @empty
                <tr><td colspan="6">Nenhuma oferta aplicável nesta página e dia.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
