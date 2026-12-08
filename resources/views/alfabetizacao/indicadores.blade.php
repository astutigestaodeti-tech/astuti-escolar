@extends('layouts.municipal')

@section('title', 'Indicadores protegidos de alfabetização')
@section('body-class', 'pagina-alfabetizacao pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/alfabetizacao.css') }}?v={{ filemtime(public_path('css/alfabetizacao.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $retorno }}">Alfabetização</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Indicadores protegidos</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $consulta['titulo_escopo'] }}</span>
            <h1>Indicadores protegidos de alfabetização</h1>
            <p>Sondagem interna provisória do 1º e 2º ano, não é ICA nem Saeb.</p>
        </div>
    </div>
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-alfabetizacao-filtros">
        <div class="folha-cabecalho"><div><h2 id="titulo-alfabetizacao-filtros">Ano letivo e corte</h2></div></div>
        <div class="folha-corpo">
            @if ($consulta['anos'] !== [])
                <form method="GET" action="{{ $url }}" class="equidade-filtros">
                    <label for="alfabetizacao-indicadores-ano">Ano letivo
                        <select id="alfabetizacao-indicadores-ano" class="entrada" name="ano" required>
                            @foreach ($consulta['anos'] as $opcao)
                                <option value="{{ $opcao['id'] }}" @selected($consulta['ano_id'] === $opcao['id'])>{{ $opcao['ano'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="alfabetizacao-indicadores-corte">Data de referência
                        <input id="alfabetizacao-indicadores-corte" class="entrada" type="date" name="corte" value="{{ $consulta['corte'] }}" aria-describedby="alfabetizacao-corte-ajuda">
                    </label>
                    <button class="botao" type="submit">Consultar</button>
                </form>
                <p id="alfabetizacao-corte-ajuda" class="texto-ajuda">A data padrão é hoje. A distribuição representa a coorte vigente no corte, não uma coorte diferente para cada bimestre. A proteção permanece em qualquer consulta.</p>
                <div class="acoes-linha">
                    @if ($consulta['corte'] !== today()->toDateString())
                        <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => today()->toDateString()]) }}">Consultar com a data de hoje</a>
                    @endif
                    <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte'], 'imprimir' => 1]) }}">Versão para impressão A4</a>
                </div>
            @else
                <p>Nenhum ano letivo cadastrado para consultar os indicadores.</p>
            @endif
            <p><a href="{{ $retorno }}">Voltar à alfabetização</a></p>
        </div>
    </section>
    @if ($consulta['indicadores'] !== null)
        <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-alfabetizacao-resultados">
            <div class="folha-cabecalho"><div><h2 id="titulo-alfabetizacao-resultados">Distribuição e cobertura protegidas</h2></div></div>
            <div class="folha-corpo">@include('alfabetizacao.indicadores-data')</div>
        </section>
    @endif
@endsection
