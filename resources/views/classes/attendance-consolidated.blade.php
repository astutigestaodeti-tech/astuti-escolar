@extends('layouts.municipal')
@section('title', 'Frequência consolidada')
@section('body-class', 'pagina-frequencia-consolidada')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/frequencia-consolidada.css') }}?v={{ filemtime(public_path('css/frequencia-consolidada.css')) }}">
@endpush
@php
    $pct = fn ($value) => $value === null ? 'Não informado' : number_format($value, 1, ',', '.').'%';
@endphp
@section('content')
    <div class="folha-titulo consolidado-acoes">
        <div><span class="contexto">Frequência escolar</span><h1>Frequência consolidada</h1><p>{{ $scopeName }} | Consulta somente de leitura</p></div>
        <div class="acoes-titulo">
            @if($year && $from)<a class="botao" href="{{ route($indexRoute, [...$params, ...$selection, 'imprimir' => 1]) }}">Relatório A4 agregado</a>@endif
        </div>
    </div>
    @unless($print)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Filtros</h2></div>
            <div class="folha-corpo">
                <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
                @if($years->isNotEmpty())
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="consolidado-form">
                        <label>Ano letivo <select class="entrada" name="ano" required>
                            @if ($year === null)
                                <option value="" selected>Selecione o ano</option>
                            @endif
                            @foreach ($years as $item)
                                <option value="{{ $item->id }}" @selected($year?->id === $item->id)>{{ $item->year }}</option>
                            @endforeach
                        </select></label>
                        <button class="botao secundario" type="submit">Selecionar ano</button>
                    </form>
                @endif
                @if ($year)
                    <form method="GET" action="{{ route($indexRoute, $params) }}" class="consolidado-form">
                        <input type="hidden" name="ano" value="{{ $year->id }}">
                        <label>Período <select name="periodo" class="entrada"><option value="mes" @selected($periodType === 'mes')>Mês</option>@if($periods->isNotEmpty())<option value="bimestre" @selected($periodType === 'bimestre')>Bimestre</option>@endif<option value="ano" @selected($periodType === 'ano')>Ano letivo</option></select></label>
                        <label>Mês (se mensal) <input class="entrada" name="mes" type="month" value="{{ $month?->format('Y-m') }}"></label>
                        @if($periods->isNotEmpty())<label>Bimestre (se bimestral) <select class="entrada" name="bimestre">@foreach($periods as $item)<option value="{{ $item->number }}" @selected($bimester?->id === $item->id)>{{ $item->number }}º ({{ $item->starts_on->format('d/m') }} a {{ $item->ends_on->format('d/m') }})</option>@endforeach</select></label>@endif
                        @unless($school)
                            <label>Escola <select class="entrada" name="escola_id"><option value="">Todas</option>@foreach($schools as $item)<option value="{{ $item->id }}" @selected($selectedSchool === $item->id)>{{ $item->name }}</option>@endforeach</select></label>
                        @endunless
                        @unless($class)
                            <label>Turma <select class="entrada" name="turma_id"><option value="">Todas</option>@foreach($classOptions as $item)<option value="{{ $item->id }}" @selected($selectedClass === $item->id)>{{ $schools->firstWhere('id', $item->school_id)?->name }} | {{ $item->name }}</option>@endforeach</select></label>
                        @endunless
                        <label>Etapa <select class="entrada" name="etapa"><option value="">Todas</option>@foreach($stages as $key => $label)<option value="{{ $key }}" @selected($stage === $key)>{{ $label }}</option>@endforeach</select></label>
                        <button class="botao" type="submit">Consultar</button>
                    </form>
                @else
                    <p>Nenhum ano letivo cadastrado.</p>
                @endif
            </div>
        </section>
    @endunless
    @include('classes.partials.attendance-consolidated-data')
    @if($detail !== null)
        <section class="folha">
            <div class="folha-cabecalho"><h2>Detalhe por matrícula</h2></div>
            <div class="folha-corpo"><p>A frequência do ano aparece à parte, só como referência. Aluno vindo de outra escola, ou com data de entrada ou saída incerta, precisa de conferência.</p><a href="{{ route('school.classes.attendance-conference.index', [...$params, 'ano' => $year->id, 'mes' => $month?->format('Y-m')]) }}">Conferir chamadas e dias individualmente</a></div>
            <div class="rolagem"><table class="tabela consolidado-tabela">
                <thead><tr><th scope="col">Aluno</th><th scope="col">P / F / J</th><th scope="col">Cobertura</th><th scope="col">Frequência registrada</th><th scope="col">Percurso anual</th></tr></thead>
                <tbody>@forelse($detail['links'] as $link)
                    <tr><th scope="row">{{ $link['name'] }}</th><td>{{ $link['present'] }} / {{ $link['absent'] }} / {{ $link['justified'] }}</td><td>{{ $link['window_uncertain'] ? 'Janela a conferir' : $link['registered'].'/'.$link['expected'] }}</td><td>{{ $pct($link['frequency']) }}</td><td>@if($link['annual_path']['state'] === 'complete'){{ $link['annual_path']['present'] }}/{{ $link['annual_path']['marks'] }} ({{ $pct($link['annual_path']['percentage']) }}) | Origem: {{ $link['annual_path']['origin_present'] }}/{{ $link['annual_path']['origin_marks'] }}@else A conferir @endif</td></tr>
                @empty<tr><td colspan="5">Nenhuma matrícula no período.</td></tr>@endforelse</tbody>
            </table></div>
        </section>
    @endif
@endsection
