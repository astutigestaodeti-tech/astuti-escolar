@extends('layouts.municipal')

@section('title', 'Unificação de alunos')

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Secretaria da rede</span><h1>Unificação de alunos</h1><p>Confira cadastros repetidos. Nenhum cadastro original será apagado.</p></div>
    </div>
    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif
    @foreach (session('merge_errors', []) as $message)
        <p role="alert">{{ $message }}</p>
    @endforeach
    <section class="folha">
        <div class="folha-cabecalho"><h2>Escolher cadastros</h2></div>
        <form class="busca" method="GET" action="{{ route('students.merges.index', ['municipio' => $municipality->slug]) }}" role="search">
            <div class="campo"><x-icon name="busca" :size="18" /><label class="sr-only" for="busca">Nome, RA ou CPF</label><input id="busca" name="busca" type="search" value="{{ $search }}" maxlength="120" placeholder="Nome, RA ou CPF"></div>
            <button class="botao" type="submit">Pesquisar</button>
        </form>
        <div class="folha-corpo">
            @if ($students->count() === 50)
                <p>Até 50 resultados. Refine a busca, se necessário.</p>
            @endif
            @if ($search === '')
                <p class="texto-ajuda">Pesquise pelo nome, RA ou CPF. Os cadastros encontrados aparecem aqui para você escolher qual fica e qual é o repetido.</p>
            @elseif ($students->isEmpty())
                <p class="vazio">Nenhum cadastro encontrado para esta busca.</p>
            @else
                {{-- Escolha pela lista (padrão do PI): ninguém digita identificador técnico. --}}
                <form method="GET" action="{{ route('students.merges.preview', ['municipio' => $municipality->slug]) }}" class="unificacao-escolha">
                    <div class="rolagem">
                        <table class="tabela">
                            <caption class="sr-only">Cadastros encontrados para unificar</caption>
                            <thead><tr><th>Aluno</th><th>RA</th><th>Nascimento</th><th class="centro">Fica</th><th class="centro">Repetido</th></tr></thead>
                            <tbody>
                            @foreach ($students as $student)
                                <tr>
                                    <td><strong>{{ $student->full_name }}</strong><details class="detalhe-tecnico"><summary>Detalhe técnico</summary><code>{{ $student->id }}</code></details></td>
                                    <td class="numero">{{ $student->ra ?? 'Não informado' }}</td>
                                    <td class="numero">{{ $student->birth_date?->format('d/m/Y') ?? 'Não informado' }}</td>
                                    <td class="centro"><input type="radio" name="mantido" value="{{ $student->id }}" required aria-label="Manter o cadastro de {{ $student->full_name }}"></td>
                                    <td class="centro"><input type="radio" name="origem" value="{{ $student->id }}" required aria-label="Marcar como repetido o cadastro de {{ $student->full_name }}"></td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    <p class="texto-ajuda">Escolha um cadastro em "Fica" e outro em "Repetido". A prévia mostra tudo antes de qualquer alteração.</p>
                    <div class="formulario-acoes"><button class="botao" type="submit">Conferir prévia</button></div>
                </form>
            @endif
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Histórico de unificações</h2></div>
        <div class="rolagem">
            <table class="tabela">
                <thead><tr><th>Cadastro original</th><th>Mantido</th><th>Data</th><th>Situação</th><th>Ação</th></tr></thead>
                <tbody>
                @forelse ($history as $item)
                    <tr>
                        <td><a href="{{ route('students.merges.identity', ['municipio' => $municipality->slug, 'cadastro' => $item->merged_student_id]) }}">{{ $item->merged_name }}</a></td>
                        <td><a href="{{ route('students.merges.identity', ['municipio' => $municipality->slug, 'cadastro' => $item->kept_student_id]) }}">{{ $item->kept_name }}</a></td>
                        <td>{{ \Illuminate\Support\Carbon::parse($item->merged_at)->format('d/m/Y H:i') }}</td>
                        <td>{{ $item->reverted_at === null ? 'Ativa' : 'Desfeita' }}</td>
                        <td>@if ($item->reverted_at === null)<a href="{{ route('students.merges.revert-form', ['municipio' => $municipality->slug, 'unificacao' => $item->id]) }}">Conferir reversão</a>@else Sem ação @endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5">Nenhuma unificação registrada.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="folha-corpo">
            <nav class="paginacao" aria-label="Paginação">
                @if ($history->previousPageUrl())<a href="{{ $history->previousPageUrl() }}">Anterior</a>@endif
                <span>Página {{ $history->currentPage() }} de {{ $history->lastPage() }}</span>
                @if ($history->nextPageUrl())<a href="{{ $history->nextPageUrl() }}">Próxima</a>@endif
            </nav>
        </div>
    </section>
@endsection
