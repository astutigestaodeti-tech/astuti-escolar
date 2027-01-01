@extends('layouts.documento')

@section('title', 'Escolas da rede municipal')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route('schools.index', ['municipio' => $municipality->slug]);
    $identificacaoDocumento = array_filter(['Ano letivo' => $year?->year, 'Situação em' => now('America/Sao_Paulo')->format('d/m/Y')]);
    $n = fn (int $v): string => number_format($v, 0, ',', '.');
@endphp

@section('content')
    <div class="relatorio-corpo">
        @if ($schools->isEmpty())
            <p class="vazio">Nenhuma escola ativa. As escolas são cadastradas em Escolas.</p>
        @else
            <table class="tabela relatorio-tabela">
                <thead><tr>
                    <th scope="col" class="numero">Nº</th><th scope="col">Escola</th><th scope="col">Código INEP</th><th scope="col">Endereço</th>
                    <th scope="col">Direção</th><th scope="col" class="numero">Alunos</th><th scope="col" class="numero">Turmas</th>
                </tr></thead>
                <tbody>
                    @foreach ($schools as $unit)
                        <tr>
                            <td class="numero">{{ $loop->iteration }}</td>
                            <th scope="row">{{ $unit->name }}</th>
                            <td>{{ $unit->inep_code ?? 'Não informado' }}</td>
                            <td>{{ $unit->addressLine() ?: 'Não informado' }}</td>
                            <td>{{ $directors->get($unit->id)?->pluck('full_name')->implode('; ') ?: 'Não cadastrada' }}</td>
                            <td class="numero">{{ $n((int) $unit->active_students_count) }}</td>
                            <td class="numero">{{ $n((int) $unit->classes_count) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr><th scope="row" colspan="5">Total: {{ $schools->count() }} {{ $schools->count() === 1 ? 'escola' : 'escolas' }}</th>
                    <td class="numero">{{ $n((int) $schools->sum('active_students_count')) }}</td><td class="numero">{{ $n((int) $schools->sum('classes_count')) }}</td></tr></tfoot>
            </table>
        @endif
    </div>
@endsection
