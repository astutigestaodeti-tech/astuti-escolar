@extends('layouts.municipal')

@section('title', 'Orientações alimentares do dia')
@section('body-class', 'pagina-alimentacao cozinha-operacional cozinha-consulta')

@push('head')
    <meta name="referrer" content="no-referrer">
    <link rel="stylesheet" href="{{ asset('css/cozinha-operacional.css') }}?v={{ filemtime(public_path('css/cozinha-operacional.css')) }}">
    <script src="{{ asset('js/cozinha-operacional.js') }}?v={{ filemtime(public_path('js/cozinha-operacional.js')) }}" defer></script>
@endpush

@section('content')
    <div class="cozinha-pagina" data-cozinha-expira="{{ $seconds }}">
        <div class="folha-titulo">
            <div>
                <span class="contexto">{{ $consulta['escola'] }}</span>
                <h1>Orientações alimentares do dia</h1>
                <p>Alergias e restrições confirmadas dos alunos de hoje, para a equipe da cozinha.</p>
            </div>
            <div class="acoes-titulo">
                <a class="botao secundario" href="{{ $url }}"><x-icon name="relogio" :size="16" /> Atualizar</a>
                <a class="botao secundario" href="{{ route('school.meals.versioned.index', ['municipio' => request()->route('municipio'), 'escola' => request()->route('escola')]) }}"><x-icon name="prato" :size="16" /> Cardápio do dia</a>
                <a class="botao secundario" href="{{ $url }}?imprimir=1"><x-icon name="imprimir" :size="16" /> Imprimir o dia (A4)</a>
            </div>
        </div>
        <p class="cozinha-expirada aviso-seguranca" data-cozinha-aviso hidden>Por segurança, a consulta fechou sozinha. Clique em Atualizar e confirme o segundo fator para ver de novo.</p>
        <p class="cozinha-so-impressao">Use Imprimir o dia (A4) para gerar a versão em papel, que fica registrada.</p>
        <noscript><p>Ative o JavaScript do navegador: a consulta fecha sozinha depois do prazo de segurança.</p></noscript>
        <div data-cozinha-dados hidden>
            <p class="texto-ajuda">Consulta emitida em {{ $consulta['emitido'] }}. Uso restrito à equipe autorizada.</p>
            @include('alimentacao.cozinha-operacional-data')
        </div>
    </div>
@endsection
