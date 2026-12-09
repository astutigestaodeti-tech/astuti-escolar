@extends('layouts.municipal')
@section('title', 'Encerrar atribuição')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug];
@endphp
@section('trilha')
<a href="{{ route('meals.nutritionists.index', $params) }}">Gestão de nutricionistas</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Encerrar atribuição</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Gestão municipal</span><h1>Encerrar atribuição</h1><p>Confira o profissional e a abrangência antes de confirmar. O histórico será preservado.</p></div></div>
<section class="folha">
    <div class="folha-cabecalho"><div><h2>{{ $types[(int) $assignment->assignment_type] }}</h2></div></div>
    <div class="folha-corpo">
        <p><strong>Profissional:</strong> {{ $professional ?? 'Cadastro indisponível' }}</p>
        <p><strong>Região do CRN:</strong> {{ $assignment->crn_region }}ª região</p>
        <p><strong>Início:</strong> {{ \Illuminate\Support\Carbon::parse($assignment->valid_from)->format('d/m/Y') }}</p>
        <p><strong>Abrangência:</strong> {{ $schools->isEmpty() ? 'Rede municipal' : $schools->implode(', ') }}</p>
        @if($assignment->valid_until === null)
            <form method="POST" action="{{ route('meals.nutritionists.close', [...$params, 'atribuicao' => $assignment->id]) }}" class="alimentacao-form">
                @csrf
                <label>Fim da vigência (exclusivo)
                    <input class="entrada" type="date" name="fim" min="{{ $assignment->valid_from }}" value="{{ max($today, $assignment->valid_from) }}" required>
                    <small>A atribuição deixa de vigorar nessa data. O fim igual ao início cancela a vigência.</small>
                </label>
                <label class="alimentacao-largo">Confirmação
                    <select class="entrada" name="confirmacao" required><option value="">Selecione</option><option value="1">Confirmo o encerramento</option></select>
                </label>
                <button class="botao" type="submit">Confirmar encerramento</button>
            </form>
        @else
            <p>Fim registrado: {{ \Illuminate\Support\Carbon::parse($assignment->valid_until)->format('d/m/Y') }}.</p>
        @endif
        <div class="alimentacao-links"><a class="botao secundario" href="{{ route('meals.nutritionists.index', $params) }}">Voltar às atribuições</a></div>
    </div>
</section>
@endsection
