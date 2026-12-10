@extends('layouts.municipal')

@section('title', 'Janelas de lançamento')
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'ano' => $year->id];
    $fmt = fn ($date) => \Illuminate\Support\Carbon::parse($date)->format('d/m/Y');
@endphp

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Janelas de lançamento</h1><p>Ano letivo {{ $year->year }}{{ $school ? ' · '.$school->name : ' · Rede municipal' }}</p></div>
        @if ($canEdit)<a class="botao secundario" href="{{ route('academic.periods.index', $params) }}">Períodos avaliativos</a>@endif
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Quadro da rede</h2><p>Escola e etapa, escola, rede e etapa, rede. Datas inclusivas. O fechamento manual sempre prevalece.</p></div></div>
        <div class="rolagem notas-rolagem">
            <table class="tabela notas-tabela">
                <thead><tr><th scope="col">Período</th>@foreach ($stages as $label)<th scope="col">{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                @foreach ($periods as $period)
                    <tr><th scope="row">{{ $period->number }}º {{ $period->kind }}{{ $period->closed_at ? ' (fechado)' : '' }}</th>
                        @foreach ($stages as $stage => $label)
                            @php
                                $head = $network->first(fn ($item) => $item->academic_period_id === $period->id && $item->stage_group === ($stage === '' ? null : $stage));
                            @endphp
                            <td>
                                @if ($head)
                                    {{ $fmt($head->opens_on) }} a {{ $fmt($head->closes_on) }}<small> · V{{ $head->revision }}</small>
                                @else
                                    {{ $stage === '' ? 'Sem janela' : 'Herda da rede' }}
                                @endif
                                @if ($canEdit)<div><a href="{{ route('academic.launch-windows.index', [...$params, 'periodo' => $period->id, 'etapa' => $stage ?: null]) }}#editar-janela">Configurar</a></div>@endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Exceções por escola</h2></div>
        <div class="rolagem notas-rolagem">
            <table class="tabela notas-tabela">
                <thead><tr><th scope="col">Escola</th><th scope="col">Período</th><th scope="col">Etapa</th><th scope="col">Janela</th></tr></thead>
                <tbody>
                @forelse ($exceptions as $head)
                    <tr><th scope="row">{{ $schools->get($head->school_id)?->name }}</th>
                        <td>{{ $periods->firstWhere('id', $head->academic_period_id)?->number }}º</td><td>{{ $stages[$head->stage_group ?? ''] }}</td>
                        <td>{{ $fmt($head->opens_on) }} a {{ $fmt($head->closes_on) }} · V{{ $head->revision }}
                            @if ($canEdit)<div><a href="{{ route('academic.launch-windows.index', [...$params, 'escola' => $head->school_id, 'periodo' => $head->academic_period_id, 'etapa' => $head->stage_group]) }}#editar-janela">Configurar</a></div>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">Nenhuma exceção cadastrada.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </section>
    @if ($canEdit)
        <section class="folha" id="editar-janela">
            <div class="folha-cabecalho"><h2>Configurar janela</h2></div>
            <div class="folha-corpo politica-avaliacao-form">
                @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif
                <form method="GET" class="politica-avaliacao-form" action="{{ route('academic.launch-windows.index', $params) }}">
                    <div class="politica-avaliacao-grid">
                        <label class="rotulo">Escola<select class="entrada" name="escola"><option value="">Rede municipal</option>@foreach ($schools as $option)<option value="{{ $option->id }}" @selected($selectedSchool === $option->id)>{{ $option->name }}</option>@endforeach</select></label>
                        <label class="rotulo">Período<select class="entrada" name="periodo" required>@foreach ($periods as $option)<option value="{{ $option->id }}" @selected($selectedPeriod?->id === $option->id)>{{ $option->number }}º {{ $option->kind }}</option>@endforeach</select></label>
                        <label class="rotulo">Etapa<select class="entrada" name="etapa">@foreach ($stages as $key => $label)<option value="{{ $key }}" @selected(($selectedStage ?? '') === $key)>{{ $label }}</option>@endforeach</select></label>
                    </div>
                    <div class="formulario-acoes"><button class="botao secundario" type="submit">Selecionar escopo</button></div>
                </form>
                @if ($selectedPeriod)
                    <form method="POST" class="politica-avaliacao-form" action="{{ route('academic.launch-windows.store', $params) }}">
                        @csrf
                        <input type="hidden" name="escola" value="{{ $selectedSchool }}">
                        <input type="hidden" name="periodo" value="{{ $selectedPeriod->id }}">
                        <input type="hidden" name="etapa" value="{{ $selectedStage }}">
                        <input type="hidden" name="revision" value="{{ $current?->revision ?? 0 }}">
                        <p><strong>{{ $schools->get($selectedSchool)?->name ?? 'Rede municipal' }} · {{ $selectedPeriod->number }}º {{ $selectedPeriod->kind }} · {{ $stages[$selectedStage ?? ''] }}</strong> · Versão {{ $current?->revision ?? 0 }}</p>
                        <div class="politica-avaliacao-grid">
                            <label class="rotulo">Abertura<input class="entrada" type="date" name="opens_on" min="{{ $year->start_date?->toDateString() }}" max="{{ $year->end_date?->toDateString() }}" value="{{ $current?->opens_on ?? $selectedPeriod->starts_on->toDateString() }}" required></label>
                            <label class="rotulo">Encerramento<input class="entrada" type="date" name="closes_on" min="{{ $year->start_date?->toDateString() }}" max="{{ $year->end_date?->toDateString() }}" value="{{ $current?->closes_on ?? $selectedPeriod->ends_on->toDateString() }}" required></label>
                        </div>
                        <label class="rotulo">Motivo administrativo<textarea class="entrada" name="reason" rows="3" minlength="10" maxlength="500" required></textarea></label>
                        <div class="formulario-acoes"><button class="botao" type="submit">Registrar nova versão da janela</button></div>
                    </form>
                @endif
            </div>
        </section>
    @endif
@endsection
