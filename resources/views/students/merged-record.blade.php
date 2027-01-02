@extends('layouts.municipal')

@section('title', 'Cadastro de aluno - somente leitura')

@section('content')
    <div class="folha-titulo"><div><span class="contexto">Cadastro de aluno</span><h1>{{ $student->full_name }}</h1><p>Consulta somente para leitura.</p></div></div>
    <section class="folha">
        <div class="folha-cabecalho"><h2>Identificação</h2></div>
        <div class="folha-corpo">
            @if ($student->merged_into_id !== null)
                <p role="status"><strong>Unificado em</strong>
                    @if ($keptUrl !== null)<a href="{{ $keptUrl }}">{{ $kept->full_name }}</a>@else cadastro mantido (sem matrícula ativa nesta escola). @endif
                </p>
                <p>O cadastro original foi preservado. A edição e a emissão de novos registros devem ocorrer no cadastro mantido.</p>
            @endif
            <p>Nascimento: {{ $student->birth_date?->format('d/m/Y') ?? 'Não informado' }}</p>
            <p>CPF: {{ $student->cpf === null ? 'Não informado' : '********' }}</p>
            <p>RA: {{ $student->ra === null ? 'Não informado' : '********' }}</p>
            @if ($school !== null)
                <a class="botao secundario" href="{{ route('school.students.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Voltar aos alunos</a>
            @else
                <a class="botao secundario" href="{{ route('students.merges.index', ['municipio' => $municipality->slug]) }}">Voltar ao histórico</a>
            @endif
        </div>
    </section>
@endsection
