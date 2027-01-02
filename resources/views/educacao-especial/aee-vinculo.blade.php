@extends('layouts.municipal')

@section('title', 'Oferta e sessões do AEE')
@section('body-class', 'pagina-apoio')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('school.students.show', \Illuminate\Support\Arr::only($params, ['municipio', 'escola', 'aluno'])) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Oferta e sessões do AEE</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Atendimento educacional especializado</span><h1>Oferta e sessões do AEE</h1><p>{{ $student->full_name }} | {{ $school->name }} | Ano letivo {{ $year->year }}</p></div>
        <div class="acoes-linha"><a class="botao secundario" href="{{ route('school.aee.daily', [...\Illuminate\Support\Arr::only($params, ['municipio', 'escola']), 'dia' => $day]) }}">Sessões diárias da escola</a></div>
    </div>
    @include('educacao-especial.aee-aviso')
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->has('sessao_aee'))<div class="status-erro" role="alert">{{ $errors->first('sessao_aee') }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Consultar agenda do estudante</h2><p>Escolha a data. A agenda não cria resultados de sessões automaticamente.</p></div></div>
        <div class="folha-corpo apoio-corpo">
            <form method="GET" action="{{ route('school.students.aee.show', $params) }}" class="apoio-form">
                <label>Data de referência <input class="entrada" type="date" name="dia" value="{{ $day }}" required></label>
                <div class="acoes-linha"><button class="botao" type="submit">Consultar agenda</button></div>
            </form>
            @forelse ($sessions as $session)
                <article class="apoio-funcao">
                    @include('educacao-especial.aee-situacao')
                </article>
            @empty
                <p>Nenhuma oferta aplicável neste dia. Isso não significa dispensa de AEE.</p>
            @endforelse
        </div>
    </section>
    @if ($canWrite)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Registrar nova oferta semanal</h2><p>Função: professor AEE. Uma série semanal por horário e período.</p></div></div>
            <div class="folha-corpo">
                @include('educacao-especial.aee-oferta-form', ['offer' => null])
            </div>
        </section>
    @else
        <p role="status">Vínculo ou ano indisponível para novas gravações. A consulta não altera direitos.</p>
    @endif
    @forelse ($heads as $offer)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Oferta semanal - versão {{ $offer['revision'] }}</h2><p>Última versão registrada, que pode ter início futuro.</p></div></div>
            <div class="folha-corpo apoio-corpo">
                <div class="apoio-resumo">
                    <p><strong>{{ $offer['active'] ? 'Oferta registrada' : 'Encerramento registrado' }}</strong> | {{ $offer['weekdayLabel'] }} | {{ $offer['startClock'] }} - {{ $offer['endClock'] }}</p>
                    <p>{{ $offer['space'] }} | Professor AEE: {{ $offer['teacher'] }}</p>
                    <p>Vigência: {{ \Illuminate\Support\Carbon::parse($offer['valid_from'])->format('d/m/Y') }} a {{ \Illuminate\Support\Carbon::parse($offer['valid_until'])->format('d/m/Y') }} (fim exclusivo).</p>
                </div>
                @if ($canWrite)
                    <div class="apoio-subform">
                        <h3>{{ $offer['active'] ? 'Revisar oferta' : 'Reabrir por nova versão' }}</h3>
                        <p>Uma revisão não pode afetar sessão já registrada. A versão anterior permanece no histórico.</p>
                        @include('educacao-especial.aee-oferta-form', ['offer' => $offer])
                    </div>
                    @if ($offer['active'] && max($start, $offer['valid_from']) < $offer['valid_until'])
                        <form method="POST" action="{{ route('school.students.aee.close', $params) }}" class="apoio-form apoio-subform">
                            @csrf
                            <input type="hidden" name="anterior" value="{{ $offer['id'] }}">
                            <h3>Encerrar oferta</h3>
                            <label>Início do encerramento <input type="date" class="entrada" name="inicio" min="{{ max($start, $offer['valid_from']) }}" max="{{ \Illuminate\Support\Carbon::parse($offer['valid_until'])->subDay()->toDateString() }}" value="{{ max($start, $offer['valid_from']) }}" required></label>
                            <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo o encerramento desta oferta, sem cancelar sessões anteriores nem encerrar direitos.</label>
                            <div class="acoes-linha"><button type="submit" class="botao secundario">Encerrar oferta</button></div>
                        </form>
                    @endif
                @endif
            </div>
        </section>
    @empty
        <section class="folha"><div class="folha-corpo"><p>Nenhum atendimento do AEE registrado para este estudante.</p></div></section>
    @endforelse
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Histórico das sessões do AEE</h2><p>Fatos registrados e suas revisões, não ocorrências inferidas. As versões anteriores não representam novas sessões.</p></div></div>
        <div class="folha-corpo apoio-corpo">
            <p>{{ \App\Support\Plural::de($total, 'versão registrada', 'versões registradas') }}.@if ($lastPage > 1) Página {{ $currentPage }} de {{ $lastPage }}.@endif</p>
            @forelse ($history as $record)
                <article class="apoio-funcao">
                    <h3>{{ \Illuminate\Support\Carbon::parse($record['day'])->format('d/m/Y') }} | Versão da sessão {{ $record['revision'] }}</h3>
                    @include('educacao-especial.aee-situacao', ['session' => $record])
                    @if ($record['note'] !== null)<p>Observação pedagógica: {{ $record['note'] }}</p>@endif
                </article>
            @empty
                <p>Nenhuma sessão registrada nesta página do histórico.</p>
            @endforelse
            <nav class="acoes-linha" aria-label="Páginas do histórico">
                @if ($currentPage > 1)<a class="botao secundario" href="{{ route('school.students.aee.show', [...$params, 'dia' => $day, 'page' => $currentPage - 1]) }}">Página anterior</a>@endif
                @if ($currentPage < $lastPage)<a class="botao secundario" href="{{ route('school.students.aee.show', [...$params, 'dia' => $day, 'page' => $currentPage + 1]) }}">Próxima página</a>@endif
            </nav>
        </div>
    </section>
@endsection
