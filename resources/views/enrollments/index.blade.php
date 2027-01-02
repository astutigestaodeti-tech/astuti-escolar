@extends('layouts.municipal')

@section('title', 'Matrículas de '.$school->name)

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Matrículas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Secretaria escolar</span>
            <h1>Matrículas {{ $transfers ? 'transferidas' : ($completed ? 'concluídas' : 'ativas') }} de {{ $school->name }}</h1>
            <p>Matrículas desta escola, com ano letivo e situação. Acesso restrito à sua conta.</p>
        </div>
        <div class="acoes-titulo">
            <span class="marcador" id="contagem-matriculas" data-lista-acompanha><x-icon name="alunos" :size="16" /> {{ $enrollments->total() }} {{ $enrollments->total() === 1 ? 'matrícula' : 'matrículas' }} - {{ $allYears ? 'todos os anos' : ($selectedYear ?? 'sem ano') }}</span>
            <x-imprimir-lista completa />
        </div>
    </div>

    @can('viewEnrollmentDiagnostics', [$school, $municipality])
        <div class="nota"><x-icon name="info" /><div><a href="{{ route('school.enrollments.diagnostics', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Diagnóstico de matrículas</a>. Confira matrículos com inconsistências, sem alterar dados.</div></div>
    @endcan

    @can('deleteEnrollment', [$school, $municipality])
        <div class="nota"><x-icon name="escudo" /><div><a href="{{ route('school.enrollments.corrections.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Correções administrativas</a>. Para erro comprovado de arquivamento ou de lançamento de óbito, não para retorno após saída.</div></div>
    @endcan

    @if (session('status'))
        <div class="status-sucesso" role="status"><x-icon name="info" :size="18" /> {{ session('status') }}</div>
    @endif

    @if (session('transfer_document') && auth()->user()->can('manageStudents', [$school, $municipality]))
        <section class="folha">
            <div class="folha-corpo">
                <a class="botao" href="{{ route('school.students.declarations.create', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => session('transfer_document.student'), 'matricula' => session('transfer_document.enrollment'), 'tipo' => 'transfer_declaration']) }}">Emitir declaração de transferência</a>
            </div>
        </section>
    @endif

    <section class="folha" aria-labelledby="titulo-matriculas">
        <div class="folha-cabecalho"><div><h2 id="titulo-matriculas">Matrículas {{ $transfers ? 'transferidas' : ($completed ? 'concluídas' : 'ativas') }}</h2><p>Pesquise pelo nome para localizar uma matrícula desta unidade.</p></div></div>

        @can('manageStudents', [$school, $municipality])
            <div class="folha-corpo">
                <div class="formulario-acoes">
                    <a class="botao" href="{{ route('school.enrollments.ingress.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Matricular aluno já cadastrado</a>
                    <a class="botao secundario" href="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Consultar matrículas ativas</a>
                    <a class="botao secundario" href="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'situacao' => 'transferidas']) }}">Consultar matrículas transferidas</a>
                    <a class="botao secundario" href="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'situacao' => 'concluidas']) }}">Consultar matrículas concluídas</a>
                </div>
            </div>
        @endcan
        <div class="folha-corpo">
            <p class="texto-ajuda" id="referencia-matriculas" data-lista-acompanha>Referência: {{ $allYears ? 'Todos os anos - conta matrículas, não pessoas' : (($selectedYear ? $selectedYear.' - ' : '').$reference->label()) }}.</p>
        </div>
        <form class="busca busca-matriculas" method="GET" action="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}" role="search" data-pesquisa-viva="resultados-matriculas">
            @if ($transfers || $completed)<input type="hidden" name="situacao" value="{{ $transfers ? 'transferidas' : 'concluidas' }}">@endif
            <div class="campo">
                <x-icon name="busca" :size="18" />
                <label class="sr-only" for="busca-matricula">Nome do aluno</label>
                <input id="busca-matricula" type="search" name="busca" value="{{ $search }}" placeholder="Buscar matrícula pelo nome do aluno" maxlength="120" autocomplete="off">
            </div>
            <div class="filtro-ano">
                <label class="sr-only" for="ano-letivo-matricula">Ano letivo</label>
                <select id="ano-letivo-matricula" name="ano_letivo">
                    @if (! $allYears && ! in_array($selectedYear, $availableYears, true))
                        <option value="" selected>{{ $selectedYear === null ? 'Sem ano de referência' : 'Ano letivo '.$selectedYear.' (sem matrículas nesta situação)' }}</option>
                    @endif
                    <option value="todos" @selected($allYears)>Todos os anos</option>
                    @foreach ($availableYears as $year)
                        <option value="{{ $year }}" @selected($selectedYear === $year)>Ano letivo {{ $year }}</option>
                    @endforeach
                </select>
            </div>
            <button class="botao" type="submit" data-botao-filtrar><x-icon name="busca" :size="16" /> Pesquisar</button>
        </form>

        <div id="resultados-matriculas" data-lista-resultados data-resumo="{{ $enrollments->total() }} {{ $enrollments->total() === 1 ? 'matrícula encontrada' : 'matrículas encontradas' }}.">
            <x-imprimir-lista-aviso :paginador="$enrollments" />
        @if ($errors->has('ano_letivo') || $errors->has('busca'))
            <div class="erro erro-matriculas" role="alert">
                @error('ano_letivo')<p>{{ $message }}</p>@enderror
                @error('busca')<p>{{ $message }}</p>@enderror
            </div>
        @endif

        @if ($enrollments->isEmpty())
            <div class="vazio">Nenhuma matrícula {{ $transfers ? 'transferida' : ($completed ? 'concluída' : 'ativa') }} {{ $search !== '' || $selectedYear !== null ? 'encontrada para os filtros informados.' : 'cadastrada nesta escola.' }}</div>
        @else
            <div class="rolagem">
                <table class="tabela lista-numerada">
                    <thead><tr><th scope="col">Aluno</th><th scope="col">Ano letivo</th><th scope="col">Situação</th><th scope="col">Início</th></tr></thead>
                    <tbody>
                    @foreach ($enrollments as $enrollment)
                        <tr>
                            <td>
                                @if ($transfers || $completed)
                                    <strong>{{ $enrollment->student->full_name }}</strong>
                                    <a href="{{ route('school.students.declarations.create', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $enrollment->student_id, 'matricula' => $enrollment->id, 'tipo' => $transfers ? 'transfer_declaration' : 'completion_declaration']) }}">{{ $transfers ? 'Declaração de transferência' : 'Declaração de conclusão' }}</a>
                                    <a href="{{ route('school.students.declarations.create', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $enrollment->student_id, 'matricula' => $enrollment->id, 'tipo' => 'attendance_declaration']) }}">Declaração de frequência</a>
                                @else
                                    <a href="{{ route('school.students.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $enrollment->student_id]) }}" aria-label="Abrir ficha de {{ $enrollment->student->full_name }}"><strong>{{ $enrollment->student->full_name }}</strong></a>
                                @endif
                            </td>
                            <td><span class="etiqueta neutra numero">Ano letivo {{ $enrollment->schoolYear?->year ?? 'Não informado' }}</span></td>
                            <td><span class="etiqueta {{ ($transfers || $completed) ? 'neutra' : 'ok' }}">{{ $transfers ? 'Transferida' : ($completed ? 'Concluída' : 'Ativa') }}</span>@if (! $transfers && ! $completed && $enrollment->school_class_id === null) <span class="etiqueta neutra">Sem turma alocada</span>@endif</td>
                            <td class="numero">{{ $enrollment->started_at?->format('d/m/Y') ?? 'Não informada' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                <x-lista-impressa-total :total="$enrollments->total()" singular="matrícula" plural="matrículas" :filtros="['Situação' => $transfers ? 'Transferidas' : ($completed ? 'Concluídas' : 'Ativas'), 'Ano letivo' => $selectedYear, 'Busca' => $search !== '' ? '“'.$search.'”' : null]" />
            </div>
        @endif

        @if ($enrollments->hasPages())
            <nav class="paginacao" aria-label="Páginas de matrículas">
                <span class="paginacao-resumo">Página {{ $enrollments->currentPage() }} de {{ $enrollments->lastPage() }}</span>
                <div class="paginacao-acoes">
                    @if ($enrollments->onFirstPage())
                        <span class="paginacao-inativa">Anterior</span>
                    @else
                        <a class="botao secundario" rel="prev" href="{{ $enrollments->previousPageUrl() }}"><x-icon name="voltar" :size="16" /> Anterior</a>
                    @endif
                    @if ($enrollments->hasMorePages())
                        <a class="botao secundario" rel="next" href="{{ $enrollments->nextPageUrl() }}">Próxima <x-icon name="seta" :size="16" /></a>
                    @else
                        <span class="paginacao-inativa">Próxima</span>
                    @endif
                </div>
            </nav>
        @endif
        </div>
    </section>

    <div class="nota"><x-icon name="escudo" /><div><strong>Histórico escolar preservado</strong><p>Transferências internas e encerramentos auditados podem ser feitos na ficha do aluno por pessoas autorizadas. Para retorno real, use o ingresso de aluno já cadastrado e crie outra matrícula. Utilize apenas dados fictícios.</p></div></div>
@endsection
