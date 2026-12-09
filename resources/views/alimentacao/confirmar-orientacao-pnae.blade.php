@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao pagina-confirmacao-pnae')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug];
@endphp
@section('title', 'Confirmar orientação alimentar')
@section('trilha')
<a href="{{ route('meals.confirmation.index', $params) }}">Fila de confirmação técnica</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Conferir orientação</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Nutrição PNAE</span><h1>Confirmar orientação alimentar</h1><p>Confira o vínculo, os itens e a base documental. Não registre conteúdo clínico nesta tela.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Orientação pendente</h2></div></div>
    <div class="folha-corpo">
        <p><strong>Aluno:</strong> {{ $row->full_name }}</p>
        <p><strong>Escola:</strong> {{ $row->school_name }}</p>
        <p><strong>Turma / ano:</strong> {{ $row->class_name ?? 'Sem turma comprovada' }} / {{ $row->year }}</p>
        <p><strong>Início:</strong> {{ \Illuminate\Support\Carbon::parse($row->valid_from)->format('d/m/Y') }}</p>
    </div>
    <div class="rolagem alimentacao-rolagem"><table class="tabela alimentacao-tabela">
        <thead><tr><th scope="col">Versão / código</th><th scope="col">Tipo de ação</th><th scope="col">Orientação operacional</th></tr></thead>
        <tbody>@foreach($items as $item)
            <tr><th scope="row">{{ $item->catalog_version }} / {{ $item->code }}</th><td>{{ $actions[(int) $item->action_kind] }}</td><td>{{ $item->operational_label }}</td></tr>
        @endforeach</tbody>
    </table></div>
</section>
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Confirmação técnica individual</h2><p>Informe somente a categoria e a data da documentação conferida, dentro do ano letivo até hoje.</p></div></div>
    <div class="folha-corpo">
        <form class="alimentacao-form" method="POST" action="{{ route('meals.confirmation.store', [...$params, 'orientacao' => $row->id]) }}" autocomplete="off">
            @csrf
            <label>Base documental <select class="entrada" name="base" required><option value="">Selecione</option>
                @foreach($bases as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select></label>
            <label>Data do documento <input class="entrada" type="date" name="data_documento" min="{{ $row->start_date }}" max="{{ $today }}" required></label>
            <button class="botao" type="submit">Confirmar orientação</button>
        </form>
        <p class="texto-ajuda">A cozinha somente recebe orientações confirmadas e vigentes. A confirmação não envia documentos, diagnósticos ou dados clínicos.</p>
    </div>
</section>
@endsection
