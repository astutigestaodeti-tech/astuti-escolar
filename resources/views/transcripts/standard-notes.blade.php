@extends('layouts.municipal')

@section('title', 'Observações padrão do histórico')
@section('body-class', 'pagina-observacoes-historico')

@php($base = ['municipio' => $municipality->slug])

@section('trilha')
    <a href="{{ route('network.panel.index', $base) }}">Painel da rede</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Observações padrão do histórico</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Secretaria de Educação</span>
            <h1>Observações padrão do histórico</h1>
            <p>Textos que a direção marca na emissão do histórico escolar, sem digitar de novo. Cada via guarda o texto como estava no dia.</p>
        </div>
    </div>

    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><x-icon name="alerta" :size="18" /><span>{{ $errors->first() }}</span></div>@endif

    <section class="folha" aria-labelledby="titulo-nova-observacao">
        <div class="folha-cabecalho"><div><h2 id="titulo-nova-observacao">{{ $editando ? 'Editar observação' : 'Nova observação' }}</h2></div></div>
        <form class="folha-corpo formulario-grade" method="POST"
            action="{{ $editando ? route('transcripts.standard-notes.update', [...$base, 'nota' => $editando->id]) : route('transcripts.standard-notes.store', $base) }}">
            @csrf
            <div class="formulario-campo">
                <label class="rotulo" for="obs-titulo">Nome curto *</label>
                <input class="entrada" id="obs-titulo" name="title" maxlength="80" required value="{{ old('title', $editando?->title) }}" placeholder="Ex.: Recuperação">
            </div>
            <div class="formulario-campo">
                <label class="rotulo" for="obs-ordem">Ordem na lista</label>
                <input class="entrada numero" id="obs-ordem" name="position" type="number" min="0" max="999" value="{{ old('position', $editando?->position ?? 0) }}">
            </div>
            <div class="formulario-campo largo">
                <label class="rotulo" for="obs-texto">Texto que vai no histórico *</label>
                <textarea class="entrada" id="obs-texto" name="body" rows="3" minlength="10" maxlength="600" required>{{ old('body', $editando?->body) }}</textarea>
                <p class="texto-ajuda">Até 600 letras. Escreva como deve sair impresso.</p>
            </div>
            @if ($editando)
                <label><input type="checkbox" name="active" value="1" @checked(old('active', $editando->active))> Aparece na emissão</label>
            @endif
            <div class="formulario-acoes">
                <button class="botao" type="submit">{{ $editando ? 'Salvar alterações' : 'Cadastrar observação' }}</button>
                @if ($editando)<a class="botao secundario" href="{{ route('transcripts.standard-notes.index', $base) }}">Cancelar</a>@endif
            </div>
        </form>
    </section>

    <section class="folha" aria-labelledby="titulo-lista-observacoes">
        <div class="folha-cabecalho"><div><h2 id="titulo-lista-observacoes">Observações cadastradas</h2></div></div>
        <div class="folha-corpo">
            @if ($notas->isEmpty())
                <p class="vazio">Nenhuma observação padrão ainda.</p>
            @else
                <div class="rolagem">
                    <table class="tabela">
                        <thead><tr><th scope="col" class="numero">Nº</th><th scope="col">Nome</th><th scope="col">Texto</th><th scope="col">Situação</th><th scope="col"><span class="sr-only">Ações</span></th></tr></thead>
                        <tbody>
                            @foreach ($notas as $nota)
                                <tr>
                                    <td class="numero">{{ $loop->iteration }}</td>
                                    <td>{{ $nota->title }}</td>
                                    <td>{{ $nota->body }}</td>
                                    <td>{{ $nota->active ? 'Aparece na emissão' : 'Desativada' }}</td>
                                    <td><a class="botao secundario" href="{{ route('transcripts.standard-notes.index', [...$base, 'editar' => $nota->id]) }}">Editar</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p>Total: {{ $notas->count() }}</p>
            @endif
        </div>
    </section>
@endsection
