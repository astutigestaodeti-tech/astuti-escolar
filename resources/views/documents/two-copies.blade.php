@php
    // E06: duas vias na mesma folha A4. A da escola fica em cima, com o timbre,
    // os furos da pasta e a setinha na margem de cima; a do responsável embaixo.
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
    $label = \App\Models\Tenant\IssuedDocument::DECLARATIONS[$document->kind];
    $snapshot = $document->declaration_snapshot;
    $paperSchool = new \App\Models\Tenant\School($snapshot['school']);
    $paperProfile = new \App\Models\Tenant\InstitutionProfile($snapshot['institution']);
    $data = fn (?string $valor) => $valor ? \Illuminate\Support\Carbon::parse($valor)->format('d/m/Y') : 'não informada';
    $emissao = $document->issued_at->locale('pt_BR')->isoFormat('D [de] MMMM [de] YYYY');
    $vias = ['escola' => 'Via da escola', 'responsavel' => 'Via do responsável'];
    $turma = collect(['etapa' => $document->snapshot_stage, 'turma' => $document->snapshot_class_name, 'turno' => $document->snapshot_shift])
        ->filter()->map(fn ($valor, $rotulo) => ', '.$rotulo.' '.$valor)->implode('');
@endphp
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ $label }} | Astuti Gestão Escolar</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/astuti.css') }}?v={{ filemtime(public_path('css/astuti.css')) }}">
    @include('components.documento.estilos-avulso')
    <link rel="stylesheet" href="{{ asset('css/documento-duas-vias.css') }}?v={{ filemtime(public_path('css/documento-duas-vias.css')) }}">
    <script defer src="{{ asset('js/documento-imprimir.js') }}?v={{ filemtime(public_path('js/documento-imprimir.js')) }}"></script>
    <script src="{{ asset('js/manter-posicao.js') }}?v={{ filemtime(public_path('js/manter-posicao.js')) }}" defer></script>
</head>
<body class="documento-avulso documento-duas-vias">
    <nav class="documento-acoes so-tela" aria-label="Ações do documento">
        <a class="botao secundario" href="{{ route('school.students.declarations.create', [...$params, 'tipo' => $document->kind]) }}">Voltar</a>
        <button type="button" class="botao" data-action="print-document">Imprimir / salvar PDF A4</button>
    </nav>
    @if (session('status'))<div class="status-sucesso so-tela duas-vias-aviso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro so-tela duas-vias-aviso" role="alert">{{ $errors->first() }}</div>@endif

    <main class="duas-vias-folha" aria-label="{{ $label }} em duas vias">
        @foreach ($vias as $via => $nomeVia)
            <section class="duas-vias-via duas-vias-{{ $via }}" aria-label="{{ $nomeVia }}">
                @if ($via === 'escola')
                    <span class="duas-vias-furos" aria-hidden="true"></span>
                    <x-documento.timbre :municipality="$municipality" :municipality-name="$document->snapshot_municipality_name"
                        :school-name="$document->snapshot_school_name" :school-inep="$paperSchool->inep_code" :perfil="$paperProfile" />
                @else
                    <p class="duas-vias-cabecalho-curto">{{ $document->snapshot_municipality_name }} · {{ $document->snapshot_school_name }}</p>
                @endif
                <div class="duas-vias-titulo"><h1>{{ $label }}</h1><span>{{ $nomeVia }}</span></div>
                @if ($document->revoked_at)<p class="declaracao-revogada" role="alert">DOCUMENTO REVOGADO - sem validade</p>@endif

                @if ($document->kind === 'enrollment_receipt')
                    <p class="duas-vias-texto">Comprovamos que <strong>{{ $document->snapshot_student_name }}</strong>, nascido(a) em {{ $data($snapshot['birth_date'] ?? null) }}@if ($snapshot['ra'] ?? null), RA {{ $snapshot['ra'] }}@endif, está matriculado(a) nesta unidade escolar no ano letivo de <strong>{{ $document->snapshot_school_year }}</strong>{{ $turma }}, com matrícula desde {{ $data($snapshot['started_on'] ?? null) }}.</p>
                    <p class="duas-vias-data">{{ $emissao }}.</p>
                    <div class="duas-vias-assinaturas">
                        <span>Secretaria escolar</span>
                        @if ($via === 'escola')<span>Responsável: recebi a via do responsável</span>@endif
                    </div>
                @else
                    <p class="duas-vias-texto">Eu, {{ ($snapshot['guardian'] ?? null) ?: '_______________________________________________' }}, responsável legal pelo(a) estudante <strong>{{ $document->snapshot_student_name }}</strong>, matriculado(a) nesta unidade no ano letivo de {{ $document->snapshot_school_year }}{{ $document->snapshot_class_name ? ', turma '.$document->snapshot_class_name : '' }}, declaro que:</p>
                    <p class="duas-vias-escolha"><span>(&nbsp;&nbsp;&nbsp;) AUTORIZO</span><span>(&nbsp;&nbsp;&nbsp;) NÃO AUTORIZO</span></p>
                    <p class="duas-vias-texto">o uso da imagem e da voz do(a) estudante em fotos e vídeos de atividades pedagógicas, eventos e comunicados da escola e da Secretaria de Educação, sem fins comerciais. O uso observa o Estatuto da Criança e do Adolescente (Lei nº 8.069/1990, art. 17) e a Lei Geral de Proteção de Dados Pessoais (Lei nº 13.709/2018, art. 14). Vale para o ano letivo de {{ $document->snapshot_school_year }} e pode ser revogada a qualquer momento, por escrito, na secretaria da escola.</p>
                    <p class="duas-vias-data">Local e data: ________________________, ____ de ______________ de ______.</p>
                    <div class="duas-vias-assinaturas">
                        <span>Responsável legal</span>
                        @if ($via === 'escola')<span>Secretaria escolar: recebi o termo</span>@endif
                    </div>
                @endif

                <footer class="duas-vias-verificacao">
                    <div>
                        <strong>Autenticidade</strong>
                        <span>Código: <span class="numero">{{ $document->verification_code }}</span> · Emissão: {{ $document->issued_at->format('d/m/Y H:i') }}</span>
                        <span class="declaracao-url">{{ $verificationUrl }}</span>
                    </div>
                    <div class="duas-vias-qr">{!! $qrSvg !!}</div>
                </footer>
            </section>
        @endforeach
    </main>

    @unless ($document->revoked_at)
        <div class="documento-controles so-tela">
            <x-retomada-formulario />
            <section class="folha declaracao-revogacao declaracao-acoes" aria-labelledby="titulo-revogacao">
                <div class="folha-cabecalho"><div><h2 id="titulo-revogacao">Revogar {{ mb_strtolower($label) }}</h2><p>O papel continuará verificável, porém marcado como revogado.</p></div></div>
                <div class="folha-corpo">
                    <form method="POST" action="{{ route('school.students.declarations.revoke', [...$params, 'documento' => $document->id]) }}">
                        @csrf
                        <label class="rotulo" for="motivo">Motivo da revogação (mínimo 10 caracteres) *</label>
                        <textarea class="entrada" id="motivo" name="motivo" rows="2" minlength="10" maxlength="500" required>{{ old('motivo') }}</textarea>
                        <p class="texto-suave">A revogação exige confirmação recente do segundo fator. O motivo não aparece na página pública nem na auditoria em claro.</p>
                        <div class="formulario-acoes"><button class="botao secundario" type="submit">Revogar documento</button></div>
                    </form>
                </div>
            </section>
        </div>
    @endunless
</body>
</html>
