@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php($params = ['municipio' => $municipality->slug])
@section('title', 'Área da nutricionista')
@section('trilha')
<span aria-current="page">Área da nutricionista</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Nutrição PNAE</span><h1>Área da nutricionista</h1><p>Acesso técnico restrito à alimentação escolar.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Funções disponíveis</h2></div></div>
    <div class="folha-corpo">
        @if($canManageCatalog || ($canConfirmOrientations ?? false))
            <div class="alimentacao-links"><a class="botao" href="{{ route('meals.versioned.index', $params) }}">Cardápio versionado</a></div>
        @endif
        @if($canManageCatalog)
            <p>Você pode administrar o catálogo de orientações como responsável técnica vigente.</p>
            <div class="alimentacao-links"><a class="botao" href="{{ route('meals.catalog.index', $params) }}">Catálogo de orientações</a></div>
        @else
            <p>O catálogo é restrito à responsável técnica vigente.</p>
        @endif
        @if($canConfirmOrientations ?? false)
            <div class="alimentacao-links"><a class="botao" href="{{ route('meals.execution.index', $params) }}">Execução das refeições - rede</a></div>
            <div class="alimentacao-links"><a class="botao" href="{{ route('meals.confirmation.index', $params) }}">Fila de confirmação técnica</a></div>
        @else
            <p>Nenhuma autoridade técnica vigente para confirmação individual.</p>
        @endif
    </div>
</section>
@endsection
