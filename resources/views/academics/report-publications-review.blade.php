@extends('layouts.municipal')
@section('title', 'Conferir boletins antes de publicar')
@section('body-class', 'pagina-notas')
@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush
@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
    $pendentes = $rows->filter(fn (array $row): bool => $row['missing']->isNotEmpty() || $row['frequency'] === null)->count();
@endphp
@section('trilha')
    <a href="{{ route('school.classes.report-publications.index', $params) }}">Publicação de boletins</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Conferir antes de publicar</span>
@endsection
@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Conferir boletins antes de publicar</h1>
            <p>{{ $class->name }} · {{ $period->number }}º {{ $period->kind }} · {{ $school->name }}</p></div>
        <a class="botao secundario" href="{{ route('school.classes.report-publications.index', $params) }}">Voltar à publicação</a>
    </div>
    <section class="folha" aria-labelledby="titulo-conferencia-boletins">
        <div class="folha-cabecalho"><div><h2 id="titulo-conferencia-boletins">{{ $pendentes === 0 ? 'Todos os boletins estão completos' : \App\Support\Plural::de($pendentes, 'boletim com pendência', 'boletins com pendência') }}</h2>
            <p>O que cada boletim mostraria se fosse publicado agora. Nada é gravado nesta tela.</p></div></div>
        <div class="folha-corpo">
            @if ($rows->isEmpty())
                <p>Não há matrículas ativas nesta turma para o período.</p>
            @else
                <div class="rolagem">
                    <table class="tabela">
                        <caption class="sr-only">Conferência dos boletins da turma</caption>
                        <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Aluno</th><th scope="col">Sem nota no período</th><th scope="col">Abaixo da média</th><th scope="col" class="numero">Frequência</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td class="numero">{{ $loop->iteration }}</td>
                                    <th scope="row">{{ $row['name'] }}</th>
                                    <td>{{ ! $row['numeric'] ? 'Avaliação por parecer' : ($row['missing']->isEmpty() ? 'Nenhum' : $row['missing']->implode(', ')) }}</td>
                                    <td>{{ ! $row['numeric'] ? '-' : ($row['below']->isEmpty() ? 'Nenhum' : $row['below']->implode(', ')) }}</td>
                                    <td class="numero">{{ $row['frequency'] === null ? 'Sem chamada' : number_format($row['frequency'], 1, ',', '.').'%' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-lista-impressa-total :total="$rows->count()" singular="aluno" plural="alunos" :filtros="['Período' => $period->number.'º '.$period->kind]" />
            @endif
            <p class="texto-ajuda">Componente sem nota aparece no boletim como "-", e não como zero. Corrija as notas antes de publicar, se for o caso.</p>
        </div>
    </section>
@endsection
