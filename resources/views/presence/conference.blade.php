@extends('layouts.municipal')

@section('title', 'Conferência do Presença')
@section('body-class', 'pagina-presenca-conferencia')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/presenca-conferencia.css') }}?v={{ filemtime(public_path('css/presenca-conferencia.css')) }}">
@endpush

@section('trilha')
    @can('viewNetworkPanel', [\App\Models\Tenant\School::class, $municipality])
        <a href="{{ route('presence.network', ['municipio' => $municipality->slug]) }}">Sistema Presença</a>
        <x-icon name="seta" :size="16" />
    @endcan
    <span aria-current="page">Conferência</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Sistema Presença</span>
            <h1>Conferência do Presença</h1>
            <p>{{ $tituloEscopo }} · {{ $ano ?? 'Sem ano letivo' }} · P{{ $periodo }} · {{ $referencia->label() }}</p>
        </div>
        @if ($rede)
            <a class="botao secundario" href="{{ route('presence.network', ['municipio' => $municipality->slug, 'ano' => $referencia->year?->id, 'periodo' => $periodo]) }}">Controle local existente</a>
        @elseif ($escola !== null)
            <a class="botao secundario" href="{{ route('school.presence.index', ['municipio' => $municipality->slug, 'escola' => $escola, 'ano' => $referencia->year?->id, 'periodo' => $periodo]) }}">Controle local existente</a>
        @endif
    </div>

    <section class="folha" aria-labelledby="presenca-filtros">
        <div class="folha-cabecalho"><div><h2 id="presenca-filtros">Selecionar conferência</h2></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('presence.conference', ['municipio' => $municipality->slug]) }}">
                <div class="presenca-conferencia-filtros">
                    <div class="formulario-campo">
                        <label class="rotulo" for="presenca-exercicio">Exercício</label>
                        <select class="entrada" name="exercicio" id="presenca-exercicio" required>
                            @if ($ano === null && $anos->isNotEmpty())
                                <option value="" selected disabled>Selecione um exercício</option>
                            @endif
                            @forelse ($anos as $candidato)
                                <option value="{{ $candidato->year }}" @selected($ano === $candidato->year)>{{ $candidato->year }}</option>
                            @empty
                                <option value="">Sem ano letivo</option>
                            @endforelse
                        </select>
                    </div>
                    <div class="formulario-campo">
                        <label class="rotulo" for="presenca-periodo">Período</label>
                        <select class="entrada" name="periodo" id="presenca-periodo">
                            @for ($p = 1; $p <= 5; $p++)
                                <option value="{{ $p }}" @selected($p === $periodo)>P{{ $p }}</option>
                            @endfor
                        </select>
                    </div>
                    <div class="formulario-campo">
                        <label class="rotulo" for="presenca-escola">Escola</label>
                        <select class="entrada" name="escola" id="presenca-escola" required>
                            @if ($rede)
                                <option value="rede" @selected($escola === 'rede')>Rede municipal</option>
                            @endif
                            @foreach ($escolas as $unidade)
                                <option value="{{ $unidade['id'] }}" @selected($escola === $unidade['id'])>{{ $unidade['nome'] }}</option>
                            @endforeach
                            @if (! $rede && $escolas === [])
                                <option value="">Nenhuma escola disponível</option>
                            @endif
                        </select>
                    </div>
                    <button class="botao" type="submit" @disabled($anos->isEmpty() || $escola === null)>Consultar</button>
                </div>
            </form>
            @if ($dados !== null)
                <p class="presenca-conferencia-acao"><a class="botao secundario" href="{{ route('presence.conference', [...$parametros, 'imprimir' => '1']) }}">Versão para impressão A4</a></p>
            @endif
        </div>
    </section>
    <section class="folha presenca-conferencia-resultado" aria-labelledby="presenca-resultado">
        <div class="folha-cabecalho"><div><h2 id="presenca-resultado">Frequência mensal para conferência</h2></div></div>
        <div class="folha-corpo">
            @include('presence.conference-data')
        </div>
    </section>
@endsection
