@extends('layouts.municipal')

@section('title', 'Diário da turma '.$class->name)
@section('body-class', 'pagina-diario')

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
@endphp

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/diario-turma.css') }}?v={{ filemtime(public_path('css/diario-turma.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('school.classes.show', $params) }}">Turma {{ $class->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Diário da turma</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Acompanhamento pedagógico</span><h1>Diário da turma</h1><p>{{ $school->name }} | {{ $class->name }} | Ano letivo {{ $class->schoolYear->year }}</p></div>
        <a class="botao secundario" href="{{ route('school.classes.show', $params) }}">Voltar à turma</a>
    </div>
    <section class="folha" aria-labelledby="diario-resumo">
        <div class="folha-cabecalho"><div><h2 id="diario-resumo">Resumo do período</h2><p>{{ $yearClosed ? 'Ano letivo encerrado' : 'Ano letivo aberto' }}{{ $period ? ($periodClosed ? ' | Período fechado' : ' | Período aberto') : '' }}</p></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ route('school.classes.diary.index', $params) }}" class="diario-filtro">
                <label for="diario-periodo">Período avaliativo
                    <select class="entrada" name="periodo" id="diario-periodo" @disabled($periods->isEmpty())>
                        @foreach ($periods as $p)
                            <option value="{{ $p->id }}" @selected($period?->id === $p->id)>{{ $p->number }}º {{ $p->kind }} ({{ $p->starts_on->format('d/m') }} a {{ $p->ends_on->format('d/m') }})</option>
                        @endforeach
                    </select>
                </label>
                <button class="botao secundario" type="submit" @disabled($periods->isEmpty())>Consultar período</button>
            </form>
            @if ($data !== null)
                <dl class="diario-resumo">
                    <div><dt>Dias letivos previstos</dt><dd>{{ $data['summary']['planned'] }}</dd></div>
                    <div><dt>Chamadas feitas</dt><dd>{{ $data['summary']['attendance'] }}</dd></div>
                    @if ($viewContent)<div><dt>Dias com conteúdo registrado</dt><dd>{{ $data['summary']['content'] }}</dd></div>@endif
                    <div><dt>Dias pendentes</dt><dd>{{ $data['summary']['pending'] }}</dd></div>
                </dl>
                <p class="texto-ajuda">Pendência: dia letivo anterior a hoje sem chamada{{ $viewContent ? ' ou sem nenhum conteúdo registrado' : '' }}. Hoje ainda pode estar em andamento; dias futuros não são pendências.
                    @if ($viewContent)
                        Um dia com vários componentes conta uma vez; a presença de conteúdo não comprova o cumprimento de todos os componentes previstos.
                    @endif
                    Faltas incluem as justificadas.</p>
                @if ($period->attendance_due_on || $period->content_due_on)
                    <p class="nota">Prazos deste período: chamada até {{ $period->attendance_due_on?->format('d/m/Y') ?? 'sem prazo' }}{{ $viewContent ? '; conteúdo até '.($period->content_due_on?->format('d/m/Y') ?? 'sem prazo') : '' }}. Depois do prazo, só a direção registra, com motivo.</p>
                @endif
                @if ($data['outsideAttendance'] > 0 || ($viewContent && $data['outsideContent'] > 0))
                    <p class="nota">Registros em datas fora dos dias previstos neste período: {{ \App\Support\Plural::de($data['outsideAttendance'], 'chamada', 'chamadas') }}{{ $viewContent ? ', '.\App\Support\Plural::de($data['outsideContent'], 'dia com conteúdo', 'dias com conteúdo') : '' }}. Não entram nos totais acima.</p>
                @endif
                <nav class="diario-atalhos" aria-label="Atalhos do diário">
                    <a class="botao" href="{{ route('school.classes.diary.report', [...$params, 'periodo' => $period->id]) }}">Relatório A4 do diário</a>
                    @if ($inSelectedPeriod)
                        <a class="botao secundario" href="{{ route('school.classes.attendance.index', [...$params, 'data' => today()->toDateString()]) }}">{{ $canAttendance ? 'Registrar ou corrigir chamada de hoje' : 'Consultar chamada de hoje' }}</a>
                        @if ($viewContent)
                            <a class="botao secundario" href="{{ route('school.classes.attendance.index', [...$params, 'data' => today()->toDateString()]) }}#conteudo-aula">{{ $canContent ? 'Registrar ou corrigir conteúdo de hoje' : 'Consultar conteúdo de hoje' }}</a>
                        @endif
                    @endif
                    @if ($viewGrades)
                        <a class="botao secundario" href="{{ route('school.classes.grades.index', [...$params, 'periodo' => $period->id]) }}">{{ $canGrades ? ($periodClosed ? 'Corrigir notas do período' : 'Lançar notas do período') : 'Consultar notas do período' }}</a>
                    @endif
                    @if ($viewContent)
                        <a class="botao secundario" href="{{ route('school.classes.lessons.report', [...$params, 'periodo' => $period->id]) }}">Relatório de conteúdos</a>
                    @endif
                </nav>
            @else
                <p class="nota">Não há períodos avaliativos cadastrados para este ano letivo.</p>
            @endif
        </div>
    </section>
    @if ($data !== null)
        <section class="folha diario-dias" aria-labelledby="diario-dias">
            <div class="folha-cabecalho"><div><h2 id="diario-dias">Dias letivos do período</h2><p>Consulta consolidada, sem nomes ou observações de estudantes.</p></div></div>
            <div class="folha-corpo">
                <table class="diario-tabela">
                    <caption class="sr-only">Chamada, @if ($viewContent) conteúdo, @endif situação por dia letivo</caption>
                    <thead><tr><th scope="col">Data</th><th scope="col">Chamada</th>@if ($viewContent)<th scope="col">Conteúdo registrado</th>@endif<th scope="col">Situação</th></tr></thead>
                    @forelse (collect($data['rows'])->groupBy(fn ($row) => substr($row['date'], 0, 7)) as $month => $rows)
                        <tbody>
                        <tr class="diario-mes"><th scope="rowgroup" colspan="{{ $viewContent ? 4 : 3 }}">{{ ucfirst(\Illuminate\Support\Carbon::parse($month.'-01')->locale('pt_BR')->translatedFormat('F Y')) }}</th></tr>
                        @foreach ($rows as $row)
                            <tr data-dia="{{ $row['date'] }}">
                                <th scope="row">
                                    @if ($row['future']) {{ $row['label'] }} @else <a href="{{ route('school.classes.attendance.index', [...$params, 'data' => $row['date']]) }}" aria-label="Consultar dia {{ $row['label'] }}">{{ $row['label'] }}</a> @endif
                                </th>
                                <td>@if ($row['attendance']) Feita: {{ $row['present'] }} {{ $row['present'] === 1 ? 'presente' : 'presentes' }}, {{ $row['absent'] }} {{ $row['absent'] === 1 ? 'falta' : 'faltas' }} @else Não registrada @endif</td>
                                @if ($viewContent)
                                    <td>
                                        @if ($row['content'])
                                            Registrado{{ $row['components'] !== [] ? ': '.implode(', ', $row['components']) : '' }}
                                        @else
                                            Não registrado
                                        @endif
                                    </td>
                                @endif
                                <td>
                                    @if ($row['status'] === 'Pendente')
                                        <strong class="diario-pendente"><span aria-hidden="true">!</span> Pendente</strong>
                                    @else
                                        {{ $row['status'] }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    @empty
                        <tbody><tr><td colspan="{{ $viewContent ? 4 : 3 }}">Nenhum dia letivo previsto neste período.</td></tr></tbody>
                    @endforelse
                </table>
            </div>
        </section>
    @endif
@endsection
