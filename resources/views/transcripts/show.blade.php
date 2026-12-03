@extends('layouts.municipal')

@section('timbre-proprio', '1')
@section('title', 'Histórico escolar emitido')
@section('body-class', 'pagina-historico-emitido')

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
    $snapshot = $document->transcript_snapshot;
    $header = $snapshot['header'];
    $institution = $snapshot['institution'] ?? null;
    $versionedTemplate = ($snapshot['template_version'] ?? null) === 1 && $institution !== null;
    $printedYears = $snapshot['years'];
    if (isset($snapshot['in_progress_rows'])) {
        $printedYears = collect(array_merge($printedYears, $snapshot['in_progress_rows']))->sortBy('year')->values()->all();
    }
@endphp

@push('head')
    <link rel="stylesheet" href="{{ asset('css/historico-escolar.css') }}?v={{ filemtime(public_path('css/historico-escolar.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo historico-acoes">
        <div><span class="contexto">Documento acadêmico</span><h1>Histórico escolar emitido</h1>
            <p>Esta via usa o conteúdo preservado na data da emissão e não consulta novamente as notas atuais.</p></div>
        <div class="formulario-acoes">
            <a class="botao secundario" href="{{ route('school.students.transcripts.index', $params) }}">Voltar ao histórico</a>
            <button class="botao" type="button" data-action="print-declaration">Imprimir A4</button>
        </div>
    </div>

    @if (session('status'))<div class="status-sucesso historico-acoes" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro historico-acoes" role="alert">{{ $errors->first() }}</div>@endif

    <section class="folha historico-papel{{ $versionedTemplate ? ' historico-modelo-v1' : '' }}" aria-labelledby="titulo-historico-impresso">
        <div class="folha-corpo">
            @if ($versionedTemplate)
                <header class="doc-timbre">
                    @if (! empty($institution['crest_webp']))
                        <img class="doc-timbre-brasao" src="data:image/webp;base64,{{ $institution['crest_webp'] }}" alt="Brasão municipal" width="68" height="68">
                    @endif
                    <div class="doc-timbre-texto">
                        <strong class="doc-timbre-ente">{{ $header['municipality'] }}</strong>
                        <span class="doc-timbre-orgao">{{ $institution['department_name'] }}</span>
                        <span class="doc-timbre-unidade">{{ $header['issuer_school'] }}@if ($header['issuer_inep'])<span class="doc-timbre-inep">INEP {{ $header['issuer_inep'] }}</span>@endif</span>
                        @if ($institution['authorization_act'])<span>Ato de autorização: {{ $institution['authorization_act'] }}</span>@endif
                    </div>
                </header>
            @else
                <x-documento.timbre :municipality="$municipality" :municipality-name="$header['municipality']"
                    :school-name="$header['issuer_school']" :school-inep="$header['issuer_inep']" />
            @endif
            <div class="historico-titulo-doc"><h2 id="titulo-historico-impresso">{{ $snapshot['title'] ?? 'Histórico escolar - Ensino Fundamental' }}</h2>
                <p>Emissão: {{ $document->issued_at->format('d/m/Y') }}@if ($document->transcript_version !== null || $document->successor) · Versão {{ $document->versionNumber() }}@endif</p></div>
            @if ($document->revoked_at)
                <p class="historico-revogado" role="alert">DOCUMENTO REVOGADO - SEM VALIDADE</p>
            @elseif ($document->successor)
                <p class="historico-revogado" role="alert">DOCUMENTO SUBSTITUÍDO - SEM VALIDADE COMO VIA VIGENTE. Substituído pela versão {{ $document->successor->versionNumber() }}.
                    <a class="historico-acoes" href="{{ route('school.students.transcripts.show', [...$params, 'documento' => $document->successor->id]) }}">Consultar versão substituta</a></p>
            @endif
            @if ($document->predecessor)
                <div class="historico-retificacao">
                    <p>Retificação da versão {{ $document->predecessor->versionNumber() }}. <a class="historico-acoes" href="{{ route('school.students.transcripts.show', [...$params, 'documento' => $document->predecessor->id]) }}">Consultar via anterior</a></p>
                    <p class="historico-acoes">Motivo da retificação: {{ $document->transcript_revision_reason }}</p>
                </div>
            @endif

            <dl class="historico-identificacao">
                <div><dt>Aluno</dt><dd>{{ $header['student'] }}</dd></div>
                <div><dt>Nascimento</dt><dd>{{ $header['birth_date'] ?: 'Não informado' }}</dd></div>
                <div><dt>Naturalidade</dt><dd>{{ $header['birthplace'] ?: 'Não informada' }}{{ $header['birth_state'] ? '/'.$header['birth_state'] : '' }}</dd></div>
                <div><dt>RA</dt><dd>{{ $header['ra'] ?: 'Não informado' }}</dd></div>
                @if ($header['student_inep'])<div><dt>INEP do aluno</dt><dd>{{ $header['student_inep'] }}</dd></div>@endif
            </dl>

            <div class="rolagem historico-rolagem historico-impressao">
                <table class="tabela historico-tabela">
                    <thead><tr>
                        <th scope="col">Ano</th>
                        <th scope="col">Etapa e escola</th>
                        <th scope="col">Município/UF</th>
                        <th scope="col">Notas ou conceitos finais</th>
                        <th scope="col">Frequência</th>
                        <th scope="col">Resultado</th>
                    </tr></thead>
                    <tbody>
                        @foreach ($printedYears as $year)
                            <tr>
                                <th scope="row" class="historico-numero">{{ $year['year'] }}</th>
                                <td>@include('transcripts.segments', ['year' => $year])</td>
                                <td>{{ $year['city'] }}{{ $year['state'] ? '/'.$year['state'] : '' }}</td>
                                <td>
                                    @include('transcripts.segment-grades', ['year' => $year])
                                </td>
                                <td class="{{ isset($year['frequency_source']) ? 'historico-frequencia' : 'historico-numero' }}">@include('transcripts.frequency', ['year' => $year])</td>
                                <td>{{ $year['result'] === 'acompanhado' ? 'Aprovado com acompanhamento' : ucfirst($year['result'] ?? ($year['situation'] ?? 'Não informado')) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($snapshot['in_progress'] !== [] && ! isset($snapshot['in_progress_rows']))
                <p><strong>Ano em curso:</strong> {{ implode(', ', $snapshot['in_progress']) }}. Não compõe o resultado final acima.</p>
            @endif
            @if ($snapshot['observations'] !== '')
                <div class="historico-observacoes"><strong>Observações:</strong><p>{{ $snapshot['observations'] }}</p></div>
            @endif
            <div class="historico-assinaturas">
                @if ($versionedTemplate)
                    @foreach ($institution['signatories'] as $signatory)
                        <div>@if ($signatory['name'])<strong>{{ $signatory['name'] }}</strong>@endif<span>{{ $signatory['title'] }}</span></div>
                    @endforeach
                @else
                    <div><span>Direção escolar</span></div>
                    <div><span>Secretaria escolar</span></div>
                @endif
            </div>
            <footer class="historico-verificacao">
                <div>
                    <strong>Autenticidade do documento</strong>
                    <p>Código: <span class="historico-numero">{{ $document->verification_code }}</span></p>
                    <p>Emissão: {{ $document->issued_at->format('d/m/Y H:i') }}</p>
                    <p>{{ $verificationUrl }}</p>
                    <p>Impressão digital do conteúdo (SHA-256):
                        <span class="historico-digest">{{ $document->transcript_sha256 }}</span></p>
                    @if ($versionedTemplate)<p>O hash confere o conteúdo, não é assinatura digital.</p>@endif
                </div>
                <div class="historico-qr">{!! $qrSvg !!}</div>
            </footer>
            @if ($versionedTemplate)
                @if ($institution['school_address'] || $institution['department_address'] || $institution['contacts'])
                    <footer class="doc-rodape">
                        @if ($institution['school_address'])<p>{{ $header['issuer_school'] }}: {{ $institution['school_address'] }}</p>@endif
                        @if ($institution['department_address'])<p>{{ $institution['department_name'] }}: {{ $institution['department_address'] }}</p>@endif
                        @if ($institution['contacts'])<p class="doc-rodape-contatos">@foreach ($institution['contacts'] as $contact)<span>{{ $contact }}</span>@endforeach</p>@endif
                    </footer>
                @endif
            @else
                <x-documento.rodape :municipality="$municipality" :school="$school" />
            @endif
        </div>
    </section>

    @if ($canRectify)
        <section class="folha historico-acoes historico-revogacao" aria-labelledby="titulo-retificar-historico">
            <div class="folha-cabecalho"><div><h2 id="titulo-retificar-historico">Retificar via emitida</h2>
                <p>Após conferir e corrigir as fontes, emita uma nova versão. A anterior permanece consultável como substituída.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('school.students.transcripts.rectify', [...$params, 'documento' => $document->id]) }}" class="historico-retificar-form">
                    @csrf
                    <input type="hidden" name="operation_id" value="{{ old('operation_id', (string) \Illuminate\Support\Str::uuid()) }}">
                    <label class="rotulo" for="motivo-retificacao">Motivo obrigatório da retificação
                        <textarea class="entrada" id="motivo-retificacao" name="reason" rows="2" minlength="10" maxlength="500" required>{{ old('reason') }}</textarea>
                    </label>
                    <label class="rotulo" for="observacoes-retificacao">Observações da nova via (opcional)
                        <textarea class="entrada" id="observacoes-retificacao" name="observations" rows="3" maxlength="2000">{{ old('observations', $snapshot['observations']) }}</textarea>
                    </label>
                    <button type="submit" class="botao">Emitir retificação (2FA recente)</button>
                </form>
            </div>
        </section>
    @endif

    @if ($canRevoke && ! $document->revoked_at)
        <section class="folha historico-acoes historico-revogacao" aria-labelledby="titulo-revogar-historico">
            <div class="folha-cabecalho"><div><h2 id="titulo-revogar-historico">Revogar via emitida</h2>
                <p>Revogação invalida a via definitivamente. Para corrigir dados, use a retificação quando disponível.</p></div></div>
            <div class="folha-corpo">
                <form method="POST" action="{{ route('school.students.transcripts.revoke', [...$params, 'documento' => $document->id]) }}">
                    @csrf
                    <label class="rotulo" for="motivo-revogacao-historico">Motivo da revogação
                        <textarea class="entrada" id="motivo-revogacao-historico" name="reason" rows="2" minlength="10" maxlength="500" required></textarea>
                    </label>
                    <button type="submit" class="botao secundario">Revogar histórico</button>
                </form>
            </div>
        </section>
    @endif

    <script src="{{ asset('js/declaracao-imprimir.js') }}" defer></script>
@endsection
