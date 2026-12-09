@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php($params = ['municipio' => $municipality->slug])
@section('title', 'Catálogo de orientações alimentares')
@section('trilha')
<a href="{{ route('meals.nutritionist.index', $params) }}">Área da nutricionista</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Catálogo de orientações</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Responsável técnica</span><h1>Catálogo de orientações alimentares</h1><p>Orientações operacionais genéricas, sem dados individuais ou clínicos.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Versões do catálogo</h2><p>{{ $latest === null ? 'Nenhuma versão publicada.' : 'Versão publicada mais recente: '.$latest.'.' }} As versões publicadas não podem ser alteradas.</p></div></div>
    <div class="folha-corpo">
        <form method="POST" action="{{ route('meals.catalog.create', $params) }}" class="alimentacao-form">
            @csrf
            <button class="botao" type="submit">Criar rascunho vazio</button>
        </form>
    </div>
    @if($versions->isEmpty())
        <div class="folha-corpo"><p>Nenhuma versão cadastrada.</p></div>
    @else
        <div class="rolagem alimentacao-rolagem">
            <table class="tabela alimentacao-tabela">
                <thead><tr><th scope="col">Versão</th><th scope="col">Estado</th><th scope="col">Itens</th><th scope="col">Consulta</th></tr></thead>
                <tbody>
                    @foreach($versions as $version)
                        <tr><th scope="row">{{ $version->catalog_version }}</th>
                            <td>{{ $version->status === 'published' ? 'Publicada' : 'Rascunho' }}</td>
                            <td>{{ $version->item_count }}</td>
                            <td><a class="botao secundario" href="{{ route('meals.catalog.show', [...$params, 'versao' => $version->catalog_version]) }}">Abrir versão {{ $version->catalog_version }}</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="folha-corpo">{{ $versions->links('pagination.astuti', ['rotulo' => 'Páginas das versões do catálogo']) }}</div>
    @endif
</section>
@endsection
