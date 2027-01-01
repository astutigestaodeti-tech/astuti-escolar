@extends('layouts.municipal')

@section('title', 'Cozinhas escolares')
@section('body-class', 'pagina-alimentacao cozinha-unidades')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/cardapio-versionado.css') }}?v={{ filemtime(public_path('css/cardapio-versionado.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Alimentação escolar</span>
            <h1>Cozinhas escolares</h1>
            <p>Escolha a escola em que você vai trabalhar hoje.</p>
        </div>
    </div>
    @if ($schools->isEmpty())
        <section class="folha"><div class="folha-corpo"><p class="vazio">Nenhuma escola ativa disponível para o seu perfil.</p></div></section>
    @else
        <ul class="cozinha-unidades-lista">
            @foreach ($schools as $school)
                <li>
                    <h2><x-icon name="escola" :size="18" /> {{ $school->name }}</h2>
                    <div class="acoes">
                        <a class="botao" href="{{ route('school.meals.operational', ['municipio' => $municipio, 'escola' => $school->id]) }}">Orientações do dia</a>
                        <a class="botao secundario" href="{{ route('school.meals.versioned.index', ['municipio' => $municipio, 'escola' => $school->id]) }}">Cardápio do dia</a>
                        <a class="botao secundario" href="{{ route('school.meals.execution.index', ['municipio' => $municipio, 'escola' => $school->id]) }}">Execução das refeições</a>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
@endsection
