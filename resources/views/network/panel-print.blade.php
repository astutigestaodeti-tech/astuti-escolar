@extends('layouts.documento')

@section('title', 'Resumo da rede municipal de ensino')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route('network.panel.index', array_filter(['municipio' => $municipality->slug, 'ano' => $year?->id, 'ordenar' => $order]));
    $identificacaoDocumento = array_filter([
        'Ano letivo' => $year?->year,
        'Situação em' => now('America/Sao_Paulo')->format('d/m/Y'),
    ]);
    $n = fn (int $v): string => number_format($v, 0, ',', '.');
@endphp

@section('content')
    <div class="relatorio-corpo">
        <ul class="relatorio-resumo" aria-label="Números da rede">
            <li class="tom-neutro"><span class="valor">{{ $n($totals['schools']) }}</span><span>Escolas ativas</span></li>
            <li class="tom-azul"><span class="valor">{{ $n($totals['students']) }}</span><span>Alunos</span></li>
            <li class="tom-azul"><span class="valor">{{ $n($totals['classes']) }}</span><span>Turmas</span></li>
            <li class="tom-vermelho"><span class="valor">{{ $n($totals['alerts']) }}</span><span>Alertas de falta</span></li>
            <li class="tom-ouro"><span class="valor">{{ $n($totals['pendencies']) }}</span><span>Cadastros com pendência</span></li>
            <li class="tom-verde"><span class="valor">{{ $n($totals['transport']) }}</span><span>Usam transporte</span></li>
        </ul>

        <section aria-labelledby="resumo-atencao">
            <h2 id="resumo-atencao">O que precisa de atenção</h2>
            @if ($attention === [])
                <p>Nenhum ponto de atenção na rede hoje.</p>
            @else
                <ul>
                    @foreach ($attention as $item)
                        <li><strong>{{ $item['rotulo'] }}: {{ $n((int) $item['total']) }}.</strong> {{ $item['detalhe'] }}</li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section aria-labelledby="resumo-escolas">
            <h2 id="resumo-escolas">Escolas da rede</h2>
            <table class="tabela relatorio-tabela">
                <thead><tr>
                    <th scope="col" class="numero">Nº</th><th scope="col">Escola</th><th scope="col" class="numero">Alunos</th><th scope="col" class="numero">Turmas</th>
                    <th scope="col" class="numero">Alertas de falta</th><th scope="col" class="numero">Pendências</th><th scope="col" class="numero">Sem responsável</th>
                    <th scope="col" class="numero">Transporte</th><th scope="col" class="numero">Dias letivos previstos</th>
                </tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td class="numero">{{ $loop->iteration }}</td>
                            <th scope="row">{{ $row['school']->name }}</th>
                            <td class="numero">{{ $n((int) $row['students']) }}</td>
                            <td class="numero">{{ $n((int) $row['classes']) }}</td>
                            <td class="numero">{{ $n((int) $row['alerts']) }}</td>
                            <td class="numero">{{ $n((int) $row['pendencies']) }}</td>
                            <td class="numero">{{ $n((int) $row['without_guardian']) }}</td>
                            <td class="numero">{{ $n((int) $row['transport']) }}</td>
                            <td class="numero">{{ $row['planned_days'] ?? '-' }}@if ($row['planned_days'] !== null && $row['planned_days'] < 200) <span class="selo alerta">abaixo de 200</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot><tr>
                    <th scope="row" colspan="2">Total da rede</th>
                    <td class="numero">{{ $n($totals['students']) }}</td><td class="numero">{{ $n($totals['classes']) }}</td>
                    <td class="numero">{{ $n($totals['alerts']) }}</td><td class="numero">{{ $n($totals['pendencies']) }}</td>
                    <td class="numero">{{ $n($totals['without_guardian']) }}</td><td class="numero">{{ $n($totals['transport']) }}</td>
                    @php
                        $diasPrevistos = collect($rows)->pluck('planned_days')->filter(fn ($d) => $d !== null);
                    @endphp
                    <td class="numero">{{ $diasPrevistos->isEmpty() ? '-' : ($diasPrevistos->min() === $diasPrevistos->max() ? $diasPrevistos->min().' em todas' : $diasPrevistos->min().' a '.$diasPrevistos->max()) }}</td>
                </tr></tfoot>
            </table>
        </section>
    </div>
@endsection
