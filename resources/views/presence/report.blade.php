@extends('layouts.municipal')

@section('title', 'Relatório por período do Sistema Presença')
@section('body-class', 'pagina-relatorio-presenca')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/presenca-relatorio-periodo.css') }}?v={{ filemtime(public_path('css/presenca-relatorio-periodo.css')) }}">
@endpush

@section('trilha')
    <a href="{{ $urlOrigem }}">Sistema Presença</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Relatório por período</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">{{ $tituloEscopo }}</span>
            <h1>Relatório por período do Sistema Presença</h1>
            <p>Acompanhamento da frequência escolar para reunião intersetorial da Educação com a Assistência Social e o CRAS.</p>
        </div>

        <a class="botao secundario" href="{{ $urlOrigem }}">
            Voltar ao Sistema Presença
        </a>
    </div>

    <div class="nota" role="note">
        <x-icon name="info" :size="18" />

        <div>
            <p><strong>Uso restrito - reunião intersetorial Educação e Assistência Social</strong></p>

            @if ($somenteBeneficiarios)
                <p>
                    <strong>Seleção de beneficiários informados.</strong>
                    A relação considera a última condição registrada
                    no cadastro social, não a situação histórica
                    do estudante no período selecionado.
                </p>

                <p>
                    A escola consulta somente cadastros sociais de
                    estudantes com matrícula ativa na própria escola.
                    O NIS é apresentado exclusivamente de forma mascarada.
                </p>
            @else
                <p>
                    Este relatório apresenta alunos na faixa etária
                    acompanhada pelo Sistema Presença.
                    A inclusão de um aluno nesta relação não indica
                    que ele seja beneficiário do Bolsa Família.
                </p>
            @endif

            <p>A frequência apresentada corresponde à apuração local e deve ser conferida no Sistema Presença federal.</p>

            <p>A consulta nominal e a abertura da versão para impressão são auditadas.</p>
        </div>
    </div>

    <section class="folha" aria-labelledby="presenca-relatorio-filtros">
        <div class="folha-cabecalho">
            <div>
                <h2 id="presenca-relatorio-filtros">Exercício e período</h2>
                <p>Selecione o período que será analisado na reunião.</p>
            </div>
        </div>

        <div class="folha-corpo">
            <form method="GET"
                  action="{{ $urlConsulta }}"
                  class="relatorio-presenca-filtros">

                <div class="relatorio-presenca-campo">
                    <label for="exercicio">Exercício</label>

                    <select id="exercicio" name="exercicio">
                        <option value="">Ano de referência</option>

                        @foreach ($anos as $candidato)
                            <option value="{{ $candidato->year }}"
                                @selected($ano?->year === $candidato->year)>
                                {{ $candidato->year }}
                                · {{ \App\Academics\SchoolYearReference::forYear($candidato)->label() }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="relatorio-presenca-campo">
                    <label for="periodo">Período</label>

                    <select id="periodo" name="periodo">
                        @foreach (\App\Attendance\SistemaPresenca::PERIODOS as $numero => $intervalo)
                            <option value="{{ $numero }}" @selected($periodo === $numero)>
                                {{ \App\Attendance\SistemaPresenca::rotulo($numero) }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="relatorio-presenca-campo">
                    <label for="incluir_em_dia">Situações</label>

                    <select id="incluir_em_dia" name="incluir_em_dia">
                        <option value="0" @selected(! $incluirEmDia)>
                            Somente situações de atenção
                        </option>

                        <option value="1" @selected($incluirEmDia)>
                            Todas, inclusive em dia
                        </option>
                    </select>
                </div>

                @if ($podeConsultarBeneficiarios)
                    <div class="relatorio-presenca-campo">
                        <label for="somente_beneficiarios">
                            Cadastro social
                        </label>

                        <select id="somente_beneficiarios"
                                name="somente_beneficiarios">
                            <option value="0"
                                @selected(! $somenteBeneficiarios)>
                                Todos os alunos
                            </option>

                            <option value="1"
                                @selected($somenteBeneficiarios)>
                                Somente beneficiários informados
                            </option>
                        </select>
                    </div>
                @endif
                <button class="botao" type="submit">
                    Consultar
                </button>
            </form>
        </div>
    </section>

    <section class="folha relatorio-presenca-nominal"
             aria-labelledby="presenca-relatorio-resultado">

        <div class="folha-cabecalho">
            <div>
                <h2 id="presenca-relatorio-resultado">
                    {{ \App\Attendance\SistemaPresenca::rotulo($periodo) }}
                </h2>

                <p>
                    {{ $ano?->year ?? 'Sem ano letivo' }}
                    · {{ $referencia->label() }}
                    · {{ $tituloEscopo }}
                </p>
            </div>
        </div>

        <div class="folha-corpo relatorio-presenca-acoes">
            <p><strong>Total: {{ \App\Support\Plural::de($total, 'registro', 'registros') }}.</strong></p>

            @if ($ano !== null)
                <a class="botao secundario" href="{{ $urlImpressao }}">
                    <x-icon name="impressora" :size="18" />
                    Abrir versão para impressão
                </a>
            @endif
        </div>

        @include('presence.report-data')
    </section>

    <p class="relatorio-presenca-aviso-impressao">
        Para imprimir a relação nominal, utilize a versão para impressão disponibilizada pelo sistema.
    </p>
@endsection
