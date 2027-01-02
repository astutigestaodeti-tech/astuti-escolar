@extends('layouts.municipal')

@section('title', 'Certificados de conclusão')

@section('trilha')
    <a href="{{ route('schools.show', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">{{ $school->name }}</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('school.students.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Alunos</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Certificados de conclusão</span>
@endsection

@php
    $rota = route('school.certificates.index', ['municipio' => $municipality->slug, 'escola' => $school->id]);
@endphp

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Documentação escolar</span>
            <h1>Certificados de conclusão</h1>
            <p>Escolha o aluno para conferir se a conclusão está confirmada e emitir o certificado.</p>
        </div>
        <div class="acoes-titulo">
            <span class="marcador" id="contagem-certificados" data-lista-acompanha><x-icon name="alunos" :size="16" /> {{ \App\Support\Plural::de($students->total(), 'aluno', 'alunos') }}</span>
            <x-imprimir-lista completa />
        </div>
    </div>

    <section class="folha" aria-labelledby="titulo-certificados">
        <div class="folha-cabecalho"><div><h2 id="titulo-certificados">Alunos da escola</h2><p>Um aluno por linha, com a matrícula mais recente. O certificado só sai quando a última etapa foi concluída e o ano da turma foi encerrado.</p></div></div>
        <form class="busca busca-matriculas" method="GET" action="{{ $rota }}" role="search" data-pesquisa-viva="resultados-certificados">
            <div class="campo">
                <x-icon name="busca" :size="18" />
                <label class="sr-only" for="busca-certificado">Nome, RA ou CPF do aluno</label>
                <input id="busca-certificado" type="search" name="busca" value="{{ $search }}" placeholder="Buscar pelo nome, RA ou CPF" maxlength="120" autocomplete="off">
            </div>
            <div class="filtro-ano">
                <label class="sr-only" for="ano-certificado">Ano letivo</label>
                <select id="ano-certificado" name="ano">
                    <option value="" @selected($year === null)>Todos os anos</option>
                    @foreach ($years as $item)
                        <option value="{{ $item->id }}" @selected($year?->id === $item->id)>Ano letivo {{ $item->year }}</option>
                    @endforeach
                </select>
            </div>
            <div class="filtro-ano" id="filtro-turma-certificado" data-lista-acompanha>
                <label class="sr-only" for="turma-certificado">Turma</label>
                <select id="turma-certificado" name="turma" @disabled($year === null)>
                    <option value="" @selected($class === null)>{{ $year === null ? 'Escolha o ano para ver as turmas' : 'Todas as turmas' }}</option>
                    @foreach ($classes as $item)
                        <option value="{{ $item->id }}" @selected($class?->id === $item->id)>{{ $item->name }}</option>
                    @endforeach
                </select>
            </div>
            <button class="botao" type="submit" data-botao-filtrar><x-icon name="busca" :size="16" /> Pesquisar</button>
        </form>

        <div id="resultados-certificados" data-lista-resultados data-resumo="{{ \App\Support\Plural::de($students->total(), 'aluno encontrado', 'alunos encontrados') }}.">
            <x-imprimir-lista-aviso :paginador="$students" />
            @if ($students->isEmpty())
                <div class="vazio">{{ $search !== '' || $year !== null ? 'Nenhum aluno encontrado com os filtros escolhidos.' : 'Ainda não há alunos com matrícula nesta escola.' }}</div>
            @else
                <div class="rolagem">
                    <table class="tabela lista-numerada">
                        <caption class="sr-only">Alunos para certificado de conclusão</caption>
                        <thead><tr><th scope="col">Aluno</th><th scope="col">Ano letivo</th><th scope="col">Turma</th><th scope="col">Matrícula</th><th scope="col">Certificado</th></tr></thead>
                        <tbody>
                            @foreach ($students as $student)
                                @php $entry = $student->enrollments->first(); @endphp
                                <tr>
                                    <th scope="row">{{ $student->full_name }}</th>
                                    <td class="numero">{{ $entry?->schoolYear?->year ?? 'Não informado' }}</td>
                                    <td>{{ $entry?->schoolClass?->name ?? 'Sem turma' }}</td>
                                    <td><span class="etiqueta {{ $entry?->status === 'completed' ? 'neutra' : 'ok' }}">{{ $entry?->status === 'completed' ? 'Concluída' : 'Ativa' }}</span></td>
                                    <td><a href="{{ route('school.students.certificates.create', [$municipality->slug, $school->id, $student->id]) }}" aria-label="Consultar certificado de {{ $student->full_name }}">Consultar</a></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                    <x-lista-impressa-total :total="$students->total()" singular="aluno" plural="alunos" :filtros="['Busca' => $search, 'Ano letivo' => $year?->year, 'Turma' => $class?->name]" />
                </div>
            @endif
            @if ($students->hasPages())
                <div class="folha-corpo">{{ $students->links('pagination.astuti', ['rotulo' => 'Páginas dos alunos']) }}</div>
            @endif
        </div>
    </section>
@endsection
