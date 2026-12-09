@extends('layouts.municipal')

@section('title', 'Rubrica de alfabetização - versão '.$version->version)
@section('body-class', 'pagina-alfabetizacao pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/alfabetizacao.css') }}?v={{ filemtime(public_path('css/alfabetizacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'versao' => $version->id];
@endphp

@section('trilha')
    <a href="{{ route('literacy.rubrics.index', ['municipio' => $municipality->slug]) }}">Rubricas</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Versão {{ $version->version }}</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Gestão municipal</span><h1>Rubrica versão {{ $version->version }}</h1><p>{{ $rotulo }}</p></div>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha equidade-indicadores-protegidos">
        <div class="folha-cabecalho"><div><h2>{{ $version->status === 'published' ? 'Publicada - somente consulta' : 'Rascunho' }}</h2><p>Os códigos são identificadores, não notas nem uma escala de desempenho.</p></div></div>
        <div class="folha-corpo">
            <p>O código 0 significa Não observado, em cada domínio. Os critérios de versões distintas não são automaticamente equivalentes.</p>
            @include('alfabetizacao.rubrica-niveis')
            @if ($version->status === 'published')
                <div class="acoes-linha">
                    <a class="botao secundario" href="{{ route('literacy.rubrics.show', [...$params, 'imprimir' => 1]) }}">Versão para impressão A4</a>
                </div>
            @endif
        </div>
    </section>
    @if ($version->status === 'draft')
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Incluir nível no rascunho</h2><p>Depois de incluído, o nível não pode ser alterado ou excluído, mesmo no rascunho.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('literacy.rubrics.level', $params) }}" class="alfabetizacao-form">
                    @csrf
                    <label>Domínio <select class="entrada" name="dominio" required><option value="">Selecione</option>@foreach ($dominios as $codigo => $titulo)<option value="{{ $codigo }}">{{ $titulo }}</option>@endforeach</select></label>
                    <label>Código <input class="entrada" name="codigo" type="number" min="0" max="32767" step="1" required></label>
                    <label>Rótulo <input class="entrada" name="rotulo" type="text" minlength="3" maxlength="80" required></label>
                    <label>Descrição pedagógica <input class="entrada" name="descricao" type="text" minlength="3" maxlength="500" required></label>
                    <button class="botao" type="submit">Incluir nível</button>
                </form>
                <p class="texto-ajuda">Use o rótulo exato Não observado para o código 0. Não use nomes, diagnósticos ou dados individuais. Confira os textos antes de gravar.</p>
            </div>
        </section>
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Publicar rubrica</h2><p>A publicação é definitiva e exige confirmação recente do segundo fator.</p></div></div>
            <div class="folha-corpo">
                @if ($completa)
                    <p>Os dois domínios têm o código 0 e pelo menos um código positivo. Confira todos os critérios: publicar não certifica a metodologia.</p>
                    <form method="POST" action="{{ route('literacy.rubrics.publish', $params) }}" class="alfabetizacao-publicar">
                        @csrf
                        <label class="alfabetizacao-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a publicação definitiva desta versão.</label>
                        <div class="acoes-linha"><button class="botao" type="submit">Publicar rubrica</button></div>
                    </form>
                @else
                    <p role="status">Inclua o código 0 e pelo menos um código positivo em cada domínio antes de publicar.</p>
                @endif
            </div>
        </section>
    @endif
@endsection
