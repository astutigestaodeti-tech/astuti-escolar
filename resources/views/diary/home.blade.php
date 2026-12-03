@extends('layouts.municipal')

@section('title', 'Astuti Diário')
@section('body-class', 'pagina-diario-professor')

@push('head')
    <link rel="manifest" href="{{ route('diary.manifest', ['municipio' => $municipality->slug]) }}">
    <link rel="apple-touch-icon" href="{{ asset('diario-estatico/icone-192.png') }}">
    <link rel="stylesheet" href="{{ asset('diario-estatico/diario.css') }}">
    <script type="module" src="{{ asset('diario-estatico/diario.js') }}"></script>
@endpush

@section('trilha')
    <span aria-current="page">Astuti Diário</span>
@endsection

@section('content')
    @php($params = ['municipio' => $municipality->slug])
    <div class="folha-titulo">
        <div><span class="contexto">Diário do professor</span><h1>Astuti Diário</h1><p>{{ $date->format('d/m/Y') }} | Acesso online</p></div>
        <button class="botao secundario" type="button" id="diario-instalar" hidden>Instalar aplicativo</button>
    </div>
    <section class="folha" aria-labelledby="diario-conexao">
        <div class="folha-cabecalho"><div><h2 id="diario-conexao">Aplicativo e conexão</h2></div></div>
        <div class="folha-corpo">
            <p>Instale o diário e prepare suas turmas para fazer a chamada sem internet. O conteúdo da aula continua online.</p>
            <p id="diario-instalacao" role="status">Para instalar, use a opção do navegador de instalar ou adicionar à tela inicial, quando disponível.</p>
            <p id="diario-persistencia" class="nota" role="status">O navegador ainda não confirmou armazenamento persistente. Sem essa garantia, dados locais poderão ser removidos.</p>
            <button type="button" class="botao secundario" id="diario-pedir-persistencia">Verificar armazenamento persistente</button>
            <p id="diario-rede" role="status"></p>
        </div>
    </section>
    <section class="folha" aria-labelledby="diario-turmas">
        <div class="folha-cabecalho"><div><h2 id="diario-turmas">Minhas turmas de hoje</h2><p>Somente atribuições vigentes e escolas autorizadas.</p></div></div>
        <div class="folha-corpo diario-lista">
            @forelse ($classes as $class)
                @php($classParams = [...$params, 'escola' => $class->school_id, 'turma' => $class->id, 'data' => $date->toDateString()])
                <article class="diario-item">
                    <div><h3>{{ $class->name }}</h3><p>{{ $class->school->name }} | {{ $class->schoolYear->year }} | {{ $class->shift }}</p></div>
                    <div class="diario-acoes">
                        <a class="botao" href="{{ route('school.classes.attendance.index', $classParams) }}">Chamada</a>
                        <button class="botao secundario" type="button" data-baixar-turma="{{ route('school.classes.attendance.roster', ['municipio' => $municipality->slug, 'escola' => $class->school_id, 'turma' => $class->id], absolute: false) }}" disabled>Baixar turma</button>
                        <a class="botao secundario" href="{{ route('school.classes.attendance.index', $classParams) }}#conteudo-aula">Conteúdo da aula</a>
                    </div>
                </article>
            @empty
                <p>Nenhuma turma atribuída para hoje.</p>
            @endforelse
        </div>
    </section>
    <section class="folha" aria-labelledby="diario-offline-titulo">
        <div class="folha-cabecalho"><div><h2 id="diario-offline-titulo">Chamada offline</h2></div></div>
        <div class="folha-corpo" id="diario-offline" data-owner="{{ auth()->id() }}">
            <p>Desbloqueie o aparelho para ver as turmas baixadas.</p>
        </div>
    </section>
    <section class="folha" id="diario-aparelhos" aria-labelledby="diario-aparelhos-titulo"
        data-endpoint="{{ route('diary.devices.index', $params, absolute: false) }}"
        data-retorno="{{ route('diary.home', $params, absolute: false) }}"
        data-reconfirmar="{{ route('diary.reconfirm', $params, absolute: false) }}">
        <div class="folha-cabecalho"><div><h2 id="diario-aparelhos-titulo">Meus aparelhos</h2><p>Novas autorizações de {{ $municipality->diary_offline_hours }} horas. Habilitar exige segundo fator recente.</p></div></div>
        <div class="folha-corpo">
            <p>Se perder um aparelho, revogue-o. Um aparelho desconectado não recebe a revogação até voltar à internet.</p>
            <p>Escolha um PIN local de seis dígitos. Ele protege a chave e os dados deste aparelho, mas não substitui o segundo fator. Após cinco PINs errados, os dados locais serão apagados, inclusive chamadas não enviadas.</p>
            <form id="diario-habilitar" class="diario-form" method="post" action="{{ route('diary.devices.store', $params) }}">
                @csrf
                <label for="diario-nome">Nome do aparelho
                    <input class="entrada" type="text" name="name" id="diario-nome" maxlength="80" required placeholder="Ex.: Celular pessoal">
                </label>
                <label for="diario-pin">PIN de seis dígitos
                    <input class="entrada" id="diario-pin" name="pin" type="password" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" required>
                </label>
                <label for="diario-pin-confirma">Confirme o PIN
                    <input class="entrada" id="diario-pin-confirma" name="pin_confirmation" type="password" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="off" required>
                </label>
                <button class="botao" type="submit" disabled>Habilitar aparelho</button>
            </form>
            <noscript><p>Ative JavaScript para administrar aparelhos. A chamada online continua disponível.</p></noscript>
            <p id="diario-aparelhos-status" role="status" aria-live="polite">Conecte-se para consultar os aparelhos.</p>
            <div id="diario-lista-aparelhos" class="diario-lista"></div>
        </div>
    </section>
@endsection
