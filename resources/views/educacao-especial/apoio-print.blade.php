@extends('layouts.documento')

@section('title', 'Cobertura diária de apoio PAE/AVE')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.support.daily', ['municipio' => $municipality->slug, 'escola' => $school->id, 'dia' => $day, 'page' => $currentPage]);
    $identificacaoDocumento = ['Data' => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y')];
    $orientacaoDocumento = 'landscape';
@endphp

@section('content')
    @if ($total === 0)
        <p class="vazio">Nenhum estudante tem necessidade de apoio PAE/AVE registrada para {{ \Illuminate\Support\Carbon::parse($day)->format('d/m/Y') }}. Para registrar, abra a ficha do estudante e use o botão Apoio escolar PAE/AVE.</p>
    @else
    <table class="apoio-tabela">
        <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Estudante</th><th scope="col">Função</th><th scope="col">Titular</th><th scope="col">Ausência do titular</th><th scope="col">Substituto</th><th scope="col">Situação</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                @forelse ($row['functions'] as $function)
                    <tr><td class="numero">{{ $loop->first ? $loop->parent->iteration : '' }}</td><td>{{ $loop->first ? $row['student'] : '' }}</td><td>{{ $function['label'] }}</td><td>{{ $function['holder'] ?? 'Sem profissional atribuído' }}</td><td>{{ ! $function['assigned'] ? 'Não aplicável - sem atribuição' : ($function['absent'] ? 'Registrada' : 'Não registrada') }}</td><td>{{ $function['replacement'] ?? 'Sem substituição registrada' }}@if ($function['replacementAbsent']) (ausência registrada)@endif</td><td>{{ $function['pending'] ? 'Pendência: ' : '' }}{{ $function['state'] }}</td></tr>
                @empty
                    <tr><td class="numero">{{ $loop->parent->iteration }}</td><td>{{ $row['student'] }}</td><td colspan="5">A situação deste estudante mudou durante a emissão. Emita o relatório de novo.</td></tr>
                @endforelse
            @endforeach
        </tbody>
        <tfoot><tr><th scope="row" colspan="7">Total: {{ $total }} {{ $total === 1 ? 'estudante' : 'estudantes' }} com apoio PAE/AVE registrado.</th></tr></tfoot>
    </table>
    @endif
@endsection
