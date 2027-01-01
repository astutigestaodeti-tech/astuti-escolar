@extends('layouts.documento')

@section('title', 'Calendário escolar '.$year->year)
@section('documento-classe', 'relatorio-impressao calendario-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'portrait';
    $voltarDocumento = route('school.calendar.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year->id]);
    $identificacaoDocumento = ['Escola' => $school->name, 'Ano letivo' => $year->year,
        'Período' => $year->start_date->format('d/m/Y').' a '.$year->end_date->format('d/m/Y')];
    $horas = $plannedDays * 4;
    $meses = [];
    for ($m = $year->start_date->copy()->startOfMonth(); $m->lte($year->end_date); $m->addMonth()) {
        $meses[] = $m->copy();
    }
    $nomesMes = [1 => 'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];
    $datas = $entries->sortBy(fn ($d) => $d->date->toDateString())->values();
    $tipos = \App\Models\Tenant\SchoolCalendarDay::KINDS;
@endphp

@section('content')
    <div class="relatorio-corpo">
        <ul class="relatorio-resumo" aria-label="Resumo do calendário">
            <li class="{{ $plannedDays >= 200 ? 'tom-verde' : 'tom-vermelho' }}"><span class="valor">{{ $plannedDays }}</span><span>Dias letivos previstos</span></li>
            <li class="tom-neutro"><span class="valor">200</span><span>Mínimo da LDB</span></li>
            <li class="{{ $horas >= 800 ? 'tom-azul' : 'tom-vermelho' }}"><span class="valor">{{ $horas }} h</span><span>Carga com 4 h por dia</span></li>
            <li class="tom-ouro"><span class="valor">{{ $entries->whereIn('kind', ['holiday', 'recess', 'non_school_day'])->count() }}</span><span>Datas sem aula</span></li>
        </ul>
        @if ($plannedDays < 200)
            <p><strong>Faltam {{ 200 - $plannedDays }} dias letivos para o mínimo de 200 dias da LDB (art. 24, I).</strong> Inclua dias letivos extras ou reveja recessos antes de homologar o calendário.</p>
        @endif

        <div class="calendario-meses">
            @foreach ($meses as $mes)
                @php
                    $inicio = $mes->copy()->startOfWeek(\Illuminate\Support\Carbon::SUNDAY);
                    $fim = $mes->copy()->endOfMonth()->endOfWeek(\Illuminate\Support\Carbon::SATURDAY);
                    $letivosMes = collect($dayMap)->filter(fn ($k, $d) => str_starts_with($d, $mes->format('Y-m')) && in_array($k, ['letivo', 'extra'], true))->count();
                @endphp
                <table class="calendario-mes">
                    <caption>{{ $nomesMes[$mes->month] }} <span>{{ $letivosMes }} dias</span></caption>
                    <thead><tr>@foreach (['D', 'S', 'T', 'Q', 'Q', 'S', 'S'] as $d)<th scope="col">{{ $d }}</th>@endforeach</tr></thead>
                    <tbody>
                        @for ($dia = $inicio->copy(); $dia->lte($fim); $dia->addDay())
                            @if ($dia->dayOfWeek === 0)<tr>@endif
                            @php $tipo = $dia->month === $mes->month ? ($dayMap[$dia->toDateString()] ?? 'fora') : 'vazio'; @endphp
                            <td class="dia-{{ $tipo }}">{{ $dia->month === $mes->month ? $dia->day : '' }}</td>
                            @if ($dia->dayOfWeek === 6)</tr>@endif
                        @endfor
                    </tbody>
                </table>
            @endforeach
        </div>
        <p class="calendario-legenda"><span class="dia-letivo">Letivo</span> <span class="dia-extra">Letivo extra</span> <span class="dia-feriado">Feriado</span> <span class="dia-recesso">Recesso</span> <span class="dia-nao_letivo">Não letivo</span></p>

        @if ($periods->isNotEmpty())
            <section aria-labelledby="cal-periodos">
                <h2 id="cal-periodos">Dias letivos por {{ $periods->first()->kind }}</h2>
                <table class="tabela relatorio-tabela">
                    <thead><tr><th scope="col">Período</th><th scope="col">Início</th><th scope="col">Fim</th><th scope="col" class="numero">Dias letivos</th></tr></thead>
                    <tbody>
                        @foreach ($periods as $p)
                            <tr><th scope="row">{{ $p->number }}º {{ $p->kind }}</th><td>{{ $p->starts_on->format('d/m/Y') }}</td><td>{{ $p->ends_on->format('d/m/Y') }}</td><td class="numero">{{ $schoolDaysIn($p->starts_on->toDateString(), $p->ends_on->toDateString()) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><th scope="row" colspan="3">Total do ano</th><td class="numero">{{ $plannedDays }}</td></tr></tfoot>
                </table>
            </section>
        @endif

        <section aria-labelledby="cal-datas">
            <h2 id="cal-datas">Feriados, recessos e eventos</h2>
            @if ($datas->isEmpty())
                <p class="vazio">Nenhuma data cadastrada. As datas são lançadas na tela Calendário da escola.</p>
            @else
                <table class="tabela relatorio-tabela">
                    <thead><tr><th scope="col">Data</th><th scope="col">Tipo</th><th scope="col">Descrição</th></tr></thead>
                    <tbody>
                        @foreach ($datas as $d)
                            <tr><td class="numero">{{ $d->date->format('d/m/Y') }}</td><td>{{ $tipos[$d->kind] ?? $d->kind }}</td><td>{{ $d->description }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
        <div class="declaracao-assinatura"><span>Direção da escola</span></div>
    </div>
@endsection
