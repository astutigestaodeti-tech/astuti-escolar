@extends('layouts.municipal')
@section('title', 'Episódios de busca ativa')
@section('body-class', 'pagina-apoio')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/episodios-busca-ativa.css') }}?v={{ filemtime(public_path('css/episodios-busca-ativa.css')) }}">
@endpush
@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Acesso restrito - {{ $school->name }}</span><h1>Episódios de busca ativa</h1><p>{{ $student }} | Ano letivo {{ $year->year }}</p></div>
        <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.students.show', \Illuminate\Support\Arr::only($params, ['municipio', 'escola', 'aluno'])) }}">Ficha do aluno</a><a class="botao secundario" href="{{ route('school.active-search.index', [...\Illuminate\Support\Arr::only($params, ['municipio', 'escola']), 'ano' => $year->year]) }}">Busca ativa da escola</a></div>
    </div>
    @include('active-search.episodes-notice')
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->has('episodio_busca_ativa'))<div class="erro" role="alert">{{ $errors->first('episodio_busca_ativa') }}</div>@endif
    @if ($transferred)<p role="status" class="apoio-pendencia">Vínculo transferido. O encerramento administrativo não representa resolução.</p>@endif
    @if ($canOpen)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Abrir episódio</h2><p>A abertura é uma decisão humana, independente dos alertas e dos casos antigos.</p></div></div>
            <div class="folha-corpo">
                <form class="apoio-form" method="POST" action="{{ route('school.students.episodes.open', $params) }}">
                    @csrf
                    @include('active-search.episodes-responsible', ['exclude' => null])
                    @include('active-search.episodes-plan', ['plan' => []])
                    <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a abertura deste episódio e o responsável designado.</label>
                    <div class="acoes-linha"><button class="botao" type="submit">Abrir episódio</button></div>
                </form>
            </div>
        </section>
    @elseif ($canWrite === false)
        <p role="status">Vínculo ou ano letivo indisponível para novas ações. Consulte o histórico e, quando cabível, o encerramento administrativo.</p>
    @endif
    @forelse ($episodes as $episode)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>{{ $episode['encerrado'] ? 'Episódio encerrado' : 'Episódio em andamento' }}</h2><p>Abertura: {{ \Illuminate\Support\Carbon::parse($episode['eventos'][0]['event_on'])->format('d/m/Y') }}</p></div></div>
            <div class="folha-corpo apoio-corpo">
                <div class="apoio-resumo">
                    <p>Situação: <strong>{{ $events[$episode['estado']] }}</strong>.</p>
                    <p>Responsável: {{ $episode['head']['responsible'] }}.</p>
                    @if ($episode['encerrado'])
                        <p>Motivo: {{ $closures[$episode['head']['closure_code']] }}.</p>
                        <p>{{ $episode['resolucao_registrada'] ? 'Resolução registrada no ato do encerramento.' : 'Encerrado sem resolução.' }}</p>
                    @else
                        <p>Próxima ação: {{ $actions[$episode['head']['next_action_code']] }}.</p>
                        <p>Prazo interno: {{ \Illuminate\Support\Carbon::parse($episode['head']['due_on'])->format('d/m/Y') }}. @if ($episode['prazo_vencido'])<strong class="episodio-prazo-vencido">Prazo vencido</strong>@endif</p>
                        @if ($episode['responsavel_disponivel'] === false)<p class="apoio-pendencia">Responsável indisponível. Designe outro responsável antes de novas transições.</p>@endif
                    @endif
                </div>
                @if ($episode['encerrado'] === false)
                    @if ($canWrite && $episode['responsavel_disponivel'])
                        <form class="apoio-form apoio-subform" method="POST" action="{{ route('school.students.episodes.transition', $params) }}">
                            @csrf
                            <input type="hidden" name="anterior" value="{{ $episode['cabeca_id'] }}">
                            <h3>Registrar transição</h3>
                            <label>Evento <select class="entrada" name="evento" required><option value="">Selecione</option>@foreach ($transitions as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                            <p>Retorno exige três presenças em dias letivos consecutivos após a abertura. Não basta promessa ou ausência de alerta.</p>
                            @include('active-search.episodes-plan', ['plan' => $episode['head']])
                            <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo o evento e a próxima ação.</label>
                            <div class="acoes-linha"><button type="submit" class="botao">Registrar transição</button></div>
                        </form>
                        <form class="apoio-form apoio-subform" method="POST" action="{{ route('school.students.episodes.reviseAction', $params) }}">
                            @csrf
                            <input type="hidden" name="anterior" value="{{ $episode['cabeca_id'] }}">
                            <h3>Revisar próxima ação e prazo</h3>
                            @include('active-search.episodes-plan', ['plan' => $episode['head']])
                            <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a revisão do planejamento interno.</label>
                            <div class="acoes-linha"><button type="submit" class="botao secundario">Revisar próxima ação e prazo</button></div>
                        </form>
                    @endif
                    @if ($canWrite)
                        <form class="apoio-form apoio-subform" method="POST" action="{{ route('school.students.episodes.replaceResponsible', $params) }}">
                            @csrf
                            <input type="hidden" name="anterior" value="{{ $episode['cabeca_id'] }}">
                            <h3>Trocar responsável</h3>
                            @include('active-search.episodes-responsible', ['exclude' => $episode['head']['responsible_user_id']])
                            @include('active-search.episodes-plan', ['plan' => $episode['head']])
                            <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a substituição de responsável.</label>
                            <div class="acoes-linha"><button type="submit" class="botao secundario">Trocar responsável</button></div>
                        </form>
                    @endif
                    @if ($closureOptions !== [] && ($episode['estado'] === 5 || isset($closureOptions[2]) || isset($closureOptions[3])))
                        <form class="apoio-form apoio-subform" method="POST" action="{{ route('school.students.episodes.close', $params) }}">
                            @csrf
                            <input type="hidden" name="anterior" value="{{ $episode['cabeca_id'] }}">
                            <h3>Encerrar episódio</h3>
                            <label>Motivo de encerramento <select class="entrada" name="motivo" required><option value="">Selecione</option>@foreach ($closureOptions as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                            <p>O encerramento por retorno exige nova conferência da frequência. Transferência ou término cadastral não comprovam resolução.</p>
                            <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo o encerramento conforme o motivo selecionado.</label>
                            <div class="acoes-linha"><button type="submit" class="botao secundario">Encerrar episódio</button></div>
                        </form>
                    @endif
                @endif
                <h3>Histórico de eventos</h3>
                @foreach ($episode['eventos'] as $event)
                    <article class="apoio-funcao">
                        <p><strong>Versão {{ $event['revision'] }} | {{ $events[$event['event_code']] }}</strong> | {{ \Illuminate\Support\Carbon::parse($event['event_on'])->format('d/m/Y') }}</p>
                        <p>Responsável: {{ $event['responsible'] }}.</p>
                        @if ($event['next_action_code'] !== null)<p>Próxima ação: {{ $actions[$event['next_action_code']] }}. Prazo: {{ \Illuminate\Support\Carbon::parse($event['due_on'])->format('d/m/Y') }}.</p>@endif
                        @if ($event['closure_code'] !== null)<p>Motivo: {{ $closures[$event['closure_code']] }}.</p>@endif
                        @if ($event['datas_evidencia'] !== [])<p>Datas de presença conferidas no ato: {{ implode(', ', array_map(fn ($day) => \Illuminate\Support\Carbon::parse($day)->format('d/m/Y'), $event['datas_evidencia'])) }}. Evidência histórica, sujeita a correção posterior da frequência.</p>@endif
                    </article>
                @endforeach
            </div>
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhum episódio registrado nesta matrícula.</p></div></section>
    @endforelse
@endsection
