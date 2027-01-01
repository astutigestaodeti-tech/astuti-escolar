@extends('layouts.municipal')

@section('title', 'Indicadores para o TCE-SP (IEG-M i-Educ)')
@section('body-class', 'pagina-tce pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $retorno }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Indicadores para o TCE-SP</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $consulta['titulo_escopo'] }}</span>
            <h1>Indicadores para o TCE-SP (IEG-M i-Educ)</h1>
            <p>Números do sistema para conferir antes de responder ao questionário do Tribunal de Contas. Uso interno da Secretaria.</p>
        </div>
    </div>
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    @if ($consulta['anos'] !== [])
        <form method="GET" action="{{ $url }}" class="barra-filtros folha" aria-label="Ano letivo e data de referência">
            <div class="barra-filtros-campo">
                <label class="rotulo" for="tce-indicadores-ano">Ano letivo</label>
                <select id="tce-indicadores-ano" class="entrada" name="ano" required>
                    @foreach ($consulta['anos'] as $opcao)
                        <option value="{{ $opcao['id'] }}" @selected($consulta['ano_id'] === $opcao['id'])>{{ $opcao['ano'] }}</option>
                    @endforeach
                </select>
            </div>
            <div class="barra-filtros-campo">
                <label class="rotulo" for="tce-indicadores-corte">Data de referência</label>
                <input id="tce-indicadores-corte" class="entrada" type="date" name="corte" value="{{ $consulta['corte'] }}" aria-describedby="tce-corte-ajuda">
            </div>
            <button class="botao" type="submit"><x-icon name="busca" :size="16" /> Consultar</button>
            <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte'], 'imprimir' => 1]) }}"><x-icon name="imprimir" :size="16" /> Imprimir (A4)</a>
            @if ($consulta['corte'] !== today()->toDateString())
                <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => today()->toDateString()]) }}">Usar a data de hoje</a>
            @endif
        </form>
        <p id="tce-corte-ajuda" class="texto-ajuda tce-ajuda">A data de referência é o dia em que as matrículas são contadas. Quando o ano letivo já terminou, o sistema usa o último dia do ano.</p>
    @else
        <section class="folha"><div class="folha-corpo"><p class="vazio">Nenhum ano letivo cadastrado para consultar os indicadores.</p></div></section>
    @endif
    @if ($consulta['indicadores'] !== null)
        <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-tce-resultados">
            <div class="folha-cabecalho"><div><h2 id="titulo-tce-resultados">Indicadores de {{ $consulta['ano'] }}</h2></div></div>
            <div class="folha-corpo">@include('tce.indicadores-data')</div>
        </section>
    @endif
@endsection
