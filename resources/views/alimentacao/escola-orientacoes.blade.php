@extends('layouts.municipal')
@section('body-class', 'pagina-alimentacao pagina-orientacoes-individuais')
@push('head')
<link rel="stylesheet" href="{{ asset('css/alimentacao.css') }}?v={{ filemtime(public_path('css/alimentacao.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp
@section('title', 'Orientações alimentares individuais')
@section('trilha')
<a href="{{ route('school.meals.index', $params) }}">{{ $school->name }} - Alimentação escolar</a>
<x-icon name="seta" :size="16" /><span aria-current="page">Orientações individuais</span>
@endsection
@section('content')
<div class="folha-titulo"><div><span class="contexto">{{ $school->name }}</span><h1>Orientações alimentares individuais</h1><p>Registro administrativo da escola. Somente a nutricionista autorizada pode confirmar a orientação.</p></div></div>
@if(session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
@if($errors->any())<div class="erro" role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Consultar orientações</h2><p>Orientações pendentes não são disponibilizadas à cozinha.</p></div></div>
    <div class="folha-corpo">
        <form method="GET" action="{{ route('school.meals.orientations.index', $params) }}" class="alimentacao-form">
            <label>Estado <select class="entrada" name="estado"><option value="">Todos</option>
                @foreach($states as $key => $label)<option value="{{ $key }}" @selected(($filter['estado'] ?? '') === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <button type="submit" class="botao">Consultar</button>
        </form>
        @if($latest !== null)
            <div class="alimentacao-links"><a class="botao" href="{{ route('school.meals.orientations.select', $params) }}">Registrar nova orientação</a></div>
        @else
            <p>Não há catálogo publicado. Aguarde a publicação pela responsável técnica para realizar novos registros.</p>
        @endif
    </div>
    @if($rows->isEmpty())
        <div class="folha-corpo"><p>Nenhuma orientação encontrada.</p></div>
    @else
        <div class="rolagem alimentacao-rolagem"><table class="tabela alimentacao-tabela">
            <thead><tr><th scope="col">Aluno</th><th scope="col">Turma do vínculo / ano</th><th scope="col">Estado</th><th scope="col">Vigência</th><th scope="col">Consulta</th></tr></thead>
            <tbody>
            @foreach($rows as $row)
                <tr><th scope="row">{{ $row->full_name }}</th><td>{{ $row->class_name ?? 'Não informada' }} / {{ $row->year }}</td>
                    <td>{{ $states[$row->status] }}@if($row->status === 'confirmed' && $row->valid_from > $today)<small>Início futuro</small>@elseif($row->status === 'confirmed' && ($row->end_date === null || $row->end_date < $today || $row->ended_at !== null))<small>Confira a vigência do vínculo e do ano letivo</small>@endif</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($row->valid_from)->format('d/m/Y') }} a {{ $row->valid_until ? \Illuminate\Support\Carbon::parse($row->valid_until)->format('d/m/Y') : 'sem fim registrado' }}</td>
                    <td><a class="botao secundario" href="{{ route('school.meals.orientations.show', [...$params, 'orientacao' => $row->id]) }}">Consultar</a></td>
                </tr>
            @endforeach
            </tbody></table></div>
        <div class="folha-corpo">{{ $rows->links('pagination.astuti', ['rotulo' => 'Páginas das orientações']) }}</div>
    @endif
</section>
@endsection
