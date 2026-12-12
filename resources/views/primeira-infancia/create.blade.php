@extends('layouts.municipal')

@section('title', 'Novo lote da primeira infância')

@push('head')
    <script src="{{ asset('js/primeira-infancia-grade.js') }}?v={{ filemtime(public_path('js/primeira-infancia-grade.js')) }}" defer></script>
    <link rel="stylesheet" href="{{ asset('css/primeira-infancia-grade.css') }}?v={{ filemtime(public_path('css/primeira-infancia-grade.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo"><div><span class="contexto">Primeira infância</span><h1>{{ $role === 'education' ? 'Registrar lote recebido' : 'Novo lote de encaminhamento' }}</h1><p>Digite as fichas recebidas ou importe uma planilha. Nenhum envio externo é realizado pelo sistema.</p></div></div>
    @if (session('pi_error'))
        <div class="status-erro" role="alert">{{ session('pi_error') }}</div>
    @endif
    @if (! $configured)
        <section class="folha"><div class="folha-corpo"><p>Os prazos e a retenção ainda não foram configurados pelo município.</p></div></section>
    @else
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>1. Digitar crianças</h2><p>Até 30 linhas. Use Enter para avançar para o próximo campo. As datas podem ser DD/MM/AAAA ou AAAA-MM-DD.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('primeira-infancia.preview', ['municipio' => $municipality->slug]) }}" autocomplete="off" class="pi-form" data-pi-grade>
                    @csrf
                    <input type="hidden" name="source" value="manual">
                    @include('primeira-infancia.batch-fields')
                    <div class="rolagem">
                        <table class="tabela pi-grade">
                            <thead><tr><th>Linha</th><th>Criança</th><th>Nascimento</th><th>Responsável</th><th>Telefone</th><th>Território</th><th>Endereço</th><th>Situação a verificar</th><th>Outra: descreva</th><th>NIS opcional</th></tr></thead>
                            <tbody data-pi-rows>
                                @include('primeira-infancia.manual-row', ['number' => 1])
                            </tbody>
                        </table>
                    </div>
                    <template data-pi-template>
                        @include('primeira-infancia.manual-row', ['number' => '__ROW__'])
                    </template>
                    <div class="pi-actions">
                        <button class="botao secundario" type="button" data-pi-add>Adicionar linha</button>
                        <span data-pi-count aria-live="polite">1 de 30 linhas</span>
                        <button class="botao" type="submit">Conferir fichas</button>
                    </div>
                </form>
            </div>
        </section>
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>2. Importar planilha CSV</h2><p>Até 500 fichas e 1 MB. UTF-8 ou Latin-1. Não inclua renda ou outros integrantes da família.</p></div></div>
            <div class="folha-corpo">
                <p><a class="botao secundario" href="{{ route('primeira-infancia.template', ['municipio' => $municipality->slug]) }}">Baixar modelo CSV para Excel</a></p>
                <p>Nascimento: DD/MM/AAAA ou AAAA-MM-DD. Situação: sem_informacao, nao_frequencia_informada ou outra. NIS opcional. Use a coluna outra_situacao somente se a situação for outra. Use os territórios cadastrados; demais valores serão classificados como Outro / não informado.</p>
                <form method="POST" enctype="multipart/form-data" action="{{ route('primeira-infancia.preview', ['municipio' => $municipality->slug]) }}" class="pi-form">
                    @csrf
                    <input type="hidden" name="source" value="csv">
                    @include('primeira-infancia.batch-fields')
                    <label>Arquivo CSV <input type="file" name="csv" accept=".csv,text/csv,text/plain" required></label>
                    <div><button class="botao" type="submit">Conferir planilha</button></div>
                </form>
            </div>
        </section>
    @endif
    <a class="botao secundario" href="{{ route('primeira-infancia.index', ['municipio' => $municipality->slug]) }}">Voltar aos lotes</a>
@endsection
