@extends('layouts.documento')

@section('title', 'Alunos com faltas acima do limite - Conselho Tutelar')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'landscape';
    $voltarDocumento = route('school.active-search.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year?->year]);
    $turmaEscolhida = $selectedClass ? $classes->firstWhere('id', $selectedClass)?->name : null;
    $identificacaoDocumento = array_filter([
        'Escola' => $school->name,
        'Ano letivo' => $year?->year,
        'Turma' => $turmaEscolhida ?? 'Todas',
        'Situação em' => now('America/Sao_Paulo')->format('d/m/Y'),
    ]);
    $percentual = fn (?float $valor): string => $valor === null ? '-' : number_format($valor, 1, ',', '.').'%';
@endphp

@section('content')
    <div class="relatorio-corpo">
        <p>Relação prevista no art. 12, inciso VIII, da Lei nº 9.394/1996 (LDB), com a redação da Lei nº 13.803/2019: alunos com faltas acima de 30% do limite permitido em lei, conforme os dias letivos do ano e os parâmetros da busca ativa. Faltas justificadas também contam como ausência.</p>
        @if ($year === null)
            <p class="vazio">Nenhum ano letivo cadastrado.</p>
        @elseif ($rows->isEmpty())
            <p class="vazio">Nenhum aluno passou do limite de faltas{{ $turmaEscolhida ? ' nesta turma' : '' }} até hoje. Não há relação a enviar ao Conselho Tutelar.</p>
        @else
            <div class="rolagem">
                <table class="tabela relatorio-tabela">
                    <thead><tr>
                        <th scope="col" class="numero">Nº</th><th scope="col">Aluno</th><th scope="col">Nascimento</th><th scope="col">Turma</th>
                        <th scope="col" class="numero">Frequência</th><th scope="col" class="numero">Faltas</th><th scope="col" class="numero">Justificadas</th>
                        <th scope="col" class="numero">Limite</th><th scope="col">Responsável</th><th scope="col">Telefone</th><th scope="col">Ofício</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($rows as $linha)
                            <tr>
                                <td class="numero">{{ $loop->iteration }}</td>
                                <th scope="row">{{ $linha['aluno'] }}@if ($linha['conferir'])<br><small>Conferir: dias letivos pendentes</small>@endif</th>
                                <td>{{ $linha['nascimento'] ?? '-' }}</td>
                                <td>{{ $linha['turma'] ?? '-' }}</td>
                                <td class="numero">{{ $percentual($linha['frequencia']) }}</td>
                                <td class="numero">{{ $linha['faltas'] }}</td>
                                <td class="numero">{{ $linha['justificadas'] }}</td>
                                <td class="numero">{{ $linha['limite'] === null ? '-' : number_format($linha['limite'], 1, ',', '.') }}</td>
                                <td>{{ $linha['responsavel'] ?? 'Sem responsável autorizado' }}</td>
                                <td>{{ $linha['telefone'] ?? '-' }}</td>
                                <td>{{ $linha['oficio'] ?? 'Não emitido' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="lista-impressa-total"><strong>Total: {{ $rows->count() }} {{ $rows->count() === 1 ? 'aluno' : 'alunos' }}.</strong></p>
            <div class="declaracao-assinatura"><span>Assinatura e carimbo da direção</span></div>
        @endif
    </div>
@endsection
