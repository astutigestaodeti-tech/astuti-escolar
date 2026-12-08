@extends('layouts.municipal')

@section('title', 'Indicadores protegidos TCE-SP')
@section('body-class', 'pagina-tce pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $retorno }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Indicadores protegidos</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $consulta['titulo_escopo'] }}</span>
            <h1>Indicadores protegidos TCE-SP</h1>
            <p>Inventário interno de evidências; não resposta, nota, remessa ou conformidade TCE-SP. Validação provisória C04.</p>
        </div>
    </div>
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-tce-filtros">
        <div class="folha-cabecalho"><div><h2 id="titulo-tce-filtros">Ano letivo e corte</h2></div></div>
        <div class="folha-corpo">
            @if ($consulta['anos'] !== [])
                <form method="GET" action="{{ $url }}" class="equidade-filtros">
                    <label for="tce-indicadores-ano">Ano letivo
                        <select id="tce-indicadores-ano" class="entrada" name="ano" required>
                            @foreach ($consulta['anos'] as $opcao)
                                <option value="{{ $opcao['id'] }}" @selected($consulta['ano_id'] === $opcao['id'])>{{ $opcao['ano'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="tce-indicadores-corte">Data de referência
                        <input id="tce-indicadores-corte" class="entrada" type="date" name="corte" value="{{ $consulta['corte'] }}" aria-describedby="tce-corte-ajuda">
                    </label>
                    <button class="botao" type="submit">Consultar</button>
                </form>
                <p id="tce-corte-ajuda" class="texto-ajuda">A data padrão é hoje. As matrículas comprovadas referem-se ao corte; os consumidores podem usar referências distintas na emissão. A proteção permanece em qualquer consulta.</p>
                <div class="acoes-linha">
                    @if ($consulta['corte'] !== today()->toDateString())
                        <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => today()->toDateString()]) }}">Consultar com a data de hoje</a>
                    @endif
                    <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte'], 'imprimir' => 1]) }}">Versão para impressão A4</a>
                </div>
            @else
                <p>Nenhum ano letivo cadastrado para consultar os indicadores.</p>
            @endif
            <p><a href="{{ $retorno }}">Voltar ao painel da rede</a></p>
        </div>
    </section>
    @if ($consulta['indicadores'] !== null)
        <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-tce-resultados">
            <div class="folha-cabecalho"><div><h2 id="titulo-tce-resultados">Diagnóstico agregado protegido</h2></div></div>
            <div class="folha-corpo">@include('tce.indicadores-data')</div>
        </section>
    @endif
@endsection
