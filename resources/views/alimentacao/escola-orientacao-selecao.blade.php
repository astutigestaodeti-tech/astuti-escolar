@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao pagina-orientacoes-individuais')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp
@section('title', 'Selecionar vínculo escolar')
@section('trilha')
<a href="{{ route('school.meals.orientations.index', $params) }}">Orientações individuais</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Selecionar vínculo</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">{{ $school->name }}</span><h1>Selecionar vínculo escolar</h1><p>Confira aluno, turma e ano letivo antes de registrar a orientação.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Alunos com vínculo disponível</h2></div></div>
    <form class="busca" method="POST" action="{{ route('school.meals.orientations.search', $params) }}" role="search" autocomplete="off">
        @csrf
        <div class="campo">
            <x-icon name="busca" :size="18" />
            <label class="sr-only" for="busca-orientacao-aluno">Nome do aluno</label>
            <input id="busca-orientacao-aluno" type="search" name="nome" placeholder="Nome do aluno" minlength="2" maxlength="120" required autocomplete="off">
        </div>
        <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Pesquisar</button>
    </form>
    <div class="folha-corpo">
        <div class="alimentacao-links"><a class="botao secundario" href="{{ route('school.meals.orientations.select', $params) }}">Ver todos</a></div>
        @if($searched && $entries->count() > 50)<p>Mais de 50 resultados. Refine a pesquisa pelo nome.</p>@endif
    </div>
    @if($entries->isEmpty())
        <div class="folha-corpo"><p>Nenhum vínculo encontrado.</p></div>
    @else
        <div class="rolagem alimentacao-rolagem"><table class="tabela alimentacao-tabela">
            <thead><tr><th scope="col">Aluno</th><th scope="col">Turma</th><th scope="col">Ano</th><th scope="col">Ação</th></tr></thead>
            <tbody>
                @foreach($searched ? $entries->take(50) : $entries as $entry)
                    <tr><th scope="row">{{ $entry->full_name }}</th><td>{{ $entry->class_name ?? 'Não informada' }}</td><td>{{ $entry->year }}</td>
                        <td><a class="botao secundario" href="{{ route('school.meals.orientations.create', [...$params, 'matricula' => $entry->id]) }}">Selecionar</a></td></tr>
                @endforeach
            </tbody></table></div>
        @unless($searched)<div class="folha-corpo">{{ $entries->links('pagination.astuti', ['rotulo' => 'Páginas dos vínculos']) }}</div>@endunless
    @endif
</section>
@endsection
