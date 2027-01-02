@extends('layouts.municipal')

@section('title', 'Diagnóstico de matrículas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/diagnostico-matriculas.css') }}?v={{ filemtime(public_path('css/diagnostico-matriculas.css')) }}">
@endpush

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    @if ($school)
        <a href="{{ route('school.enrollments.index', ['municipio' => $municipality->slug, 'escola' => $school->id]) }}">Matrículas de {{ $school->name }}</a>
        <x-icon name="seta" :size="16" />
    @endif
    <span aria-current="page">Diagnóstico de matrículas</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div>
            <span class="contexto">Qualidade dos vínculos</span>
            <h1>Diagnóstico de matrículas</h1>
            <p>{{ $school ? $school->name : 'Rede municipal' }}. Consulta de inconsistências e pendências, sem alterar cadastros.</p>
        </div>
    </div>
    <section class="folha" aria-labelledby="diagnostico-resumo">
        <div class="folha-cabecalho"><div><h2 id="diagnostico-resumo">Resumo das pendências</h2><p>Contagem por tipo, na escola ou rede e ano selecionados, antes do filtro por tipo. Uma matrícula pode ter mais de uma pendência.</p></div></div>
        <div class="folha-corpo">
            <dl class="diagnostico-matriculas-resumo">
                @foreach ($issues as $key => $label)
                    <div><dt>{{ $label }}</dt><dd class="numero">{{ $counts[$key] }}</dd></div>
                @endforeach
            </dl>
        </div>
    </section>
    <section class="folha" aria-labelledby="diagnostico-titulo">
        <div class="folha-cabecalho"><div><h2 id="diagnostico-titulo">Vínculos para conferência</h2><p>Uma linha por matrícula. Um indício não autoriza encerramento, fusão ou exclusão.</p></div></div>
        <div class="folha-corpo">
            <form method="GET" action="{{ url()->current() }}">
                <div class="diagnostico-matriculas-filtros">
                    <div>
                        <label for="diagnostico-ano">Ano letivo</label>
                        <select class="entrada" id="diagnostico-ano" name="ano">
                            <option value="">Todos os anos</option>
                            @foreach ($years as $option)
                                <option value="{{ $option->id }}" @selected($year === $option->id)>{{ $option->year }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="diagnostico-tipo">Tipo de pendência</label>
                        <select class="entrada" id="diagnostico-tipo" name="tipo">
                            <option value="">Todas</option>
                            @foreach ($issues as $key => $label)
                                <option value="{{ $key }}" @selected($issue === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="formulario-acoes"><button class="botao" type="submit">Filtrar</button></div>
            </form>
            <p class="texto-ajuda">Todo vínculo é considerado escolarização regular, inclusive sem turma. Não há classificação complementar explícita no catálogo atual. Datas ausentes não comprovam sobreposição; a fronteira de transferência com elo válido não é conflito.</p>
            <p role="status">{{ \App\Support\Plural::de($rows->total(), 'matrícula', 'matrículas') }} para conferir.</p>
        </div>
        @if ($rows->isEmpty())
            <div class="folha-corpo"><p>Nenhum vínculo encontrado para os filtros selecionados.</p></div>
        @else
            <div class="rolagem">
                <table class="tabela">
                    <thead><tr><th scope="col">Aluno</th><th scope="col">Escola / turma</th><th scope="col">Ano / período</th><th scope="col">Situação</th><th scope="col">Conferir</th></tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>{{ $row->student_name }}</td>
                                <td>{{ $row->school_name }}<div class="texto-ajuda">{{ $row->class_name ?? 'Sem turma identificada' }}</div></td>
                                <td>{{ $row->school_year }}<div class="texto-ajuda">{{ $row->started_at ? \Illuminate\Support\Carbon::parse($row->started_at)->format('d/m/Y') : 'Início não informado' }} a {{ $row->ended_at ? \Illuminate\Support\Carbon::parse($row->ended_at)->format('d/m/Y') : ($row->status === 'active' ? 'Em curso' : 'Saída não informada') }}</div></td>
                                <td>{{ ['active' => 'Ativa', 'transferred' => 'Transferida', 'left_network' => 'Saída da rede', 'abandoned' => 'Abandono', 'completed' => 'Concluída', 'deceased' => 'Falecimento', 'corrected_death' => 'Encerramento administrativo (óbito corrigido)'][$row->status] ?? 'A conferir' }}</td>
                                <td>
                                    <ul class="pendencias-itens">
                                        @foreach ($issues as $key => $label)
                                            @if ($row->{$key})
                                                <li>{{ $label }}</li>
                                            @endif
                                        @endforeach
                                    </ul>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $rows->links('pagination.astuti', ['rotulo' => 'Páginas do diagnóstico de matrículas']) }}
        @endif
    </section>
@endsection
