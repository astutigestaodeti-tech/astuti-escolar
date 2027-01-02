@extends('layouts.documento')

@section('title')Diário de classe - {{ $class->name }}@endsection

@push('head')
    <link rel="stylesheet" href="{{ asset('css/diario-relatorio.css') }}?v={{ filemtime(public_path('css/diario-relatorio.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
    $voltarDocumento = route('school.classes.diary.index', [...$params, 'periodo' => $period->id]);
    $identificacaoDocumento = ['Ano letivo' => $class->schoolYear->year, 'Turma' => $class->name, 'Período' => $period->number.'º '.$period->kind];
    $orientacaoDocumento = 'landscape';
    $marca = fn (string $valor): string => $valor === '•' ? $symbol : $valor;
@endphp

@section('content')
    <article class="folha diario-relatorio" aria-labelledby="titulo-relatorio-diario">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-relatorio-diario">Diário de classe</h2><p>{{ $municipality->legal_name }} | {{ $school->name }}</p></div>
        </div>
        <div class="folha-corpo">
            <dl class="diario-identificacao">
                <div><dt>Escola</dt><dd>{{ $school->name }}</dd></div>
                <div><dt>Turma</dt><dd>{{ $class->name }}@if ($class->stage) | {{ $class->stage }}@endif</dd></div>
                <div><dt>Ano letivo</dt><dd>{{ $class->schoolYear->year }}</dd></div>
                <div><dt>Período</dt><dd>{{ $period->number }}º {{ $period->kind }} ({{ $period->starts_on->format('d/m/Y') }} a {{ $period->ends_on->format('d/m/Y') }})</dd></div>
                <div><dt>Situação</dt><dd>{{ $yearClosed ? 'Ano letivo encerrado' : 'Ano letivo aberto' }} | {{ $period->closed_at ? 'Período fechado' : 'Período aberto' }}</dd></div>
                @if ($componentName)<div><dt>Componente</dt><dd>{{ $componentName }}</dd></div>@endif
            </dl>

            <h3>Professores da turma</h3>
            @if ($data['teachers']->isEmpty())
                <p>Nenhum professor vinculado à turma neste período. Cadastre em Servidores da escola.</p>
            @else
                <ul class="diario-professores">
                    @foreach ($data['teachers'] as $teacher)
                        <li><strong>{{ $teacher['name'] }}</strong> | {{ $teacher['role'] }}{{ $teacher['main'] && $teacher['role'] !== 'Professor(a) titular' ? ' (titular)' : '' }} | desde {{ $teacher['from']->format('d/m/Y') }}{{ $teacher['until'] ? ' até '.$teacher['until']->format('d/m/Y') : '' }}</li>
                    @endforeach
                </ul>
            @endif

            <h3>Dias letivos</h3>
            <p>{{ $data['summary']['planned'] }} dias previstos; {{ $data['summary']['attendance'] }} com chamada feita; {{ $data['summary']['pending'] }} sem chamada.</p>

            @if ($showGrid)
                <h3>Registro de frequência</h3>
                <p class="diario-relatorio-legenda"><strong>Convenções:</strong> {{ $symbol }} presença; F falta; J falta justificada; em branco, sem marcação; - fora da matrícula (antes da entrada ou depois da saída da turma).</p>
                @forelse ($data['grid']['months'] as $month)
                    @php
                        $dias = count($month['sessions']);
                    @endphp
                    <table class="diario-relatorio-tabela diario-grade">
                        <caption>{{ $month['label'] }} | {{ $dias }} {{ $dias === 1 ? 'dia de chamada' : 'dias de chamada' }}</caption>
                        <thead><tr>
                            <th scope="col" class="diario-grade-numero">Nº</th>
                            <th scope="col" class="diario-grade-nome">Aluno</th>
                            @foreach ($month['sessions'] as $session)<th scope="col" class="diario-grade-dia">{{ $session['day'] }}</th>@endforeach
                            <th scope="col" class="diario-grade-total" title="Faltas no mês">F</th>
                            <th scope="col" class="diario-grade-total" title="Faltas justificadas no mês">J</th>
                        </tr></thead>
                        <tbody>
                            @foreach ($data['grid']['rows'] as $index => $row)
                                @php
                                    $doMes = array_intersect_key($row['marks'], array_flip(array_column($month['sessions'], 'id')));
                                    $contagem = array_count_values($doMes);
                                @endphp
                                <tr>
                                    <td class="diario-grade-numero">{{ $index + 1 }}</td>
                                    <th scope="row" class="diario-grade-nome">{{ $row['name'] }}@if ($row['ended'])<small>{{ $row['ended'] }}</small>@endif</th>
                                    @foreach ($month['sessions'] as $session)
                                        @if ($row['outside'][$session['id']] ?? false)
                                            <td class="diario-grade-dia diario-fora">-</td>
                                        @else
                                            <td class="diario-grade-dia">{{ $marca($row['marks'][$session['id']] ?? '') }}</td>
                                        @endif
                                    @endforeach
                                    <td class="diario-grade-total">{{ $contagem['F'] ?? 0 }}</td>
                                    <td class="diario-grade-total">{{ $contagem['J'] ?? 0 }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @empty
                    <p>Ainda não há chamada registrada neste período.</p>
                @endforelse
            @endif

            <h3>Frequência individual no período</h3>
            <p class="diario-relatorio-legenda">Aulas dadas são as chamadas feitas enquanto o aluno estava na turma, inclusive reposições fora do calendário ({{ $data['outsideAttendance'] }} fora dos dias previstos). Dia sem marcação não conta como falta.</p>
            <p>{{ $data['sessions'] }} chamadas registradas no período.</p>
            <table class="diario-relatorio-tabela diario-frequencia-individual">
                <caption class="sr-only">Frequência de cada aluno durante a matrícula na turma</caption>
                <thead><tr><th scope="col" class="diario-grade-numero">Nº</th><th scope="col">Aluno</th><th scope="col">Aulas dadas</th><th scope="col">Presenças</th><th scope="col">Faltas</th><th scope="col">Faltas justificadas</th><th scope="col">Sem marcação</th></tr></thead>
                <tbody>
                    @forelse ($data['students'] as $index => $student)
                        <tr><td class="diario-grade-numero">{{ $index + 1 }}</td><th scope="row">{{ $student['name'] }}</th><td>{{ $student['lessons'] }}</td><td>{{ $student['present'] }}</td><td>{{ $student['absent'] }}</td><td>{{ $student['justified'] }}</td><td>{{ $student['unmarked'] }}</td></tr>
                    @empty
                        <tr><td colspan="7">Nenhuma matrícula no período.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <p class="diario-total">Total: {{ $data['students']->count() }} {{ $data['students']->count() === 1 ? 'aluno' : 'alunos' }}.</p>

            @if ($viewContent)
                <h3>Conteúdos ministrados</h3>
                <table class="diario-relatorio-tabela diario-conteudos">
                    <caption class="sr-only">Conteúdos por data, componente, professor e BNCC</caption>
                    <thead><tr><th scope="col">Data</th><th scope="col">Componente curricular</th><th scope="col">Professor(a)</th><th scope="col">Conteúdo ministrado</th><th scope="col">BNCC</th></tr></thead>
                    <tbody>
                        @forelse ($data['lessons'] as $lesson)
                            <tr><th scope="row">{{ $lesson['date'] }}</th><td>{{ $lesson['component'] }}</td><td>{{ $lesson['teacher'] ?? 'Sem professor na data' }}</td><td>{{ $lesson['content'] }}</td><td>{{ $lesson['bncc'] ?: 'Não informada' }}</td></tr>
                        @empty
                            <tr><td colspan="5">Nenhum conteúdo registrado{{ $componentName ? ' para este componente' : '' }}.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @endif

            @if ($observacoes !== '')
                <h3>Observações</h3>
                <p class="diario-observacoes">{{ $observacoes }}</p>
            @endif

            <div class="diario-assinaturas">
                <div><span>Assinatura do(a) professor(a)</span></div>
                <div><span>Assinatura da direção</span></div>
            </div>
        </div>
    </article>
@endsection

@section('documento-controles')
    <div class="folha"><div class="folha-corpo">
        <form method="GET" action="{{ route('school.classes.diary.report', $params) }}" class="diario-opcoes">
            <label>Período <select class="entrada" name="periodo">
                @foreach ($periods as $p)<option value="{{ $p->id }}" @selected($p->id === $period->id)>{{ $p->number }}º {{ $p->kind }}</option>@endforeach
            </select></label>
            @if ($viewContent)
                <label>Componente dos conteúdos <select class="entrada" name="componente">
                    <option value="">Todos</option>
                    <option value="polivalente" @selected($component === 'polivalente')>Polivalente (sem componente)</option>
                    @foreach ($components as $item)<option value="{{ $item->id }}" @selected($component === $item->id)>{{ $item->name }}</option>@endforeach
                </select></label>
            @endif
            <label>Presença na grade <select class="entrada" name="presenca">
                @foreach (\App\Http\Controllers\ClassDiaryController::PRESENCA as $chave => $valor)
                    <option value="{{ $chave }}" @selected($presenca === $chave)>{{ ['bolinha' => 'Bolinha (•)', 'ponto' => 'Ponto final (.)', 'p' => 'Letra P', 'c' => 'Letra C'][$chave] }}</option>
                @endforeach
            </select></label>
            <label>Grade de frequência <select class="entrada" name="grade">
                <option value="1" @selected($showGrid)>Mostrar</option>
                <option value="0" @selected(! $showGrid)>Não mostrar</option>
            </select></label>
            <label class="diario-opcoes-observacoes">Observações para a folha (não ficam salvas) <textarea class="entrada" name="observacoes" rows="2" maxlength="600">{{ $observacoes }}</textarea></label>
            <button type="submit" class="botao secundario">Atualizar o diário</button>
        </form>
    </div></div>
@endsection
