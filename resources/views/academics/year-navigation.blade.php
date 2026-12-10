@extends('layouts.municipal')

@section('title', $title)

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Configuração da rede</span><h1>{{ $title }}</h1><p>Escolha o ano letivo.</p></div>
    </div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Anos letivos</h2></div>
        <div class="folha-corpo">
            @forelse ($years as $year)
                <p><a href="{{ route($destination, ['municipio' => $municipality->slug, 'ano' => $year->id]) }}">{{ $year->year }}</a> · {{ match ($year->status) { 'active' => 'Aberto', 'planned' => 'Planejado', 'completed' => 'Encerrado', default => 'Outro estado' } }}</p>
            @empty
                <p>Nenhum ano letivo cadastrado. <a href="{{ route('academic.school-years.index', ['municipio' => $municipality->slug]) }}">Consultar anos letivos</a>.</p>
            @endforelse
        </div>
    </section>
@endsection
