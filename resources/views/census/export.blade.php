@extends('layouts.municipal')

@section('title', 'Gerar arquivo de migração do Educacenso')
@section('body-class', 'pagina-censo-turmas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/censo-turmas.css') }}?v={{ filemtime(public_path('css/censo-turmas.css')) }}">
@endpush

@section('trilha')
    @if ($rede)
        <a href="{{ route('census.readiness.index', ['municipio' => $municipality->slug]) }}">Conferência do Censo</a>
    @else
        <a href="{{ route('school.census.school.edit', ['municipio' => $municipality->slug, 'escola' => $abrangencia]) }}">Escola no Censo</a>
    @endif
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Gerar arquivo de migração</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Matrícula Inicial - V6 de {{ $ano }}</span>
            <h1>Gerar arquivo de migração</h1>
            <p>Conferência do Censo Escolar. A escola só entra inteira, sem recusas. O envio ao Inep é manual.</p>
        </div>
    </div>

    <section class="folha" aria-labelledby="titulo-geracao">
        <div class="folha-cabecalho"><div><h2 id="titulo-geracao">Abrangência e referência</h2>
            <p>Ensaio com o leiaute de 2026. A edição de 2027 depende da publicação e da atualização do leiaute.</p></div></div>
        <div class="folha-corpo">
            @if ($erro ?? null)
                <p role="alert">{{ $erro }}</p>
            @endif
            @if (! $anoDisponivel)
                <p role="status">Cadastre o ano letivo de {{ $ano }} antes de gerar o arquivo.</p>
            @endif
            <form method="POST" action="{{ route('census.export.generate', ['municipio' => $municipality->slug]) }}">
                @csrf
                <label class="rotulo" for="abrangencia">Abrangência</label>
                <select class="entrada" name="abrangencia" id="abrangencia" required>
                    @if ($rede)
                        <option value="rede" @selected($abrangencia === 'rede')>Toda a rede</option>
                    @endif
                    @foreach ($escolas as $escola)
                        <option value="{{ $escola->id }}" @selected($abrangencia === $escola->id)>{{ $escola->name }}</option>
                    @endforeach
                </select>
                <label class="rotulo" for="ano">Ano letivo</label>
                <select class="entrada" id="ano" name="ano" required>
                    <option value="{{ $ano }}">{{ $ano }}</option>
                </select>
                <label class="rotulo" for="data_referencia">Data de referência do Censo</label>
                <input class="entrada" id="data_referencia" name="data_referencia" type="date" value="{{ $dataReferencia }}" readonly required>
                <div class="formulario-acoes censo-secao">
                    <p class="texto-ajuda">É necessário ter confirmado o segundo fator nos últimos 15 minutos. O TXT não fica guardado no Astuti.</p>
                    <button class="botao" type="submit" @disabled(! $anoDisponivel)>Gerar resumo e lotes</button>
                </div>
            </form>
        </div>
    </section>

    @if ($resumo !== null)
        <section class="folha censo-secao" aria-labelledby="titulo-resumo">
            <div class="folha-cabecalho"><div><h2 id="titulo-resumo">Resumo da geração</h2>
                <p>{{ $resumo['total_escolas'] }} escolas conferidas, {{ $resumo['total_incluidas'] }} incluídas, {{ $resumo['total_excluidas'] }} excluídas, {{ $resumo['total_lotes'] }} lotes disponíveis.</p></div></div>
            <div class="folha-corpo">
                <p class="texto-ajuda">A aceitação local não substitui as verificações do Inep. Corrija as recusas na conferência da escola e gere novamente.</p>
                @forelse ($resumo['escolas'] as $item)
                    <div class="censo-secao">
                        <strong>{{ $escolas->get($item['escola_id'])->name }}</strong>
                        <p>{{ $item['situacao'] === 'incluida' ? 'Incluída' : 'Excluída' }}
                            @if ($item['situacao'] === 'incluida')
                                - {{ $item['lote'] }}
                            @elseif ($item['motivo'] === 'validacao_lote')
                                - Lote recusado na validação.
                            @elseif ($item['motivo'] === 'limite_tamanho')
                                - Escola excede o limite do arquivo.
                            @elseif ($item['motivo'] === 'serializacao')
                                - Falha no formato dos registros.
                            @else
                                - Pendências na montagem.
                            @endif
                        </p>
                        <p>Recusas por registro:
                            @foreach ($item['recusas_por_registro'] as $tipo => $quantidade)
                                {{ $tipo }}: {{ $quantidade }}@if (! $loop->last); @endif
                            @endforeach
                        </p>
                        <a href="{{ route('census.export.conference', ['municipio' => $municipality->slug, 'escola' => $item['escola_id']]) }}">Conferência desta escola</a>
                    </div>
                @empty
                    <p>Nenhuma escola na abrangência selecionada.</p>
                @endforelse
            </div>
        </section>

        <section class="folha censo-secao" aria-labelledby="titulo-lotes">
            <div class="folha-cabecalho"><div><h2 id="titulo-lotes">Lotes</h2>
                <p>O download refaz a geração e só entrega os mesmos bytes do resumo. Se os dados mudarem, gere novamente.</p></div></div>
            <div class="folha-corpo">
                @forelse ($resumo['lotes'] as $lote)
                    <div class="censo-secao">
                        <strong>{{ $lote['nome'] }}</strong>
                        <p>{{ $lote['escolas'] }} escolas, {{ $lote['bytes'] }} bytes. {{ $lote['situacao'] === 'aceito_localmente' ? 'Aceito na validação local' : 'Recusado na validação local' }}.</p>
                        <p class="texto-ajuda" style="overflow-wrap:anywhere">SHA-256: {{ $lote['sha256'] }}</p>
                        @if ($lote['situacao'] === 'aceito_localmente')
                            <form method="POST" action="{{ route('census.export.download', ['municipio' => $municipality->slug]) }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <input type="hidden" name="lote" value="{{ $lote['nome'] }}">
                                <button class="botao" type="submit">Baixar {{ $lote['nome'] }}</button>
                            </form>
                        @else
                            <p>Recusas por regra: {{ $lote['recusas_total'] }} no total.
                                @foreach ($lote['recusas_por_regra'] as $regra => $quantidade)
                                    Regra {{ $regra }}: {{ $quantidade }}@if (! $loop->last); @endif
                                @endforeach
                            </p>
                            @if ($lote['diagnosticos_omitidos'] > 0)
                                <p>{{ $lote['diagnosticos_omitidos'] }} diagnósticos adicionais omitidos pelo limite do validador.</p>
                            @endif
                        @endif
                    </div>
                @empty
                    <p>Nenhum lote disponível para download.</p>
                @endforelse
            </div>
        </section>
    @endif
@endsection
