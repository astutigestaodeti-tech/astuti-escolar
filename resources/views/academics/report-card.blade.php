@extends('layouts.municipal')

@section('timbre-proprio', '1')
@section('title', 'Boletim de '.$student->full_name)
@section('body-class', 'pagina-boletim')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $studentParams = ['municipio' => $municipality->slug, 'escola' => $school->id, 'aluno' => $student->id];
@endphp

@section('trilha')
    <a href="{{ route('schools.index', ['municipio' => $municipality->slug]) }}">Escolas</a>
    <x-icon name="seta" :size="16" />
    <a href="{{ route('school.students.show', $studentParams) }}">Ficha do aluno</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Boletim</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Boletim escolar</h1>
            <p>Consulta parcial da vida escolar, com notas por período e frequência registrada na chamada.</p></div>
        <div class="acoes-titulo">
            <a class="botao secundario" href="{{ route('school.students.assessment-records.index', [...$studentParams, 'matricula' => $enrollment->id]) }}">Parecer e transferências</a>
            <button class="botao" type="button" data-action="print-report-card">Imprimir boletim A4</button>
        </div>
    </div>

    @include('academics.partials.report-publication-navigation')
    <section class="folha boletim-folha" aria-labelledby="titulo-boletim">
        <div class="folha-corpo so-impressao"><x-documento.timbre :municipality="$municipality" :school-name="$school->name" :school-inep="$school->inep_code" /></div>
        <div class="folha-cabecalho">
            <div><span class="contexto so-tela">Secretaria Municipal de Educação</span>
                <h2 id="titulo-boletim">Prévia (não publicada) · Boletim parcial do ano letivo {{ $enrollment->schoolYear->year }}</h2>
                <p class="so-tela">{{ $municipality->legal_name }}. {{ $school->name }}.</p>
            </div>
        </div>
        <div class="folha-corpo">
            <dl class="boletim-identificacao">
                <div><dt>Aluno</dt><dd>{{ $student->full_name }}</dd></div>
                <div><dt>Turma</dt><dd>{{ $enrollment->schoolClass?->name ?? 'Não informada' }}</dd></div>
                <div><dt>Ano letivo</dt><dd>{{ $enrollment->schoolYear->year }}</dd></div>
                @if (\App\Academics\AssessmentCalculation::numeric($data['policy']))
                    <div><dt>Média de referência</dt><dd>{{ \App\Academics\AssessmentCalculation::display($data['minimum'], $data['policy'], true) }}</dd></div>
                @endif
            </dl>
            @if (\App\Academics\AssessmentCalculation::numeric($data['policy']))
            <p class="texto-ajuda">A média por componente considera apenas os períodos com notas lançadas. @unless($data['policy']['compatible']) Política versão {{ $data['policy']['version'] }}; escala {{ $data['policy']['maximum'] }}; fórmula {{ $data['policy']['formula'] === 'weighted' ? 'ponderada' : 'aritmética' }}. @endunless Sem nota não significa zero. As informações não indicam aprovação ou reprovação final.</p>
            @else
                <p class="texto-ajuda">Avaliação descritiva ou por conceito, conforme a política da etapa. Na educação infantil não há avaliação com finalidade de promoção ou retenção.</p>
            @endif
        </div>

        @if (\App\Academics\AssessmentCalculation::numeric($data['policy']))
        <div class="rolagem boletim-rolagem">
            <table class="tabela boletim-tabela">
                <thead>
                    <tr><th scope="col">Componente curricular</th>
                        @foreach ($data['periods'] as $period)
                            <th scope="col">{{ $period->number }}º {{ $period->kind }}<small>{{ $period->closed_at ? 'Fechado' : 'Aberto' }}</small></th>
                        @endforeach
                        <th scope="col">Média parcial</th><th scope="col">Situação parcial</th>
                        @isset($data['component_frequency'])<th scope="col">Frequência complementar</th>@endisset
                    </tr>
                </thead>
                <tbody>
                    @foreach ($data['rows'] as $row)
                        <tr>
                            <th scope="row">{{ $row['component']->name }}</th>
                            @foreach ($data['periods'] as $period)
                                <td class="numero">{{ ($row['marks'][$period->id] ?? null) === null ? '-' : \App\Academics\AssessmentCalculation::display($row['marks'][$period->id], $data['policy'], $row['calculation']['details'][$period->number]['instrumentMean'] !== null || $row['calculation']['details'][$period->number]['recovery'] !== null) }}</td>
                            @endforeach
                            <td class="numero {{ $row['below'] ? 'boletim-abaixo' : '' }}">{{ $row['mean'] === null ? '-' : \App\Academics\AssessmentCalculation::display($row['mean'], $data['policy'], true) }}</td>
                            <td class="{{ $row['below'] ? 'boletim-abaixo' : '' }}">{{ $row['status'] }}
                                @if ($row['calculation']['annualRecovery'] !== null)<small>Recuperação final aplicada</small>@endif
                            </td>
                            @isset($data['component_frequency'])<td>{{ \App\Academics\ComponentAttendance::display($data['component_frequency'][$row['component']->id] ?? []) }}</td>@endisset
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @endif
        @isset($data['component_frequency'])
            <div class="folha-corpo"><p class="texto-ajuda">Frequência complementar por componente no período acumulado. Não substitui a frequência diária oficial.</p>
                @unless(\App\Academics\AssessmentCalculation::numeric($data['policy']))@include('academics.partials.component-frequency', ['frequency' => $data['component_frequency']])@endunless
            </div>
        @endisset
        @if (\App\Academics\AssessmentProvenance::hasOpinion($data['policy']))
            <div class="folha-corpo boletim-pareceres">
                <h3>Parecer descritivo por período</h3>
                @foreach ($data['periods'] as $period)
                    @php($opinion = $data['descriptive']->get($period->id))
                    <h4>{{ $period->number }}º {{ $period->kind }}</h4>
                    <p class="parecer-texto">{{ $opinion?->opinion ?? 'Ainda não registrado.' }}</p>
                    @if ($opinion)<small>{{ $opinion->reviewed_at ? 'Revisado pela coordenação' : 'Registrado pelo professor' }} · {{ $opinion->created_at->format('d/m/Y') }}</small>@endif
                @endforeach
            </div>
        @endif
        @if ($data['internalTransfers']->isNotEmpty() || $data['externalTransfers']->isNotEmpty())
            <div class="folha-corpo boletim-pareceres">
                <h3>Notas recebidas em transferência</h3>
                <p class="texto-ajuda">Registros de origem preservados, apresentados separadamente das notas da matrícula atual. Sem conversão ou composição automática da média.</p>
                @foreach ($data['internalTransfers'] as $origin)
                    <h4>{{ $origin['school'] }} · {{ $origin['class'] }} · transferência em {{ \Illuminate\Support\Carbon::parse($origin['date'])->format('d/m/Y') }}</h4>
                    @foreach ($origin['data']['rows'] as $row)
                        @if (collect($row['marks'])->contains(fn ($mark) => $mark !== null))
                            <p><strong>{{ $row['component']->name }}</strong> · escala {{ $origin['data']['policy']['maximum'] }}:
                                @foreach ($origin['data']['periods'] as $period)
                                    @if ($row['marks'][$period->id] !== null)
                                        {{ $period->number }}º {{ $period->kind }}: {{ \App\Academics\AssessmentCalculation::display($row['marks'][$period->id], $origin['data']['policy'], true) }};
                                    @endif
                                @endforeach
                            </p>
                        @endif
                    @endforeach
                    @include('academics.partials.external-assessments-print', ['records' => $origin['data']['externalTransfers']])
                @endforeach
                @include('academics.partials.external-assessments-print', ['records' => $data['externalTransfers']])
            </div>
        @endif
        <div class="folha-corpo">
            <div class="boletim-resumo">
                <p><strong>Frequência anual registrada:</strong>
                    @if ($data['frequency'] === null)
                        Ainda não há chamadas registradas.
                    @else
                        {{ number_format($data['frequency'], 1, ',', '.') }}% ({{ $data['present'] }} presenças em {{ $data['sessions'] }} registros)
                    @endif
                </p>
                @if ($data['openPeriods']->isNotEmpty())
                    <p><strong>Períodos ainda abertos:</strong>
                        {{ $data['openPeriods']->map(fn ($p) => $p->number.'º '.$p->kind)->implode(', ') }}.
                    </p>
                @else
                    <p>Todos os períodos avaliativos foram fechados. A situação oficial da matrícula depende das etapas posteriores de avaliação.</p>
                @endif
            </div>
            <p class="boletim-rodape">Prévia não publicada, emitida em {{ today()->format('d/m/Y') }}. Uso interno e da família.</p>
        </div>
        <div class="folha-corpo so-impressao"><x-documento.rodape :municipality="$municipality" :school="$school" /></div>
    </section>

    <script src="{{ asset('js/boletim-imprimir.js') }}" defer></script>
@endsection
