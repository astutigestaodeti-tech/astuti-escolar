@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao pagina-confirmacao-pnae')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug];
@endphp
@section('title', 'Fila de confirmação técnica')
@section('trilha')
<a href="{{ route('meals.nutritionist.index', $params) }}">Área da nutricionista</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Confirmação técnica</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Nutrição PNAE</span><h1>Fila de confirmação técnica</h1><p>Orientações pendentes das escolas que você atende. Confira individualmente os itens antes de confirmar.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Orientações pendentes</h2><p>A fila não substitui a avaliação profissional. Não há confirmação em lote.</p></div></div>
    <div class="folha-corpo">
        <form method="GET" class="alimentacao-form" action="{{ route('meals.confirmation.index', $params) }}">
            <label>Escola <select class="entrada" name="escola"><option value="">Todas as suas escolas</option>
                @foreach($schools as $school)<option value="{{ $school->id }}" @selected(($filter['escola'] ?? '') === $school->id)>{{ $school->name }}</option>@endforeach
            </select></label>
            <button class="botao" type="submit">Consultar</button>
        </form>
    </div>
    @if($rows->isEmpty())
        <div class="folha-corpo"><p>Nenhuma orientação pendente disponível.</p></div>
    @else
        <div class="rolagem alimentacao-rolagem"><table class="tabela alimentacao-tabela">
            <thead><tr><th scope="col">Aluno</th><th scope="col">Escola</th><th scope="col">Turma / ano</th><th scope="col">Início</th><th scope="col">Itens operacionais</th><th scope="col">Ação</th></tr></thead>
            <tbody>@foreach($rows as $row)
                <tr><th scope="row">{{ $row->full_name }}</th><td>{{ $row->school_name }}</td><td>{{ $row->class_name ?? 'Sem turma comprovada' }} / {{ $row->year }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->valid_from)->format('d/m/Y') }}</td>
                    <td><ul>@foreach($items->get($row->id, collect()) as $item)<li>{{ $actions[(int) $item->action_kind] }}: {{ $item->operational_label }}</li>@endforeach</ul></td>
                    <td><a class="botao secundario" href="{{ route('meals.confirmation.show', [...$params, 'orientacao' => $row->id]) }}">Conferir</a></td>
                </tr>
            @endforeach</tbody>
        </table></div>
        <div class="folha-corpo">{{ $rows->links('pagination.astuti', ['rotulo' => 'Páginas da fila técnica']) }}</div>
    @endif
</section>
@endsection
