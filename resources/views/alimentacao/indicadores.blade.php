@extends('layouts.municipal')

@section('title', 'Indicadores da alimentação escolar')
@section('body-class', 'pagina-alimentacao pagina-equidade-vaar')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/equidade-vaar.css') }}?v={{ filemtime(public_path('css/equidade-vaar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $retorno }}">Relatório de alimentação</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Indicadores</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $consulta['titulo_escopo'] }}</span>
            <h1>Indicadores da alimentação escolar</h1>
            <p>Registros da alimentação escolar na rede, para acompanhamento. Não representam o número de alunos que comeram.</p>
        </div>
    </div>
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-alimentacao-filtros">
        <div class="folha-cabecalho"><div><h2 id="titulo-alimentacao-filtros">Ano letivo e corte</h2></div></div>
        <div class="folha-corpo">
            @if ($consulta['anos'] !== [])
                <form method="GET" action="{{ $url }}" class="equidade-filtros">
                    <label for="alimentacao-indicadores-ano">Ano letivo
                        <select id="alimentacao-indicadores-ano" class="entrada" name="ano" required>
                            @foreach ($consulta['anos'] as $opcao)
                                <option value="{{ $opcao['id'] }}" @selected($consulta['ano_id'] === $opcao['id'])>{{ $opcao['ano'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="alimentacao-indicadores-corte">Data de referência
                        <input id="alimentacao-indicadores-corte" class="entrada" type="date" name="corte" value="{{ $consulta['corte'] }}" aria-describedby="alimentacao-corte-ajuda">
                    </label>
                    <button class="botao" type="submit">Consultar</button>
                </form>
                <p id="alimentacao-corte-ajuda" class="texto-ajuda">Data usada nesta consulta: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. A data padrão é hoje; quando o ano letivo escolhido já terminou, é o último dia dele. Calendário, sugestões e porções somam do início do ano letivo até a data escolhida. Matrículas, modalidades, jornada e chamadas são as da data escolhida. Grupos pequenos ficam ocultos em qualquer consulta.</p>
                <div class="acoes-linha">
                    @if ($consulta['corte'] !== today()->toDateString())
                        <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => today()->toDateString()]) }}">Consultar com a data de hoje</a>
                    @endif
                    <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano' => $consulta['ano_id'], 'corte' => $consulta['corte'], 'imprimir' => 1]) }}">Versão para impressão A4</a>
                </div>
            @else
                <p>Nenhum ano letivo cadastrado para consultar os indicadores.</p>
            @endif
            <p><a href="{{ $retorno }}">Voltar ao relatório de alimentação</a></p>
        </div>
    </section>
    @if ($consulta['indicadores'] !== null)
        <section class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-alimentacao-resultados">
            <div class="folha-cabecalho"><div><h2 id="titulo-alimentacao-resultados">Diagnóstico agregado protegido</h2></div></div>
            <div class="folha-corpo">@include('alimentacao.indicadores-data')</div>
        </section>
    @endif
@endsection
