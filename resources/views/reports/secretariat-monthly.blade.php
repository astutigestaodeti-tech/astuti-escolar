@extends('layouts.municipal')

@section('title', 'Relatório mensal da Secretaria')
@section('body-class', 'pagina-relatorio-secretaria')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equipe-multiprofissional.css') }}?v={{ filemtime(public_path('css/equipe-multiprofissional.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/relatorio-secretaria.css') }}?v={{ filemtime(public_path('css/relatorio-secretaria.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug];
    $money = fn ($value) => $value === null ? 'Não informado' : 'R$ '.number_format($value, 2, ',', '.');
    $cents = fn ($value) => $value === null ? 'Não informado' : $money($value / 100);
    $percent = fn ($value) => $value === null ? 'Sem dados' : number_format($value, 1, ',', '.').'%';
    $monthLabel = $month->locale('pt_BR')->isoFormat('MMMM [de] YYYY');
    $perfil = \App\Models\Tenant\InstitutionProfile::current();
@endphp

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Gestão municipal</span><h1>Relatório mensal da Secretaria</h1><p>Consolidação institucional para o prefeito e a Câmara, sem informações nominais de estudantes.</p></div>
        @if ($data)<a class="botao" href="{{ route('secretariat.monthly.index', [...$params, 'mes' => $month->format('Y-m'), 'ano' => $year->id, 'imprimir' => 1]) }}">Imprimir / salvar PDF A4</a>@endif
    </div>
    <section class="folha relatorio-secretaria-filtros">
        <div class="folha-cabecalho"><div><h2>Competência</h2><p>Selecione o mês de referência e, quando necessário, o ano letivo.</p></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('secretariat.monthly.index', $params) }}" class="secretaria-form">
                <label>Mês e ano <input class="entrada" type="month" name="mes" value="{{ $month->format('Y-m') }}" max="{{ today()->format('Y-m') }}" required></label>
                @if ($years->isNotEmpty())
                    <label>Ano letivo
                        <select class="entrada" name="ano">
                            <option value="">Automático quando inequívoco</option>
                            @foreach ($years as $candidate)
                                <option value="{{ $candidate->id }}" @selected($selected === $candidate->id)>{{ $candidate->year }} · {{ \App\Academics\SchoolYearReference::forYear($candidate)->label() }} ({{ $candidate->start_date->format('d/m/Y') }} a {{ $candidate->end_date->format('d/m/Y') }})</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                <button class="botao secundario" type="submit">Consultar</button>
            </form>
            @if ($errors->any())<p class="erro" role="alert">{{ $errors->first() }}</p>@endif
            <p class="texto-ajuda">Para gerar o PDF, use o botão de impressão e selecione Salvar como PDF, papel A4 e orientação retrato. Desative os cabeçalhos e rodapés do navegador.</p>
        </div>
    </section>
    @if (! $data)
        <section class="folha"><div class="folha-cabecalho"><h2>{{ $years->isEmpty() ? 'Ano letivo não cadastrado' : 'Escolha o ano letivo' }}</h2></div><div class="folha-corpo"><p role="alert">{{ $selectionWarning }}</p></div></section>
    @else
        @include('reports.partials.secretariat-monthly-data')
    @endif
@endsection
