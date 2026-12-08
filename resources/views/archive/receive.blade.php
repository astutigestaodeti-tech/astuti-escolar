@extends('layouts.municipal')

@section('title', 'Receber histórico de escola anterior')

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp

@section('trilha')
    <a href="{{ route('school.students.show', $params) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Recebimento do acervo</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Acervo digital</span>
            <h1>Receber histórico de escola anterior</h1>
            <p>{{ $student->full_name }} - {{ $school->name }}</p>
        </div>
        <a class="botao secundario" href="{{ route('school.students.show', $params) }}">Voltar à ficha</a>
    </div>
    @if ($mensagem !== null)
        <div class="status-erro" role="alert">{{ $mensagem }} Selecione o arquivo novamente para tentar outro envio.</div>
    @endif
    @if ($resultado !== null)
        <section class="folha" aria-labelledby="titulo-recibo">
            <div class="folha-cabecalho"><div><h2 id="titulo-recibo">Resultado do recebimento</h2></div></div>
            <div class="folha-corpo">
                <p role="status">{{ $resultado['duplicado'] ? 'Este arquivo já foi recebido nesta escola para este aluno. Nenhuma nova versão foi criada.' : 'Original recebido. A versão aguarda conferência humana.' }}</p>
                <p>Versão {{ $resultado['numero'] }}. Referência: {{ $resultado['versao'] }}.</p>
                <a class="botao secundario" href="{{ route('school.students.archive.create', [...$params, 'documento' => $resultado['documento']]) }}">Receber nova versão deste documento</a>
            </div>
        </section>
    @endif
    <section class="folha" aria-labelledby="titulo-envio">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-envio">{{ $documento === null ? 'Novo documento' : 'Nova versão do documento indicado' }}</h2>
                <p>Cópia de apoio e conferência. Preserve o original físico; não envie laudos ou outros documentos.</p></div>
        </div>
        <form method="POST" enctype="multipart/form-data" action="{{ route('school.students.archive.store', $params) }}">
            @csrf
            @if ($documento !== null)
                <input type="hidden" name="documento" value="{{ $documento }}">
            @endif
            <div class="folha-corpo">
                <div class="formulario-grade">
                    <div class="formulario-campo largo">
                        <label class="rotulo" for="origem">Origem do histórico *</label>
                        <select class="entrada" id="origem" name="origem" required>
                            <option value="">Selecione</option>
                            <option value="physical_scan">Digitalização de original físico</option>
                            <option value="digital_received">Arquivo recebido digitalmente</option>
                        </select>
                    </div>
                    <div class="formulario-campo largo">
                        <label class="rotulo" for="arquivo">Arquivo do histórico *</label>
                        <input class="entrada" id="arquivo" name="arquivo" type="file" accept="application/pdf,image/jpeg,image/png" aria-describedby="acervo-limites" required>
                        <p class="texto-ajuda" id="acervo-limites">Um arquivo PDF, JPEG ou PNG, até {{ $limite }}. PDF até 50 páginas; imagem até 40 megapixels. A confirmação recente do segundo fator é necessária; se expirar, escolha o arquivo novamente.</p>
                    </div>
                </div>
                <button class="botao" type="submit">Receber original</button>
            </div>
        </form>
    </section>
@endsection
