@extends('layouts.documento')

@section('title', 'Pendências do cadastro por turma')
@section('documento-classe', 'relatorio-impressao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/relatorios.css') }}?v={{ filemtime(public_path('css/relatorios.css')) }}">
@endpush

@php
    $orientacaoDocumento = 'portrait';
    $voltarDocumento = route('school.pendencies.index', array_filter(['municipio' => $municipality->slug, 'escola' => $school->id, 'tipo' => $selectedType]));
    $identificacaoDocumento = array_filter(['Escola' => $school->name, 'Pendência' => $selectedType ? $types[$selectedType] : 'Todas',
        'Situação em' => now('America/Sao_Paulo')->format('d/m/Y')]);
    $numero = 0;
@endphp

@section('content')
    <div class="relatorio-corpo">
        <ul class="relatorio-resumo" aria-label="Resumo do cadastro">
            <li class="tom-neutro"><span class="valor">{{ $summary['total'] }}</span><span>Alunos</span></li>
            <li class="tom-verde"><span class="valor">{{ $summary['complete'] }}</span><span>Cadastro completo</span></li>
            <li class="tom-ouro"><span class="valor">{{ $summary['withPendencies'] }}</span><span>Com pendência</span></li>
        </ul>
        <section aria-labelledby="pend-tipos">
            <h2 id="pend-tipos">O que falta, por tipo</h2>
            <table class="tabela relatorio-tabela">
                <thead><tr><th scope="col">Pendência</th><th scope="col" class="numero">Alunos</th></tr></thead>
                <tbody>
                    @foreach ($types as $chave => $rotulo)
                        <tr><th scope="row">{{ $rotulo }}</th><td class="numero">{{ $summary['byType'][$chave] ?? 0 }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </section>

        <section aria-labelledby="pend-turmas">
            <h2 id="pend-turmas">Alunos com pendência, por turma</h2>
            @if ($total === 0)
                <p class="vazio">Nenhuma pendência{{ $selectedType ? ' deste tipo' : '' }}. O cadastro desta escola está em dia.</p>
            @else
                <p>Marque a última coluna quando corrigir no sistema.</p>
                @foreach ($byClass as $turma => $alunos)
                    <h3>{{ $turma }} <small>({{ $alunos->count() }})</small></h3>
                    <table class="tabela relatorio-tabela">
                        <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Aluno</th><th scope="col">O que falta</th><th scope="col">Corrigido</th></tr></thead>
                        <tbody>
                            @foreach ($alunos as $aluno)
                                <tr><td class="numero">{{ ++$numero }}</td><th scope="row">{{ $aluno['name'] }}</th>
                                    <td>{{ collect($aluno['pendencies'])->map(fn ($t) => $types[$t] ?? $t)->implode('; ') }}</td><td>( )</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                @endforeach
                <p class="lista-impressa-total"><strong>Total: {{ $total }} {{ $total === 1 ? 'aluno' : 'alunos' }} com pendência.</strong></p>
            @endif
        </section>
    </div>
@endsection
