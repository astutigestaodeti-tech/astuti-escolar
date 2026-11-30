@extends('layouts.municipal')

@section('title', 'Relatório do diário - '.$class->name)
@section('body-class', 'impressao-diario')
@section('timbre-proprio', 'sim')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/diario-relatorio.css') }}?v={{ filemtime(public_path('css/diario-relatorio.css')) }}">
    <script type="module" src="{{ asset('js/lesson-report-print.js') }}"></script>
@endpush

@section('content')
    <div class="folha-titulo diario-relatorio-acoes">
        <div><span class="contexto">Documentos escolares</span><h1>Relatório A4 do diário</h1><p>Consulta interna do período avaliativo.</p></div>
        <div class="acoes-titulo">
            <a class="botao secundario" href="{{ route('school.classes.diary.index', ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id, 'periodo' => $period->id]) }}">Voltar ao diário</a>
            <button type="button" class="botao" data-action="print-lesson-report">Imprimir</button>
        </div>
    </div>
    <article class="folha diario-relatorio" aria-labelledby="titulo-relatorio-diario">
        <div class="folha-cabecalho">
            <div><h2 id="titulo-relatorio-diario">Diário de classe</h2><p>{{ $municipality->legal_name }} | {{ $school->name }}</p></div>
        </div>
        <div class="folha-corpo">
            <div class="diario-timbre"><x-documento.timbre :municipality="$municipality" :school-name="$school->name" /><h2>Diário de classe</h2></div>
            <dl class="diario-identificacao">
                <div><dt>Escola</dt><dd>{{ $school->name }}</dd></div>
                <div><dt>Turma</dt><dd>{{ $class->name }}</dd></div>
                <div><dt>Ano letivo</dt><dd>{{ $class->schoolYear->year }}</dd></div>
                <div><dt>Período</dt><dd>{{ $period->number }}º {{ $period->kind }} ({{ $period->starts_on->format('d/m/Y') }} a {{ $period->ends_on->format('d/m/Y') }})</dd></div>
                <div><dt>Fechamento</dt><dd>{{ $yearClosed ? 'Ano letivo encerrado' : 'Ano letivo aberto' }} | {{ $period->closed_at ? 'Período fechado' : 'Período aberto' }}</dd></div>
            </dl>
            <h3>Dias letivos</h3>
            <p>{{ $data['summary']['planned'] }} previstos; {{ $data['summary']['attendance'] }} chamadas em dias previstos; {{ $data['summary']['pending'] }} dias pendentes.</p>
            <table class="diario-relatorio-tabela">
                <caption class="sr-only">Dias letivos do período</caption>
                <thead><tr><th scope="col">Data</th><th scope="col">Chamada</th>
                    @if ($viewContent)<th scope="col">Conteúdo</th>@endif
                    <th scope="col">Situação</th></tr></thead>
                <tbody>
                    @forelse ($data['rows'] as $row)
                        <tr><th scope="row">{{ $row['label'] }}</th><td>{{ $row['attendance'] ? 'Feita' : 'Não registrada' }}</td>
                            @if ($viewContent)<td>{{ $row['content'] ? 'Registrado' : 'Não registrado' }}</td>@endif
                            <td>{{ $row['status'] }}</td></tr>
                    @empty
                        <tr><td colspan="{{ $viewContent ? 4 : 3 }}">Nenhum dia letivo previsto.</td></tr>
                    @endforelse
                </tbody>
            </table>
            <h3>Frequência individual no período</h3>
            <p class="diario-relatorio-legenda">Aulas dadas: chamadas efetivamente realizadas durante a vigência da matrícula na turma, inclusive reposições registradas fora do calendário ({{ $data['outsideAttendance'] }} fora dos dias previstos). Faltas e faltas justificadas são colunas distintas; dias sem marcação não são faltas. Início e fim da matrícula são inclusivos; data ausente segue o vínculo cadastrado, como no relatório mensal.</p>
            <p>{{ $data['sessions'] }} chamadas registradas no período.</p>
            <table class="diario-relatorio-tabela diario-frequencia-individual">
                <caption class="sr-only">Frequência de cada aluno durante o vínculo na turma</caption>
                <thead><tr><th scope="col">Aluno</th><th scope="col">Aulas dadas</th><th scope="col">Presenças</th><th scope="col">Faltas</th><th scope="col">Faltas justificadas</th><th scope="col">Sem marcação</th></tr></thead>
                <tbody>
                    @forelse ($data['students'] as $student)
                        <tr><th scope="row">{{ $student['name'] }}</th><td>{{ $student['lessons'] }}</td><td>{{ $student['present'] }}</td><td>{{ $student['absent'] }}</td><td>{{ $student['justified'] }}</td><td>{{ $student['unmarked'] }}</td></tr>
                    @empty
                        <tr><td colspan="6">Nenhuma matrícula no período.</td></tr>
                    @endforelse
                </tbody>
            </table>
            @if ($viewContent)
                <h3>Conteúdos ministrados</h3>
                <table class="diario-relatorio-tabela diario-conteudos">
                    <caption class="sr-only">Conteúdos por data, componente e BNCC</caption>
                    <thead><tr><th scope="col">Data</th><th scope="col">Componente curricular</th><th scope="col">Conteúdo ministrado</th><th scope="col">BNCC</th></tr></thead>
                    <tbody>
                        @forelse ($data['lessons'] as $lesson)
                            <tr><th scope="row">{{ $lesson['date'] }}</th><td>{{ $lesson['component'] }}</td><td>{{ $lesson['content'] }}</td><td>{{ $lesson['bncc'] ?: 'Não informada' }}</td></tr>
                        @empty
                            <tr><td colspan="4">Nenhum conteúdo registrado.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @endif
            <div class="diario-assinaturas">
                <div><span>Assinatura do(a) professor(a)</span></div>
                <div><span>Assinatura da direção</span></div>
            </div>
        </div>
    </article>
@endsection
