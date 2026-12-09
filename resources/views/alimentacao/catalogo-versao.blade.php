@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php($params = ['municipio' => $municipality->slug])
@section('title', 'Versão do catálogo')
@section('trilha')
<a href="{{ route('meals.catalog.index', $params) }}">Catálogo de orientações</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Versão {{ $version->catalog_version }}</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">Responsável técnica</span><h1>Versão {{ $version->catalog_version }}</h1><p>{{ $version->status === 'published' ? 'Publicada - somente leitura.' : 'Rascunho - inclusão de itens e publicação.' }}</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Itens operacionais</h2></div></div>
    @if($items->isEmpty())
        <div class="folha-corpo"><p>Nenhum item cadastrado.</p></div>
    @else
        <div class="rolagem alimentacao-rolagem">
            <table class="tabela alimentacao-tabela">
                <thead><tr><th scope="col">Código</th><th scope="col">Tipo de ação</th><th scope="col">Orientação operacional</th></tr></thead>
                <tbody>
                    @foreach($items as $item)
                        <tr><th scope="row">{{ $item->code }}</th><td>{{ $actions[(int) $item->action_kind] }}</td><td>{{ $item->operational_label }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@if($version->status === 'draft')
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Incluir item</h2><p>Use somente instruções genéricas para a execução da alimentação. Não informe nomes, diagnósticos, CID ou outros dados individuais.</p></div></div>
        <div class="folha-corpo">
            <form method="POST" action="{{ route('meals.catalog.item', [...$params, 'versao' => $version->catalog_version]) }}" class="alimentacao-form" autocomplete="off">
                @csrf
                <label>Código <input class="entrada" type="number" name="codigo" min="1" max="2147483647" required></label>
                <label>Tipo de ação <select class="entrada" name="acao" required>
                    <option value="">Selecione</option>
                    @foreach($actions as $code => $action)<option value="{{ $code }}">{{ $action }}</option>@endforeach
                </select></label>
                <label class="alimentacao-largo">Orientação operacional <input class="entrada" name="rotulo" minlength="3" maxlength="120" required></label>
                <button class="botao" type="submit">Incluir item</button>
            </form>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Publicar versão</h2><p>Depois de publicada, a versão será imutável. Confira todos os itens antes de confirmar.</p></div></div>
        <div class="folha-corpo">
            @if($items->isEmpty())
                <p>Inclua pelo menos um item antes de publicar.</p>
            @else
                <form method="POST" action="{{ route('meals.catalog.publish', [...$params, 'versao' => $version->catalog_version]) }}" class="alimentacao-form">
                    @csrf
                    <label>Confirmação <select class="entrada" name="confirmacao" required><option value="">Selecione</option><option value="1">Confirmo a publicação</option></select></label>
                    <button class="botao" type="submit">Publicar versão</button>
                </form>
            @endif
        </div>
    </section>
@else
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Criar nova versão</h2><p>A cópia não altera a versão publicada nem as orientações que a referenciam.</p></div></div>
        <div class="folha-corpo">
            <form method="POST" action="{{ route('meals.catalog.create', $params) }}" class="alimentacao-form">
                @csrf
                <input type="hidden" name="copiar" value="{{ $version->catalog_version }}">
                <button class="botao" type="submit">Criar rascunho a partir desta versão</button>
            </form>
        </div>
    </section>
@endif
@endsection
