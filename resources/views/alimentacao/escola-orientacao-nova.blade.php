@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao pagina-orientacoes-individuais')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp
@section('title', 'Registrar orientação alimentar')
@section('trilha')
<a href="{{ route('school.meals.orientations.index', $params) }}">Orientações individuais</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Novo registro</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">{{ $school->name }}</span><h1>Registrar orientação alimentar</h1><p>O registro ficará pendente até confirmação da nutricionista autorizada.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Vínculo selecionado</h2></div></div>
    <div class="folha-corpo"><p><strong>Aluno:</strong> {{ $entry->full_name }}</p><p><strong>Turma:</strong> {{ $entry->class_name ?? 'Não informada' }} / {{ $entry->year }}</p>
        <div class="alimentacao-links"><a class="botao secundario" href="{{ route('school.meals.orientations.select', $params) }}">Escolher outro vínculo</a></div>
    </div>
</section>
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Itens do catálogo publicado</h2><p>Selecione somente orientações operacionais. Nenhum diagnóstico, documento ou texto clínico é registrado nesta tela.</p></div></div>
    <div class="folha-corpo">
        @if($latest === null || $items->isEmpty())
            <p>Não há itens publicados disponíveis.</p>
        @else
            <p>Versão {{ $latest }}. Se outra versão for publicada antes do envio, a seleção deverá ser refeita.</p>
            <form method="POST" action="{{ route('school.meals.orientations.store', [...$params, 'matricula' => $entry->id]) }}" class="alimentacao-form" autocomplete="off">
                @csrf
                <input type="hidden" name="versao" value="{{ $latest }}">
                <label>Início da vigência <input class="entrada" type="date" name="inicio" required min="{{ max($entry->start_date, $entry->started_at) }}" max="{{ $entry->end_date }}" value="{{ min($entry->end_date, max($today, $entry->start_date, $entry->started_at)) }}"></label>
                <label class="alimentacao-largo">Orientações operacionais
                    <select class="entrada" name="itens[]" multiple size="8" required>
                        @foreach($items as $item)<option value="{{ $item->code }}">{{ $item->code }} - {{ $actions[(int) $item->action_kind] }}: {{ $item->operational_label }}</option>@endforeach
                    </select>
                    <small>Selecione um ou mais itens. No computador, use Ctrl ou Command para selecionar vários.</small>
                </label>
                <button class="botao" type="submit">Registrar orientação pendente</button>
            </form>
        @endif
    </div>
</section>
@endsection
