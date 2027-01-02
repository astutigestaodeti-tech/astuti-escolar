@extends('layouts.municipal')

@section('title', 'Histórico escolar do Ensino Fundamental e EJA')
@section('body-class', 'pagina-historico-escolar')

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp

@push('head')
    <link rel="stylesheet" href="{{ asset('css/historico-escolar.css') }}?v={{ filemtime(public_path('css/historico-escolar.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('school.students.show', $params) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Histórico escolar</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Ensino Fundamental e EJA</span>
            <h1>Histórico escolar</h1>
            <p>{{ $student->full_name }}. Os anos encerrados na rede aparecem automaticamente. Digite somente os anos anteriores.</p>
        </div>
        <a class="botao secundario" href="{{ route('school.students.show', $params) }}">Voltar à ficha</a>
    </div>

    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())
        <div class="erro" role="alert">
            <strong>Verifique os campos do histórico.</strong>
            <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <section class="folha" aria-labelledby="titulo-preview-historico">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-preview-historico">Prévia dos anos escolares</h2>
                <p>Um registro por ano, em ordem cronológica. A rede tem prioridade sobre registros digitados.</p>
            </div>
        </div>
        <div class="folha-corpo">
            @forelse ($data['warnings'] as $pendingYear => $warnings)
                @foreach ($warnings as $warning)
                    <p class="historico-alerta" role="note"><strong>{{ $pendingYear }}:</strong> {{ $warning }}</p>
                @endforeach
            @empty
                <p class="texto-ajuda">Nenhuma pendência de percurso encontrada.</p>
            @endforelse
            @if ($data['inProgress'] !== [])
                <p class="texto-ajuda"><strong>Ano em curso:</strong> {{ implode(', ', $data['inProgress']) }}.
                    Turmas ainda abertas não entram nas médias ou resultados finais do histórico.</p>
            @endif
        </div>
        <div class="rolagem historico-rolagem">
            <table class="tabela historico-tabela">
                <thead><tr>
                    <th scope="col">Ano</th>
                    <th scope="col">Etapa e unidade escolar</th>
                    <th scope="col">Município e UF</th>
                    <th scope="col">Médias ou conceitos</th>
                    <th scope="col">Frequência</th>
                    <th scope="col">Resultado</th>
                    <th scope="col">Origem</th>
                </tr></thead>
                <tbody>
                    @forelse ($data['previewYears'] as $year)
                        <tr>
                            <th scope="row" class="historico-numero">{{ $year['year'] }}</th>
                            <td>@include('transcripts.segments', ['year' => $year])</td>
                            <td>{{ $year['city'] }}{{ $year['state'] ? '/'.$year['state'] : '' }}</td>
                            <td>
                                @include('transcripts.segment-grades', ['year' => $year])
                            </td>
                            <td class="{{ isset($year['frequency_source']) ? 'historico-frequencia' : 'historico-numero' }}">@include('transcripts.frequency', ['year' => $year])
                                @isset($year['component_frequency'])<details><summary>Frequência complementar por componente</summary>@include('academics.partials.component-frequency', ['frequency' => $year['component_frequency']])</details>@endisset
                            </td>
                            <td>{{ $year['result'] === 'acompanhado' ? 'Aprovado com acompanhamento' : ucfirst($year['result'] ?? $year['situation']) }}@if ($year['result'] !== null && $year['situation'] === 'Pendente')<small>Conferência pendente</small>@endif</td>
                            <td>{{ $year['source'] === 'rede' ? 'Sistema' : 'Anterior' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7">Nenhum ano fechado ou anterior cadastrado.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($canPrepare || $data['previous']->isNotEmpty() || $data['archivedPrevious']->isNotEmpty())
        <section class="folha historico-secao" aria-labelledby="titulo-anos-anteriores">
            <div class="folha-cabecalho">
                <div><h2 id="titulo-anos-anteriores">Histórico: anos anteriores</h2>
                    <p>Cadastre uma única vez os anos estudados fora desta rede. Notas e conceitos são opcionais.</p>
                </div>
            </div>
            @if ($canPrepare)
                <div class="folha-corpo">
                    @include('transcripts.previous-form', ['record' => null, 'suffix' => 'novo'])
                </div>
            @endif
            @if ($data['previous']->isNotEmpty())
                <div class="folha-corpo">
                    <h3>Anos anteriores cadastrados</h3>
                    @foreach ($data['previous'] as $record)
                        <details class="historico-registro">
                            <summary>{{ $record->school_year }} - {{ $record->school_stage }} - {{ $record->school_name }}</summary>
                            @include('transcripts.previous-revisions', ['record' => $record])
                            @if ($canPrepare)
                            @include('transcripts.previous-form', ['suffix' => $record->id])
                            <form action="{{ route('school.students.transcripts.previous.archive', [...$params, 'registro' => $record->id]) }}"
                                  method="POST" class="historico-arquivar">
                                @csrf
                                <input type="hidden" name="expected_revision" value="{{ $record->revision_number }}">
                                <label class="rotulo" for="arquivar-{{ $record->id }}">Motivo obrigatório para excluir o ano anterior
                                    <textarea class="entrada" id="arquivar-{{ $record->id }}" name="reason" rows="2" minlength="10" maxlength="500" required></textarea>
                                </label>
                                <button type="submit" class="botao secundario">Excluir registro com justificativa</button>
                            </form>
                            @endif
                            @if ($canIssue && $record->confirmed_at === null)
                                <form action="{{ route('school.students.transcripts.previous.confirm', [...$params, 'registro' => $record->id]) }}" method="POST" class="historico-arquivar">
                                    @csrf
                                    <input type="hidden" name="expected_revision" value="{{ $record->revision_number }}">
                                    <label><input type="checkbox" name="confirmation" value="1" required> Confirmo expressamente os dados deste ano {{ $record->source_type === null ? 'sem documento de origem conferido' : 'e a referência do documento de origem' }}.</label>
                                    <label class="rotulo" for="conferir-{{ $record->id }}">Justificativa da conferência
                                        <textarea class="entrada" name="reason" id="conferir-{{ $record->id }}" rows="2" minlength="10" maxlength="500" required></textarea>
                                    </label>
                                    <button type="submit" class="botao secundario">Confirmar pela direção (2FA recente)</button>
                                </form>
                            @endif
                        </details>
                    @endforeach
                </div>
            @endif
            @if ($data['archivedPrevious']->isNotEmpty())
                <div class="folha-corpo">
                    <h3>Anos anteriores arquivados</h3>
                    @foreach ($data['archivedPrevious'] as $record)
                        <details class="historico-registro">
                            <summary>{{ $record->school_year }} - Registro arquivado</summary>
                            @include('transcripts.previous-revisions', ['record' => $record])
                        </details>
                    @endforeach
                </div>
            @endif
        </section>

    @endif

    @if ($canIssue)
        <section class="folha historico-secao" aria-labelledby="titulo-emitir-historico">
            <div class="folha-cabecalho">
                <div><h2 id="titulo-emitir-historico">Emitir histórico verificável</h2>
                    <p>Um clique gera documento com código único, QR e uma cópia imutável do conteúdo.</p>
                </div>
            </div>
            <div class="folha-corpo">
                @if ($data['warnings'] !== [])
                    <p class="historico-alerta">Resolva as pendências do percurso antes de emitir o histórico definitivo.</p>
                @elseif ($data['years'] === [])
                    <p>Cadastre os anos anteriores ou conclua o fechamento de uma turma antes de emitir.</p>
                @else
                    <form method="POST" action="{{ route('school.students.transcripts.issue', $params) }}">
                        @csrf
                        <input type="hidden" name="operation_id" value="{{ old('operation_id', (string) \Illuminate\Support\Str::uuid()) }}">
                        @include('transcripts.issue-options', ['suffix' => 'nova'])
                        <label class="rotulo" for="observacoes-historico">Observações adicionais (opcional)
                            <textarea class="entrada" id="observacoes-historico" name="observations" rows="3" maxlength="2000">{{ old('observations') }}</textarea>
                        </label>
                        <p class="texto-ajuda">A emissão pela direção exige segundo fator recente. Correções posteriores não modificam as vias já emitidas.</p>
                        <button type="submit" class="botao">Emitir histórico escolar</button>
                    </form>
                @endif
            </div>
        </section>
    @else
        <div class="nota historico-secao" role="note"><x-icon name="info" />
            <p>A gestão municipal consulta o histórico. A secretaria da última escola prepara os registros; somente a direção da escola da última matrícula pode emitir. Outras escolas consultam somente seus próprios segmentos.</p>
        </div>
    @endif

    <section class="folha historico-secao" aria-labelledby="titulo-historicos-emitidos">
        <div class="folha-cabecalho"><div><h2 id="titulo-historicos-emitidos">Históricos emitidos</h2>
            <p>Vias anteriores preservadas, incluindo documentos substituídos e revogados.</p></div></div>
        <div class="folha-corpo">
            @forelse ($documents as $document)
                <div class="historico-documento">
                    <div><strong>Histórico de {{ $document->issued_at->format('d/m/Y H:i') }}</strong>
                        <small>Versão {{ $document->versionNumber() }} · {{ $document->transcriptStatus() }}</small>
                        @if ($document->transcriptStatus() === 'Válido' && $attendanceReview->contains($document->id))<small role="note">A revisar: frequência diária corrigida. A via permanece preservada; confira o percurso antes de retificar.</small>@endif
                        @if ($document->transcriptStatus() === 'Válido' && $allocationReview->contains($document->id))<small role="note">A revisar: alocação de turma alterada. Confira antes de emitir nova via.</small>@endif</div>
                    <a class="botao secundario" href="{{ route('school.students.transcripts.show', [...$params, 'documento' => $document->id]) }}">Visualizar via emitida</a>
                </div>
            @empty
                <p>Nenhum histórico escolar emitido nesta unidade.</p>
            @endforelse
        </div>
    </section>
@endsection
