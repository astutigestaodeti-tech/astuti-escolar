@extends('layouts.documento')

@section('title', 'Lista de episódios de busca ativa em andamento')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/episodios-busca-ativa.css') }}?v={{ filemtime(public_path('css/episodios-busca-ativa.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.active-search.episodes.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year?->year, 'page' => $currentPage]);
    $identificacaoDocumento = ['Ano letivo' => $year?->year, 'Página da consulta' => $currentPage.' de '.$lastPage];
    $orientacaoDocumento = 'landscape';
@endphp

@section('content')
    <div>
        <p>Ano letivo: {{ $year?->year ?? 'Não selecionado' }}. Página {{ $currentPage }} de {{ $lastPage }}. {{ $total }} episódio(s) selecionado(s).</p>
        <p>Uso institucional restrito. Emitido em {{ now('America/Sao_Paulo')->format('d/m/Y H:i') }}. Ordem alfabética.</p>
    </div>
    @include('active-search.episodes-notice')
    <table class="apoio-tabela">
        <thead><tr><th scope="col">Estudante</th><th scope="col">Situação</th><th scope="col">Responsável</th><th scope="col">Próxima ação</th><th scope="col">Prazo interno</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr><td>{{ $row['student'] }}</td><td>{{ $row['state'] }}@if ($row['transferred']) | Transferência sem resolução automática @endif</td><td>{{ $row['responsible'] }}</td><td>{{ $row['action'] }}</td><td>{{ \Illuminate\Support\Carbon::parse($row['due'])->format('d/m/Y') }} @if ($row['overdue'])<strong class="episodio-prazo-vencido">Prazo vencido</strong>@endif</td></tr>
            @empty
                <tr><td colspan="5">Nenhum episódio em andamento nesta página e ano letivo.</td></tr>
            @endforelse
        </tbody>
    </table>
@endsection
