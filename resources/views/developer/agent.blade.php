@extends('layouts.municipal')

@section('title', 'Agente')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/agente.css') }}?v={{ filemtime(public_path('css/agente.css')) }}">
    <script defer src="{{ asset('js/agente.js') }}?v={{ filemtime(public_path('js/agente.js')) }}"></script>
@endpush

@section('trilha')
    <span aria-current="page">Agente</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Console técnico privativo</span>
            <h1>Agente</h1>
            <p>Versão instalada e atualizações da VPS de desenvolvimento. A página se atualiza sozinha com a aba visível.</p>
        </div>
    </div>
    <section class="folha">
        <div class="folha-corpo">
            <form method="GET" action="{{ route('developer.agent.index', ['municipio' => $municipality->slug]) }}" class="agente-filtro">
                <div>
                    <label class="rotulo" for="resultado">Resultado</label>
                    <select class="entrada" name="resultado" id="resultado">
                        <option value="">Todos</option>
                        <option value="ok" @selected($resultado === 'ok')>Concluídas</option>
                        <option value="falha" @selected($resultado === 'falha')>Com falha</option>
                    </select>
                </div>
                <button type="submit" class="botao">Filtrar</button>
            </form>
            <p id="agente-atualizacao" role="status">Aguardando próxima atualização.</p>
        </div>
    </section>
    <div id="agente-dados" data-endpoint="{{ route('developer.agent.snapshot', ['municipio' => $municipality->slug, 'resultado' => $resultado, 'page' => $page]) }}">
        @include('developer.partials.agent-history')
    </div>
@endsection
