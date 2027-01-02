@extends('layouts.municipal')

@section('title', 'Ficha de '.$student->full_name)

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ $studentListUrl }}">Alunos</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Ficha do aluno</span>
@endsection

@push('head')
    <link rel="stylesheet" href="{{ asset('css/navegacao-registros.css') }}?v={{ filemtime(public_path('css/navegacao-registros.css')) }}">
@endpush

@section('content')
    <div class="folha-titulo registro-titulo">
        <div class="registro-titulo-cabecalho">
            <div class="registro-titulo-texto">
                <span class="contexto">Consulta individual</span>
                <h1>Ficha do aluno</h1>
                <p>Informações de consulta da unidade {{ $school->name }}.</p>
            </div>
            <div class="registro-nav-acoes" role="group" aria-label="Ações do cadastro">
                <span class="etiqueta ok">Vínculo ativo</span>
                @if ($canManage)
                    <a class="registro-nav-botao registro-nav-verde" href="{{ route('school.students.create', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}"><x-icon name="adicionar" :size="16" /> Novo aluno</a>
                    <a class="registro-nav-botao registro-nav-ambar" href="{{ route('school.students.edit', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}"><x-icon name="ficha" :size="16" /> Editar dados</a>
                    <a class="registro-nav-botao registro-nav-roxo" href="{{ route('school.students.print.configure', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}"><x-icon name="imprimir" :size="16" /> Imprimir ficha</a>
                @endif
                <a class="registro-nav-botao registro-nav-neutro" href="{{ $studentListUrl }}" aria-label="Voltar à lista" title="Voltar à lista"><x-icon name="lista" :size="16" /> Lista</a>
            </div>
        </div>
        <x-record-navigation :links="$studentNavigationLinks" :position="$navigation['position']" :total="$navigation['total']" :selection-label="$studentSelectionLabel" :search-url="$studentSearchUrl" :search-value="$studentSearchValue" :search-filters="$studentSearchFilters" search-placeholder="Nome do aluno, responsável, RA ou CPF" suggestions />
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status"><x-icon name="info" :size="18" /> {{ session('status') }}</div>
    @endif
    @if ($errors->has('foto'))
        <div class="status-erro" role="alert"><x-icon name="info" :size="18" /> {{ $errors->first('foto') }}</div>
    @endif

    <div class="ficha-escola">
        @php
            $logradouro = trim(implode(', ', array_filter([$student->address_street, $student->address_number], fn ($value) => $value !== null && $value !== '')));
            $zona = ['urban' => 'Urbana', 'rural' => 'Rural'][$student->residence_zone ?? ''] ?? null;
            $temEndereco = $logradouro !== '' || $student->address_complement || $student->address_district || $student->address_city || $student->address_state || $student->postal_code || $zona;
            $editarEndereco = route('school.students.edit', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]).'#endereco';
        @endphp
        {{-- Duas colunas de verdade: cadastro à esquerda, histórico e documentos à direita. --}}
        <div class="ficha-principal">
        <section class="folha" aria-labelledby="titulo-dados-aluno">
            <div class="folha-cabecalho ficha-cabecalho-foto">
                <x-foto-identificacao tipo="aluno" :id="$student->id" :escola="$school->id" :municipio="$municipality->slug" :nome="$student->full_name"
                    :tem-foto="$student->photo_path !== null" :pode-alterar="$canManage" tamanho="grande"
                    :aviso="$student->photoIsOld() ? 'Foto de '.$student->photo_updated_at->format('m/Y').': vale atualizar' : null" />
                <div><h2 id="titulo-dados-aluno">Dados do aluno</h2><p>Informações disponíveis no cadastro municipal.</p></div>
            </div>
            <div class="ficha-grupos">
                <div class="ficha-grupo" aria-labelledby="titulo-identificacao">
                    <h3 id="titulo-identificacao">Identificação</h3>
                    <dl>
                        <div><dt>Nome completo</dt><dd>{{ $student->full_name }}</dd></div>
                        <div><dt>RA</dt><dd class="numero">{{ $student->ra ?? 'Não informado' }}</dd></div>
                        @php
                            // Uma idade só: a de hoje. A da data de corte (31/03 do ano letivo),
                            // que define etapa e série, aparece apenas quando é diferente.
                            $idadeHoje = $student->birth_date ? $student->ageOn(now()) : null;
                            $anoLetivoAtual = $enrollments->firstWhere('status', 'active')?->schoolYear?->year;
                            $idadeCorte = $anoLetivoAtual ? $student->ageOn(\Illuminate\Support\Carbon::create((int) $anoLetivoAtual, 3, 31)) : null;
                        @endphp
                        <div><dt>Data de nascimento</dt><dd class="numero">
                            @if ($student->birth_date)
                                {{ $student->birth_date->format('d/m/Y') }}
                                @if ($idadeHoje !== null)
                                    <small class="ficha-idade">{{ $idadeHoje }} {{ $idadeHoje === 1 ? 'ano' : 'anos' }}@if ($idadeCorte !== null && $idadeCorte !== $idadeHoje); <abbr title="Idade em 31/03/{{ $anoLetivoAtual }}, que define a etapa e a série do ano letivo">{{ $idadeCorte }} na data de corte</abbr>@endif</small>
                                @endif
                            @else
                                Não informada
                            @endif
                        </dd></div>
                        @if ($student->social_name)
                            <div><dt>Nome social</dt><dd>{{ $student->social_name }}</dd></div>
                        @endif
                        <div><dt>Sexo</dt><dd>{{ \App\Http\Controllers\StudentRecordController::SEX_LABELS[$student->sex ?? ''] ?? 'Não informado' }}</dd></div>
                        <div><dt>Cor/raça</dt><dd>{{ \App\Http\Controllers\StudentRecordController::RACE_LABELS[$student->race_color ?? ''] ?? 'Não informada' }}</dd></div>
                        <div><dt>Nacionalidade</dt><dd>{{ \App\Http\Controllers\StudentRecordController::NATIONALITY_LABELS[$student->nationality ?? ''] ?? 'Não informada' }}</dd></div>
                        <div><dt>Naturalidade</dt><dd>{{ trim(implode('/', array_filter([$student->birthplace_city, $student->birthplace_state]))) ?: 'Não informada' }}</dd></div>
                        <div><dt>CPF</dt><dd class="numero">{{ $student->cpf ?? 'Não informado' }}</dd></div>
                        @php
                            $rgFormatado = \App\Validation\IdentityDocuments::formatRg($student->rg_number);
                            $rgOrgao = trim(($student->rg_issuer ?? '').'/'.($student->rg_state ?? ''), '/');
                        @endphp
                        <div><dt>RG</dt><dd class="numero">
                            @if ($rgFormatado)
                                {{ $rgFormatado }} {{ $rgOrgao }}
                                @if ($student->rg_issued_at)
                                    <small class="ficha-idade">expedido em {{ $student->rg_issued_at->format('d/m/Y') }}</small>
                                @endif
                            @else
                                Não informado
                            @endif
                        </dd></div>
                        <div><dt>Certidão de nascimento</dt><dd class="numero">{{ \App\Validation\IdentityDocuments::formatBirthCertificate($student->birth_certificate) ?? 'Não informada' }}</dd></div>
                        <div><dt>Escola</dt><dd>{{ $school->name }}</dd></div>
                    </dl>
                </div>
                <div class="ficha-grupo" aria-labelledby="titulo-endereco-aluno">
                    <h3 id="titulo-endereco-aluno">Endereço</h3>
                    @if ($temEndereco)
                        <dl>
                            <div><dt>Logradouro e número</dt><dd>{{ $logradouro !== '' ? $logradouro : 'Não informado' }}</dd></div>
                            <div><dt>Complemento</dt><dd>{{ $student->address_complement ?? 'Não informado' }}</dd></div>
                            <div><dt>Bairro</dt><dd>{{ $student->address_district ?? 'Não informado' }}</dd></div>
                            <div><dt>Cidade</dt><dd>{{ $student->address_city ?? 'Não informado' }}</dd></div>
                            <div><dt>Estado</dt><dd>{{ $student->address_state ?? 'Não informado' }}</dd></div>
                            <div><dt>CEP</dt><dd class="numero">{{ $student->postal_code ?? 'Não informado' }}</dd></div>
                            <div><dt>Zona</dt><dd>{{ $zona ?? 'Não informada' }}</dd></div>
                            <div><dt>Distância até a escola em linha reta</dt><dd>
                                @if ($distanciaEscola !== null)
                                    {{ \App\Geo\Distance::label($distanciaEscola) }}
                                @elseif ($student->latitude === null)
                                    Casa não marcada no mapa
                                @else
                                    Escola não marcada no mapa
                                @endif
                                @if ($canManage)
                                    <small class="ficha-idade"><a href="{{ route('school.students.geo.edit', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">{{ $student->latitude === null ? 'Marcar no mapa' : 'Ajustar no mapa' }}</a></small>
                                @endif
                            </dd></div>
                            @if ($distanciaEscola !== null && config('geo.router_url'))
                                <div><dt>Distância até a escola pelo mapa</dt><dd>
                                    @if ($distanciaRuas !== null)
                                        {{ \App\Geo\Distance::label($distanciaRuas) }} <small class="ficha-idade">a pé, pelas ruas</small>
                                    @else
                                        <small class="ficha-idade">Não foi possível calcular agora. Tente mais tarde.</small>
                                    @endif
                                </dd></div>
                            @endif
                        </dl>
                        @if ($avisoTransporte)
                            <p class="geo-aviso" role="note">{{ $avisoTransporte }}</p>
                        @endif
                    @else
                        <p class="ficha-vazio">Endereço ainda não informado.
                            @if ($canManage)
                                <a href="{{ $editarEndereco }}">Informar endereço</a>
                            @endif
                        </p>
                    @endif
                </div>
            </div>
        </section>

        @include('guardians.panel')
        @include('census.student-panel')

        @include('students.social-benefits.panel')
        @include('health.panel')
        @include('special-education.panel')
        @include('multiprofessional.student-panel')
        @include('pickups.panel')
        </div>

        <aside class="ficha-lateral" aria-label="Histórico e documentos do aluno">
        @php
            $gradeAccess = app(\App\Academics\GradeAccess::class);
            $lessonAccess = app(\App\Academics\LessonAccess::class);
            $reportEnrollments = $gradeAccess->reportEnrollments($enrollments, $school)
                ->filter(fn ($item) => $lessonAccess->canViewReport(auth()->user(), $municipality, $school, $item));
        @endphp
        @if (app(\App\Attendance\AbsenceJustificationAccess::class)->view(auth()->user(), $municipality, $school))
            <section class="folha cartao">
                <div class="folha-corpo"><h2>Justificativas de falta</h2>
                    <p>Protocolos de recebimento e conferência.</p>
                    <a class="botao secundario" href="{{ route('school.students.justifications.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">Consultar justificativas</a>
                </div>
            </section>
        @endif
        @if ($reportEnrollments->isNotEmpty())
            <section class="folha cartao" aria-labelledby="titulo-boletim-aluno">
                <span class="acao-icone"><x-icon name="turmas" /></span>
                <h2 id="titulo-boletim-aluno">Boletim escolar</h2>
                <p>Notas por período e frequência anual. Boletim parcial para consulta e impressão.</p>
                <a class="botao secundario" href="{{ route('school.students.report-card.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">Abrir boletim</a>
                @foreach ($reportEnrollments as $entry)
                    @if ($lessonAccess->canViewOpinions(auth()->user(), $municipality, $school, $entry->schoolClass))
                        <div class="vinculo-datas so-tela"><a href="{{ route('school.classes.opinions.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $entry->school_class_id]) }}#matricula-{{ $entry->id }}">Pareceres por turma - {{ $entry->schoolClass->name }}</a></div>
                    @endif
                @endforeach
            </section>
        @endif
        @if ($canManage && $enrollments->contains(fn ($e) => $e->schoolClass && str_contains(\Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii($e->schoolClass->stage)), 'fundamental')))
            <section class="folha cartao" aria-labelledby="titulo-historico-escolar">
                <div class="folha-corpo">
                    <span class="acao-icone"><x-icon name="turmas" /></span>
                    <h2 id="titulo-historico-escolar">Histórico escolar</h2>
                    <p>Anos fechados da rede e anos anteriores. Emissão A4 com código verificável.</p>
                    <a class="botao secundario" href="{{ route('school.students.transcripts.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">Consultar histórico escolar</a>
                </div>
            </section>
        @endif
        @can('receiveArchive', [$school, $municipality])
            <section class="folha cartao" aria-labelledby="titulo-acervo-recebimento">
                <div class="folha-corpo">
                    <h2 id="titulo-acervo-recebimento">Acervo digital</h2>
                    <p>Recebimento de histórico de escola anterior, sem substituir o original físico.</p>
                    <div class="acoes-linha">
                        @can('viewArchive', [$school, $municipality])
                            <a class="botao secundario" href="{{ route('school.students.archive.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">Consultar documentos do acervo</a>
                        @endcan
                        <a class="botao secundario" href="{{ route('school.students.archive.create', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">Receber histórico anterior</a>
                    </div>
                </div>
            </section>
        @endcan
        <section class="folha cartao ficha-historico" aria-labelledby="titulo-vinculos">
            <span class="acao-icone"><x-icon name="turmas" /></span>
            <h2 id="titulo-vinculos">Histórico de matrículas nesta escola</h2>
            <p>Anos letivos, situações e datas registradas nesta unidade.</p>
            <ul class="documentos vinculos-aluno">
                @foreach ($enrollments as $enrollment)
                    @php
                        $situacao = match ($enrollment->status) {
                            'active' => 'Ativo',
                            'completed' => 'Concluído',
                            'cancelled' => 'Cancelado',
                            'transferred' => 'Transferido',
                            'left_network' => 'Transferido para fora da rede',
                            'abandoned' => 'Abandono',
                            'deceased' => 'Falecimento',
                            'corrected_death' => 'Encerramento administrativo (óbito corrigido)',
                            default => 'Outro',
                        };
                    @endphp
                    <li id="matricula-{{ $enrollment->id }}">
                        <span class="etiqueta neutra numero">Ano letivo {{ $enrollment->schoolYear?->year ?? 'Não informado' }}</span>
                        <span class="etiqueta {{ $enrollment->status === 'active' ? 'ok' : 'neutra' }}">{{ $situacao }}</span>
                        <div class="vinculo-datas"><small>Turma: {{ $enrollment->schoolClass?->name ?? 'Não informada' }}</small></div>
                        <div class="vinculo-datas"><small>Transporte escolar:</small> @include('students.partials.transporte', ['situacao' => $enrollment->transport_status])</div>
                        @if ($canManage && $enrollment->status === 'active')
                            <a href="{{ route('school.students.edit', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id]) }}">Editar turma desta matrícula</a>
                            {{-- AU-008: a ficha exige também um papel da escola na busca ativa. --}}
                            @if (app(\App\Attendance\AttendanceCommunication::class)->roles(auth()->user(), $municipality, $school) !== [])
                                <a href="{{ route('school.active-search.detail', ['municipio' => $municipality->slug, 'escola' => $school->id, 'matricula' => $enrollment->id]) }}">Ficha de busca ativa</a>
                            @endif
                        @endif
                        @if ($canManage && app(\App\Attendance\AttendanceCommunication::class)->roles(auth()->user(), $municipality, $school) !== [])
                            <div class="vinculo-datas so-tela"><a href="{{ route('school.students.episodes.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id]) }}">Episódios de busca ativa</a></div>
                        @endif
                        @can('manageHealth', [$school, $municipality])
                            <div class="vinculo-datas so-tela" role="group" aria-label="Planejamento pedagógico desta matrícula">
                                <small><strong>Planejamento pedagógico - PAEE</strong></small>
                                <div class="formulario-acoes">
                                    <a class="botao secundario" href="{{ route('school.students.support.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id]) }}">Apoio escolar PAE/AVE</a>
                                    <a class="botao secundario" href="{{ route('school.students.aee.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id]) }}">Oferta e sessões do AEE</a>
                                    <a class="botao secundario" href="{{ route('school.students.plans.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id, 'tipo' => 'estudo-de-caso']) }}">Estudo de caso pedagógico</a>
                                    <a class="botao secundario" href="{{ route('school.students.plans.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id, 'tipo' => 'pei']) }}">Plano educacional individualizado (PEI)</a>
                                </div>
                            </div>
                        @endcan
                        @if ($enrollment->started_at || $enrollment->ended_at)
                            <div class="vinculo-datas">
                                @if ($enrollment->started_at)
                                    <small>Início: {{ $enrollment->started_at->format('d/m/Y') }}</small>
                                @endif
                                @if ($enrollment->ended_at)
                                    <small>Encerramento: {{ $enrollment->ended_at->format('d/m/Y') }}</small>
                                @endif
                            </div>
                        @endif
                        @if ($canManage && $enrollment->status === 'active')
                            @php
                                $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'matricula' => $enrollment->id];
                            @endphp
                            <div class="vinculo-datas so-tela" role="group" aria-label="Movimentações da matrícula do ano letivo {{ $enrollment->schoolYear?->year ?? 'não informado' }}">
                                <small><strong>Movimentações da matrícula - {{ $enrollment->schoolYear?->year ?? 'ano não informado' }}</strong></small>
                                <div class="formulario-acoes">
                                    <a class="botao secundario" href="{{ route('school.enrollments.transfer.form', $params) }}">Transferir matrícula</a>
                                    <a class="botao secundario" href="{{ route('school.enrollments.end.form', $params) }}">Encerrar matrícula</a>
                                    @if ($canDeleteEnrollment)
                                        <a class="botao secundario" href="{{ route('school.enrollments.delete-registration.form', $params) }}">Excluir cadastro</a>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        @if ($canManage)
            <section class="folha declaracoes-lista" aria-labelledby="titulo-declaracoes">
                <div class="folha-cabecalho"><div><h2 id="titulo-declaracoes">Declarações escolares</h2>
                    <p>Documentos emitidos nesta unidade, com código de autenticidade.</p></div></div>
                <div class="folha-corpo">
                    @if ($enrollments->contains('status', 'active'))
                        <a class="botao primario" href="{{ route('school.students.declarations.create', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id]) }}">Emitir declaração de matrícula</a>
                    @endif
                    <div class="formulario-acoes">
                        @foreach (\App\Documents\SchoolDeclarationSnapshot::TYPES as $kind => $label)
                            <a class="botao secundario" href="{{ route('school.students.declarations.create', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'tipo' => $kind]) }}">Emitir {{ mb_strtolower($label) }}</a>
                        @endforeach
                    </div>
                    @if ($declarations->isEmpty())
                        <p class="texto-suave declaracoes-vazio">Nenhuma declaração emitida para este aluno nesta escola.</p>
                    @else
                        <ul class="declaracoes-itens">
                            @foreach ($declarations as $document)
                                <li>
                                    <div><strong>{{ \App\Models\Tenant\IssuedDocument::DECLARATIONS[$document->kind] }} - {{ $document->snapshot_school_year }}</strong>
                                        <small>Emitida em {{ $document->issued_at->format('d/m/Y H:i') }}</small>
                                        <span class="etiqueta {{ $document->revoked_at ? 'conferir' : 'ok' }}">{{ $document->revoked_at ? 'Revogada' : 'Válida' }}</span>
                                    </div>
                                    <a class="botao secundario" href="{{ route('school.students.declarations.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id, 'documento' => $document->id]) }}">Visualizar</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </section>
        @endif
        </aside>
    </div>


    @if ($canManage)
        <div class="nota"><x-icon name="escudo" /><div><strong>Alterações exigem o segundo fator</strong><p>Para editar, confirme o código do seu aplicativo autenticador. Toda alteração fica registrada no histórico. Utilize apenas informações fictícias.</p></div></div>
    @else
        <div class="nota"><x-icon name="escudo" /><div><strong>Somente consulta</strong><p>Sua conta pode consultar esta ficha, mas não alterar dados escolares. Utilize apenas informações fictícias.</p></div></div>
    @endif
@endsection
