@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao pagina-orientacoes-individuais')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp
@section('title', 'Consultar orientação alimentar')
@section('trilha')
<a href="{{ route('school.meals.orientations.index', $params) }}">Orientações individuais</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Consultar orientação</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">{{ $school->name }}</span><h1>Consultar orientação alimentar</h1><p>O histórico das orientações é preservado.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>{{ $states[$row->status] }}</h2></div></div>
    <div class="folha-corpo">
        <p><strong>Aluno:</strong> {{ $row->full_name }}</p>
        <p><strong>Turma do vínculo:</strong> {{ $row->class_name ?? 'Não informada' }} / {{ $row->year }}</p>
        <p><strong>Início:</strong> {{ \Illuminate\Support\Carbon::parse($row->valid_from)->format('d/m/Y') }}</p>
        <p><strong>Fim exclusivo:</strong> {{ $row->valid_until ? \Illuminate\Support\Carbon::parse($row->valid_until)->format('d/m/Y') : 'Sem fim registrado' }}</p>
        @if($row->status === 'pending')<p>Aguardando confirmação técnica. Não consta no quadro operacional da cozinha.</p>@endif
    </div>
    <div class="rolagem alimentacao-rolagem"><table class="tabela alimentacao-tabela">
        <thead><tr><th scope="col">Versão</th><th scope="col">Código</th><th scope="col">Tipo de ação</th><th scope="col">Orientação</th></tr></thead>
        <tbody>@forelse($items as $item)
            <tr><td>{{ $item->catalog_version }}</td><th scope="row">{{ $item->code }}</th><td>{{ $actions[(int) $item->action_kind] }}</td><td>{{ $item->operational_label }}</td></tr>
        @empty<tr><td colspan="4">Nenhum item disponível.</td></tr>@endforelse</tbody>
    </table></div>
</section>
@if($row->status !== 'closed')
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Encerrar orientação</h2><p>O encerramento é administrativo e não elimina o histórico. A cozinha deixa de receber orientações encerradas.</p></div></div>
        <div class="folha-corpo">
            @if($limit === null || $limit < $row->valid_from)
                <p>Não há data final válida disponível. Confira a vigência do vínculo e do ano letivo.</p>
            @else
                <form method="POST" action="{{ route('school.meals.orientations.close', [...$params, 'orientacao' => $row->id]) }}" class="alimentacao-form">
                    @csrf
                    <label>Fim exclusivo <input class="entrada" type="date" name="fim" required min="{{ $row->valid_from }}" max="{{ $limit }}" value="{{ $defaultEnd }}"></label>
                    <label>Confirmação <select class="entrada" name="confirmacao" required><option value="">Selecione</option><option value="1">Confirmo o encerramento</option></select></label>
                    <button class="botao" type="submit">Confirmar encerramento</button>
                </form>
            @endif
        </div>
    </section>
@endif
@endsection
