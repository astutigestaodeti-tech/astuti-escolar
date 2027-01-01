@extends('layouts.documento')

@section('title', 'Lista de episódios de busca ativa em andamento')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/episodios-busca-ativa.css') }}?v={{ filemtime(public_path('css/episodios-busca-ativa.css')) }}">
@endpush

@php
    $voltarDocumento = route('school.active-search.episodes.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year?->year, 'page' => $currentPage]);
    $identificacaoDocumento = ['Ano letivo' => $year?->year ?? 'Não selecionado'];
    $orientacaoDocumento = 'landscape';
@endphp

@section('content')
    @if ($total === 0)
        <p class="vazio">Nenhum episódio em andamento neste ano letivo. Os episódios são abertos na tela Busca ativa, na ficha de cada estudante.</p>
    @else
    <table class="apoio-tabela">
        <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Estudante</th><th scope="col">Situação</th><th scope="col">Responsável</th><th scope="col">Próxima ação</th><th scope="col">Prazo interno</th></tr></thead>
        <tbody>
            @foreach ($rows as $row)
                <tr><td class="numero">{{ $loop->iteration }}</td><td>{{ $row['student'] }}</td><td>{{ $row['state'] }}@if ($row['transferred']) | Transferência sem resolução automática @endif</td><td>{{ $row['responsible'] }}</td><td>{{ $row['action'] }}</td><td>{{ \Illuminate\Support\Carbon::parse($row['due'])->format('d/m/Y') }} @if ($row['overdue'])<strong class="episodio-prazo-vencido">Prazo vencido</strong>@endif</td></tr>
            @endforeach
        </tbody>
        <tfoot><tr><th scope="row" colspan="6">Total: {{ $total }} {{ $total === 1 ? 'episódio' : 'episódios' }} em andamento.</th></tr></tfoot>
    </table>
    @endif
@endsection
