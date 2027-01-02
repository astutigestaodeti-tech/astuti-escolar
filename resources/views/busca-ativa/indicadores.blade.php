@extends('layouts.municipal')

@section('title', 'Indicadores da busca ativa')
@section('body-class', 'pagina-busca-ativa pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $retorno }}">Busca ativa</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Indicadores</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $consulta['titulo_escopo'] }}</span>
            <h1>Indicadores da busca ativa</h1>
            <p>Triagens da busca ativa na rede, para acompanhamento. Não substituem a frequência oficial.</p>
        </div>
    </div>
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-busca-ativa-filtros">
        <div class="folha-cabecalho"><div><h2 id="titulo-busca-ativa-filtros">Ano letivo e corte</h2></div></div>
        <div class="folha-corpo">
            @if ($consulta['anos'] !== [])
                <form method="GET" action="{{ $url }}" class="equidade-filtros">
                    <label for="busca-ativa-indicadores-ano">Ano letivo
                        <select id="busca-ativa-indicadores-ano" class="entrada" name="ano" required>
                            @foreach ($consulta['anos'] as $opcao)
                                <option value="{{ $opcao['id'] }}" @selected($consulta['ano_id'] === $opcao['id'])>{{ $opcao['ano'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="busca-ativa-indicadores-corte">Data de referência
                        <input id="busca-ativa-indicadores-corte" class="entrada" type="date" name="corte" value="{{ $consulta['corte'] }}" aria-describedby="busca-ativa-corte-ajuda">
                    </label>
                    <button class="botao" type="submit">Consultar</button>
                </form>
                <p id="busca-ativa-corte-ajuda" class="texto-ajuda">Data usada nesta consulta: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. A data padrão é hoje; quando o ano letivo escolhido já terminou, é o último dia dele. O diagnóstico compara a triagem antiga e a atual nas matrículas da data escolhida, com parâmetros na emissão. A proteção permanece em qualquer consulta.</p>
                @if ($consulta['corte'] !== today()->toDateString())
                    <p><a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => today()->toDateString()]) }}">Consultar com a data de hoje</a></p>
                @endif
                <p><a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte'], 'imprimir' => 1]) }}">Versão para impressão A4</a></p>
            @else
                <p>Nenhum ano letivo cadastrado para consultar os indicadores.</p>
            @endif
            <p><a href="{{ $retorno }}">Voltar à busca ativa</a></p>
        </div>
    </section>
    @if ($consulta['indicadores'] !== null)
        <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-busca-ativa-resultados">
            <div class="folha-cabecalho"><div><h2 id="titulo-busca-ativa-resultados">Diagnóstico agregado protegido</h2></div></div>
            <div class="folha-corpo">@include('busca-ativa.indicadores-data')</div>
        </section>
    @endif
@endsection
