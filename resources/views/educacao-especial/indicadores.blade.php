@extends('layouts.municipal')

@section('title', 'Indicadores da educação especial')
@section('body-class', 'pagina-educacao-especial pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $retorno }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Indicadores</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $consulta['titulo_escopo'] }}</span>
            <h1>Indicadores da educação especial</h1>
            <p>Cadastro da educação especial e do AEE na rede, para acompanhamento. Não prova que o atendimento foi feito nem dá direito a repasse.</p>
        </div>
    </div>
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-educacao-especial-filtros">
        <div class="folha-cabecalho"><div><h2 id="titulo-educacao-especial-filtros">Ano letivo e corte</h2></div></div>
        <div class="folha-corpo">
            @if ($consulta['anos'] !== [])
                <form method="GET" action="{{ $url }}" class="equidade-filtros">
                    <label for="educacao-especial-indicadores-ano">Ano letivo
                        <select id="educacao-especial-indicadores-ano" class="entrada" name="ano" required>
                            @foreach ($consulta['anos'] as $opcao)
                                <option value="{{ $opcao['id'] }}" @selected($consulta['ano_id'] === $opcao['id'])>{{ $opcao['ano'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="educacao-especial-indicadores-corte">Data de referência
                        <input id="educacao-especial-indicadores-corte" class="entrada" type="date" name="corte" value="{{ $consulta['corte'] }}" aria-describedby="educacao-especial-corte-ajuda">
                    </label>
                    <button class="botao" type="submit">Consultar</button>
                </form>
                <p id="educacao-especial-corte-ajuda" class="texto-ajuda">Data usada nesta consulta: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. A data padrão é hoje; quando o ano letivo escolhido já terminou, é o último dia dele. O diagnóstico compara o cadastro declarado na emissão com a turma de AEE na data. A proteção permanece em qualquer consulta.</p>
                <div class="acoes-linha">
                    @if ($consulta['corte'] !== today()->toDateString())
                        <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => today()->toDateString()]) }}">Consultar com a data de hoje</a>
                    @endif
                    <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte'], 'imprimir' => 1]) }}">Versão para impressão A4</a>
                </div>
            @else
                <p>Nenhum ano letivo cadastrado para consultar os indicadores.</p>
            @endif
            <p><a href="{{ $retorno }}">Voltar às escolas</a></p>
        </div>
    </section>
    @if ($consulta['indicadores'] !== null)
        <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-educacao-especial-resultados">
            <div class="folha-cabecalho"><div><h2 id="titulo-educacao-especial-resultados">Diagnóstico agregado protegido</h2></div></div>
            <div class="folha-corpo">@include('educacao-especial.indicadores-data')</div>
        </section>
    @endif
@endsection
