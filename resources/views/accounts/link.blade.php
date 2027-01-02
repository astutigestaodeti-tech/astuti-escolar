@extends('layouts.municipal')

@section('title', 'Link de acesso')

@php $base = ['municipio' => $municipality->slug]; @endphp

@section('trilha')
    <a href="{{ route('accounts.index', $base) }}">Usuários e permissões</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('accounts.edit', [...$base, 'usuario' => $conta->id]) }}">{{ $conta->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Link de acesso</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Usuários e permissões</span>
            <h1>Link de acesso de {{ $conta->name }}</h1>
            <p>Entregue este link só a {{ $conta->name }} ({{ $conta->email }}). Ele aparece apenas agora e vale até {{ $validade->format('d/m/Y') }} às {{ $validade->format('H:i') }}.</p>
        </div>
    </div>
    <section class="folha">
        <div class="folha-corpo">
            <label class="rotulo" for="link-acesso">Link</label>
            <input class="entrada" id="link-acesso" value="{{ $url }}" readonly>
            <p class="texto-ajuda">Copie e mande por um canal da Prefeitura. Se o link vazar, gere outro: o novo cancela este.</p>
            <a class="botao secundario" href="{{ route('accounts.edit', [...$base, 'usuario' => $conta->id]) }}">Voltar à conta</a>
        </div>
    </section>
@endsection
