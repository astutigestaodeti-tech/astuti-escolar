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
            <form method="GET" action="{{ route('students.merges.preview', ['municipio' => $municipality->slug]) }}" class="formulario">
                <div class="campo"><label for="mantido">Cadastro mantido (UUID)</label><input id="mantido" name="mantido" list="candidatos" required maxlength="36" autocomplete="off"></div>
                <div class="campo"><label for="origem">Cadastro duplicado (UUID)</label><input id="origem" name="origem" list="candidatos" required maxlength="36" autocomplete="off"></div>
                <datalist id="candidatos">
                    @foreach ($students as $student)
                        <option value="{{ $student->id }}">{{ $student->full_name }} - {{ $student->birth_date?->format('d/m/Y') ?? 'Nascimento não informado' }}</option>
                    @endforeach
                </datalist>
                <p>Pesquise os alunos e selecione os identificadores. É possível informar os UUIDs diretamente.</p>
                <button class="botao" type="submit">Conferir prévia</button>
            </form>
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
