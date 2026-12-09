@extends('layouts.municipal')

@section('title', 'Gestão de rubricas de alfabetização')
@section('body-class', 'pagina-alfabetizacao')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/alfabetizacao.css') }}?v={{ filemtime(public_path('css/alfabetizacao.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('literacy.network', ['municipio' => $municipality->slug]) }}">Alfabetização</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Rubricas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Gestão municipal</span><h1>Gestão de rubricas de alfabetização</h1><p>{{ $rotulo }}</p></div>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert">{{ $errors->first() }}</div>@endif
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Criar rascunho</h2><p>Defina os níveis de escrita e leitura antes da publicação.</p></div></div>
        <div class="folha-corpo">
            <p>Versões publicadas são imutáveis. A cópia conserva seus níveis e admite novos códigos; para redefinir níveis, crie um rascunho vazio.</p>
            <form method="POST" action="{{ route('literacy.rubrics.create', ['municipio' => $municipality->slug]) }}" class="alfabetizacao-form">
                @csrf
                <label>Origem <select class="entrada" name="copiar">
                    <option value="">Rascunho vazio</option>
                    @foreach ($published as $item)<option value="{{ $item->id }}">Copiar versão {{ $item->version }}</option>@endforeach
                </select></label>
                <button class="botao" type="submit">Criar rascunho</button>
            </form>
            <p class="texto-ajuda">Não inclua nomes de estudantes, diagnósticos ou informações individuais nos critérios pedagógicos.</p>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Versões da rubrica</h2><p>{{ $latest === null ? 'Nenhuma versão publicada.' : 'Última versão publicada por número: '.$latest.'.' }}</p></div></div>
        <div class="folha-corpo">
            <div class="rolagem alfabetizacao-rolagem" role="region" tabindex="0" aria-label="Versões da rubrica">
                <table class="tabela alfabetizacao-tabela">
                    <thead><tr><th scope="col">Versão</th><th scope="col">Situação</th><th scope="col">Níveis de escrita</th><th scope="col">Níveis de leitura</th><th scope="col">Acesso</th></tr></thead>
                    <tbody>
                        @forelse ($versions as $item)
                            <tr><th scope="row">Versão {{ $item->version }}</th><td>{{ $item->status === 'published' ? 'Publicada' : 'Rascunho' }}</td><td>{{ $item->writing_count }}</td><td>{{ $item->reading_count }}</td><td><a href="{{ route('literacy.rubrics.show', ['municipio' => $municipality->slug, 'versao' => $item->id]) }}">{{ $item->status === 'published' ? 'Consultar' : 'Completar rascunho' }}</a></td></tr>
                        @empty
                            <tr><td colspan="5">Nenhuma rubrica cadastrada.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $versions->links() }}
        </div>
    </section>
@endsection
