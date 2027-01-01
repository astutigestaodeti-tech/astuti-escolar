@extends('layouts.municipal')
@section('title', 'Busca ativa escolar')
@section('body-class', 'pagina-busca-ativa')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/busca-ativa.css') }}?v={{ filemtime(public_path('css/busca-ativa.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/apoio-escolar.css') }}?v={{ filemtime(public_path('css/apoio-escolar.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/episodios-busca-ativa.css') }}?v={{ filemtime(public_path('css/episodios-busca-ativa.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id];
@endphp
@section('content')
    <div class="folha-titulo"><div><span class="contexto">{{ $school->name }}</span><h1>Busca ativa escolar</h1><p>Identifique riscos pela chamada e acompanhe as providências com a família.</p></div></div>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Período de acompanhamento</h2><p>Uso restrito à equipe autorizada da unidade e à gestão municipal.</p></div></div>
        <div class="folha-corpo">
            @can('manageStudents', [$school, $municipality])
                <p class="acoes-linha"><a class="botao secundario" href="{{ route('school.active-search.indicators', [...$params, 'ano' => $year?->id]) }}">Indicadores protegidos de busca ativa</a>
                    @if ($canManageCases && $year)<a class="botao secundario" href="{{ route('school.active-search.council', [...$params, 'ano' => $year->year]) }}"><x-icon name="imprimir" :size="16" /> Relação para o Conselho Tutelar (A4)</a>@endif</p>
            @endcan
            <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
            <form method="GET" action="{{ route('school.active-search.index', $params) }}" class="busca-ativa-form">
                <label>Ano letivo <select class="entrada" name="ano" required>
                    @if ($year === null)
                        <option value="" selected>Selecione o ano</option>
                    @endif
                    @foreach ($years as $option)
                        <option value="{{ $option->year }}" @selected($option->id === $year?->id)>{{ $option->year }}</option>
                    @endforeach
                </select></label>
                @if ($withoutContact)<input type="hidden" name="sem_contato" value="1">@endif
                <button type="submit" class="botao">Consultar</button>
            </form>
            @if ($withoutContact)
                <p>Exibindo alertas sem contato registrado e todos os gatilhos legais. <a href="{{ route('school.active-search.index', [...$params, 'ano' => $year?->year]) }}">Ver todos os alertas</a>.</p>
            @endif
            @if($settings)<p class="texto-ajuda">Alerta pedagógico: parâmetros por modalidade, com padrão anterior de {{ $settings['days'] }} faltas não justificadas consecutivas ou frequência mensal abaixo de {{ $settings['percentage'] }}%. Dias sem chamada não contam. O gatilho legal não depende de contato ou caso.</p>@endif
        </div>
    </section>
    @if ($year && $canManageCases && \Illuminate\Support\Facades\Gate::allows('manageStudents', [$school, $municipality]))
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Episódios de busca ativa em andamento</h2><p>Acompanhamento operacional separado dos casos legados.</p></div></div>
            <div class="folha-corpo apoio-corpo">
                @include('active-search.episodes-notice')
                @if ($episodePage === null)
                    <p>Confirme o segundo fator recente para consultar os episódios nominais.</p>
                @else
                    @include('active-search.episodes-rows', ['rows' => $episodePage['rows'], 'total' => $episodePage['total'], 'currentPage' => 1, 'lastPage' => $episodePage['lastPage']])
                @endif
                <div class="acoes-linha">
                    <a class="botao secundario" href="{{ route('school.active-search.episodes.index', [...$params, 'ano' => $year->year]) }}">Consultar lista de episódios</a>
                    @if ($episodePage !== null)<a class="botao secundario" href="{{ route('school.active-search.episodes.print', [...$params, 'ano' => $year->year]) }}">Imprimir lista A4</a>@endif
                </div>
            </div>
        </section>
    @endif
    @if($year)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Alertas automáticos</h2><p>Confira a frequência antes de iniciar contato ou encaminhamento.</p></div></div>
            <div class="rolagem busca-ativa-rolagem"><table class="tabela busca-ativa-tabela">
                <thead><tr><th scope="col">Aluno</th><th scope="col">Turma</th><th scope="col">Faltas seguidas</th><th scope="col">Frequência mensal</th><th scope="col">Camadas para revisão</th><th scope="col">Ficha</th></tr></thead>
                <tbody>
                @forelse($alerted as $entry)
                    <tr><th scope="row">{{ $entry->student->full_name }}</th><td>{{ $entry->schoolClass->name }}</td><td>{{ $summaries[$entry->id]['streak'] }}</td><td>{{ $summaries[$entry->id]['monthly'] === null ? 'Sem chamada' : number_format($summaries[$entry->id]['monthly'], 2, ',', '.').'%' }}</td><td>@include('active-search.alert-layers', ['summary' => $summaries[$entry->id]])</td><td>@if($canManageCases)<a href="{{ route('school.active-search.detail', [...$params, 'matricula' => $entry->id]) }}">Consultar ficha</a>@else Consulta restrita @endif</td></tr>
                @empty
                    <tr><td colspan="6">Nenhum alerta automático para o recorte.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
        @if($canManageCases)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Casos registrados</h2><p>O histórico permanece mesmo quando o alerta deixa de aparecer.</p></div></div>
            <div class="rolagem busca-ativa-rolagem"><table class="tabela busca-ativa-tabela">
                <thead><tr><th scope="col">Aluno</th><th scope="col">Abertura</th><th scope="col">Situação</th><th scope="col">Ficha</th></tr></thead>
                <tbody>
                @forelse($cases as $case)
                    @php
                        $entry = $caseEnrollments->get($case->enrollment_id);
                    @endphp
                    <tr><th scope="row">{{ $entry?->student?->full_name ?? 'Matrícula indisponível' }}</th><td>{{ $case->opened_at->format('d/m/Y') }}</td><td>{{ \App\Models\Tenant\ActiveSearchCase::STATUSES[$case->status] }}</td><td>@if($entry)<a href="{{ route('school.active-search.detail', [...$params, 'matricula' => $entry->id]) }}">Consultar ficha</a>@endif</td></tr>
                @empty
                    <tr><td colspan="4">Nenhum caso registrado.</td></tr>
                @endforelse
                </tbody>
            </table></div>
        </section>
        @endif
    @else
        <section class="folha"><div class="folha-corpo"><p>Nenhum ano letivo disponível.</p></div></section>
    @endif
@endsection
