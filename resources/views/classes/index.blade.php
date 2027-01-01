@extends('layouts.municipal')

@section('title', 'Turmas de '.$school->name)

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Turmas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Organização acadêmica</span>
            <h1>Turmas de {{ $school->name }}</h1>
            <p>Somente as turmas ativas desta unidade no ano selecionado.</p>
        </div>
        <div class="acoes-titulo">
            <span class="marcador"><x-icon name="turmas" :size="16" /> {{ $classes->count() }} {{ $classes->count() === 1 ? 'turma' : 'turmas' }} - {{ $year?->year ?? 'sem ano' }}</span>
            <x-imprimir-lista />
            @if ($canManage)
                <a class="botao secundario" href="{{ route('school.census.classes.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'ano' => $year?->id]) }}"><x-icon name="conferir" :size="16" /> Turmas no Censo</a>
                <a class="botao" href="{{ route('school.classes.create', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}"><x-icon name="turmas" :size="16" /> Nova turma</a>
            @endif
        </div>
    </div>

    @if (session('status'))
        <div class="status-sucesso" role="status"><x-icon name="info" :size="18" /> {{ session('status') }}</div>
    @endif

    <section class="folha" aria-label="Referência anual">
        <div class="folha-corpo">
            <form method="GET" action="{{ route('school.classes.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}" class="formulario-acoes">
                <div class="formulario-campo">
                    <label class="rotulo" for="filtro-ano-anual">Ano letivo</label>
                    <select class="entrada" id="filtro-ano-anual" name="ano" required>
                        @if ($year === null)
                            <option value="" selected>Selecione o ano</option>
                        @endif
                        @foreach ($years as $option)
                            <option value="{{ $option->id }}" @selected($year?->id === $option->id)>{{ $option->year }}</option>
                        @endforeach
                    </select>
                </div>
                <button class="botao secundario" type="submit">Consultar</button>
            </form>
            <p class="texto-ajuda">Referência: {{ ($year ? $year->year.' - ' : '').$reference->label() }}.</p>
        </div>
    </section>

    <section class="folha" aria-labelledby="titulo-tabela">
        <div class="folha-cabecalho"><div><h2 id="titulo-tabela">Turmas ativas</h2><p>Etapa, modalidade, turno e vagas de cada turma.</p></div></div>
        @if ($classes->isEmpty())
            <div class="vazio">{{ ($teacherOnly ?? false) ? 'Nenhuma turma atribuída a você neste ano. A direção faz a atribuição na ficha da turma.' : 'Nenhuma turma ativa cadastrada nesta escola. Quem tem permissão de gestão pode usar o botão Nova turma.' }}</div>
        @else
            <div class="busca filtro-tabela-caixa" data-filtro-caixa hidden>
                <div class="campo">
                    <x-icon name="busca" :size="18" />
                    <label class="sr-only" for="filtro-turmas">Filtrar turmas na tela</label>
                    <input id="filtro-turmas" type="search" data-filtro-tabela="tabela-turmas" data-filtro-vazio="turmas-vazio" data-filtro-nome="turmas" placeholder="Filtrar por turma, etapa, turno ou ano (acento não importa)" autocomplete="off">
                </div>
            </div>
            <div class="rolagem">
                <table class="tabela lista-numerada" id="tabela-turmas">
                    <thead><tr><th scope="col">Turma</th><th scope="col">Etapa</th><th scope="col">Modalidade</th><th scope="col">Turno</th><th scope="col">Jornada diária</th><th scope="col">Conferência</th><th scope="col">Vagas</th><th scope="col">Ano letivo</th>@if ($canManage)<th scope="col">Ações</th>@endif</tr></thead>
                    <tbody>
                    @foreach ($classes as $class)
                        <tr>
                            <td><a class="turma-link" href="{{ route('school.classes.show', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id]) }}"><strong>{{ $class->name }}</strong></a></td>
                            <td>{{ $class->stage }}</td>
                            <td>{{ $class->modality }}</td>
                            <td>{{ $class->shift }}</td>
                            <td class="numero">{{ $class->daily_hours === null ? 'Não informada' : number_format((float) $class->daily_hours, 1, ',', '.').' h' }}</td>
                            <td>@if (\App\Integral\FullTimeReadiness::mismatch($class))
                                <strong>Turno e jornada divergem</strong>
                            @elseif ($class->daily_hours === null)
                                Conferir jornada
                            @else
                                {{ \App\Integral\FullTimeReadiness::integral($class) ? 'Integral' : 'Parcial' }}
                            @endif</td>
                            <td class="numero">{{ $class->capacity !== null ? $class->capacity.' vagas' : 'Não informada' }}</td>
                            <td><span class="etiqueta neutra numero">{{ $class->schoolYear->year }}</span></td>
                            @if ($canManage)
                                <td><a href="{{ route('school.classes.edit', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id]) }}">Editar</a></td>
                            @endif
                        </tr>
                    @endforeach
                    </tbody>
                </table>
                <x-lista-impressa-total :total="$classes->count()" singular="turma" plural="turmas" />
                <div class="vazio" id="turmas-vazio" hidden>Nenhuma turma na tela com esse filtro.</div>
            </div>
        @endif
    </section>

    @if ($canManage)
        <div class="nota"><x-icon name="escudo" /><div><strong>Cadastro de turmas liberado</strong><p>Para incluir ou editar turmas, confirme o segundo fator. Toda alteração é auditada.</p></div></div>
    @else
        <div class="nota"><x-icon name="escudo" /><div><strong>Somente consulta</strong><p>Sua conta pode consultar turmas desta escola, mas não incluir nem editar.</p></div></div>
    @endif
@endsection
