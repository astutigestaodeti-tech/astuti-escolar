@extends('layouts.municipal')

@section('title', 'Instrumentos e recuperação')
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'escola' => $school->id, 'turma' => $class->id];
    $selection = ['matricula' => $enrollment->id, 'periodo' => $period->id, 'componente' => $component->id];
    $action = route('school.classes.supplemental.store', $params);
    $current = $result['details'][$period->number];
    $date = min(today()->toDateString(), $period->ends_on->toDateString());
    $display = fn ($value) => \App\Academics\AssessmentCalculation::display($value === null ? null : (float) $value, $policy, true);
    $enabled = $numeric && ($policy['instruments'] || $policy['parallel_recovery'] || $policy['final_recovery']);
    $partialRecovery = $numeric && $policy['instruments'] && ($policy['partial_recovery'] ?? false);
@endphp

@section('trilha')
    <a href="{{ route('school.classes.grades.index', [...$params, 'periodo' => $period->id, 'componente' => $component->id]) }}">Notas da turma</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Instrumentos e recuperação</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Avaliação escolar</span><h1>Instrumentos e recuperação</h1>
            <p>{{ $class->name }} · {{ $component->name }} · {{ $period->number }}º {{ $period->kind }}</p></div>
        <a class="botao secundario" href="{{ route('school.classes.grades.index', [...$params, 'periodo' => $period->id, 'componente' => $component->id]) }}">Voltar às notas</a>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif

    <section class="folha" aria-labelledby="titulo-resumo-complementar">
        <div class="folha-cabecalho"><div><h2 id="titulo-resumo-complementar">{{ $enrollment->student->full_name }}</h2><p>Escala 0 a {{ $policy['maximum'] }} · {{ \App\Support\Plural::de($policy['decimals'], 'casa decimal', 'casas decimais') }} · {{ $period->closed_at ? 'Período fechado' : 'Período aberto' }}</p></div></div>
        <div class="folha-corpo">
            <dl class="boletim-identificacao">
                <div><dt>Nota consolidada original</dt><dd>{{ $display($current['consolidated']) }}</dd></div>
                <div><dt>Média dos instrumentos</dt><dd>{{ $display($current['instrumentMean']) }}</dd></div>
                <div><dt>Recuperação paralela vigente</dt><dd>{{ $display($current['recovery']) }}</dd></div>
                <div><dt>Nota efetiva do período</dt><dd>{{ $display($current['effective']) }}</dd></div>
                <div><dt>Média anual antes da recuperação final</dt><dd>{{ $display($result['annualOriginal']) }}</dd></div>
                <div><dt>Média anual calculada</dt><dd>{{ $display($result['mean']) }}</dd></div>
            </dl>
            <p class="texto-ajuda">Instrumentos ativos com nota compõem a média ponderada; o inativo fica fora da média, com as notas guardadas. Sem nenhum lançamento de instrumento, vale a nota consolidada. Ausência não é zero. A recuperação do período não substitui uma nota ausente; a de cada avaliação vale como segunda chamada para quem não compareceu. A última revisão de cada lançamento é vigente; as anteriores permanecem no histórico.</p>
            @if (! $enabled)<p class="texto-ajuda">A política da etapa não habilita lançamentos complementares.</p>@endif
            @include('academics.partials.launch-window')
            @if (! $canWrite)<p class="texto-ajuda">Consulta somente. O lançamento exige atribuição vigente ou direção/coordenação e ano aberto.</p>@endif
            @if ($window['closed'] && $canWrite)<p class="texto-ajuda">Correções exigem motivo e segundo fator recente. <a href="{{ route('two-factor.challenge') }}">Confirmar segundo fator</a>.</p>@endif
        </div>
    </section>

    @if ($policy['instruments'] || $instruments->isNotEmpty())
        <section class="folha notas-secao" aria-labelledby="titulo-instrumentos">
            <div class="folha-cabecalho"><div><h2 id="titulo-instrumentos">Instrumentos da etapa</h2><p>Uma definição é compartilhada pelas matrículas da mesma etapa, turma, período e componente.</p></div></div>
            <div class="folha-corpo politica-avaliacao-form">
                @foreach ($instruments as $instrument)
                    <div class="politica-avaliacao-form">
                        <h3>{{ $instrument->name }} · {{ \App\Models\Tenant\AssessmentInstrument::TYPES[$instrument->instrument_type] ?? 'Prova' }} · peso {{ number_format((float) $instrument->weight, 2, ',', '.') }}@if ($instrument->active === false) · <span class="selo">Inativa, fora da média</span>@endif</h3>
                        <p>Data: {{ $instrument->assessment_date->format('d/m/Y') }}. @php
                            $vigente = $latest->get('instrument:'.$instrument->id);
                        @endphp
                        Nota vigente: {{ in_array($vigente?->student_status, ['nao_compareceu', 'dispensado'], true) && ! ($partialRecovery && $vigente->student_status === 'nao_compareceu' && $latest->get('recovery:'.$instrument->id)?->grade !== null) ? \App\Models\Tenant\AssessmentAttempt::STUDENT_STATUSES[$vigente->student_status].' (fora da média)' : $display($vigente?->grade) }}.
                        @if ($partialRecovery && $latest->get('recovery:'.$instrument->id)?->grade !== null)
                            Recuperação: {{ $display($latest->get('recovery:'.$instrument->id)->grade) }}. Vale na média: {{ $display(app(\App\Academics\AssessmentCalculation::class)->instrumentGrade($latest, $instrument->id, $policy, $policy['recovery_rule'])) }}.
                        @endif</p>
                        @if ($canWrite && $numeric && $policy['instruments'])
                            @include('academics.partials.supplemental-form', ['kind' => 'instrument', 'instrument' => $instrument, 'key' => 'nota-'.$instrument->id, 'label' => 'Registrar nota do instrumento'])
                            @if ($partialRecovery && $vigente?->student_status !== 'dispensado')
                                <details @if ($latest->has('recovery:'.$instrument->id)) open @endif>
                                    <summary>Recuperação desta avaliação</summary>
                                    <p class="texto-ajuda">{{ $policy['recovery_rule'] === 'average' ? 'Vale a média entre a nota da avaliação e a da recuperação.' : 'Vale a maior nota entre a avaliação e a recuperação.' }} Quem não compareceu fica com a nota da recuperação.</p>
                                    @include('academics.partials.supplemental-form', ['kind' => 'instrument_recovery', 'instrument' => $instrument, 'key' => 'recuperacao-'.$instrument->id, 'label' => 'Registrar recuperação da avaliação'])
                                </details>
                            @endif
                            <details>
                                <summary>Editar definição do instrumento</summary>
                                @include('academics.partials.supplemental-form', ['kind' => 'instrument_definition', 'instrument' => $instrument, 'key' => 'editar-'.$instrument->id, 'label' => 'Salvar definição'])
                            </details>
                        @endif
                    </div>
                @endforeach
                @if ($canWrite && $numeric && $policy['instruments'])
                    <h3>Novo instrumento</h3>
                    @include('academics.partials.supplemental-form', ['kind' => 'instrument_definition', 'instrument' => null, 'key' => 'novo', 'label' => 'Cadastrar instrumento'])
                @elseif ($instruments->isEmpty())
                    <p>Nenhum instrumento registrado.</p>
                @endif
            </div>
        </section>
    @endif

    @if ($policy['parallel_recovery'] || $policy['final_recovery'])
        <section class="folha notas-secao" aria-labelledby="titulo-recuperacao">
            <div class="folha-cabecalho"><div><h2 id="titulo-recuperacao">Recuperação</h2><p>Regra: {{ $policy['recovery_rule'] === 'average' ? 'média entre original e recuperação' : 'maior entre original e recuperação' }}.</p></div></div>
            <div class="folha-corpo politica-avaliacao-form">
                @if ($policy['parallel_recovery'])
                    <h3>Paralela (período)</h3>
                    @if ($canWrite && $numeric)
                        @include('academics.partials.supplemental-form', ['kind' => 'parallel', 'instrument' => null, 'key' => 'paralela', 'label' => 'Registrar recuperação paralela'])
                    @endif
                @endif
                @if ($policy['final_recovery'])
                    <h3>Final (anual)</h3>
                    <p class="texto-ajuda">Registro no último período do calendário. A recuperação final compõe a média anual somente quando todos os períodos estiverem fechados.</p>
                    @if ($lastPeriod)
                        <p>Última nota de recuperação final: {{ $display($latest->get('final')?->grade) }}.</p>
                        @if ($canWrite && $numeric)
                            @include('academics.partials.supplemental-form', ['kind' => 'final', 'instrument' => null, 'key' => 'final', 'label' => 'Registrar recuperação final'])
                        @endif
                    @endif
                @endif
            </div>
        </section>
    @endif

    <section class="folha notas-secao" aria-labelledby="titulo-tentativas">
        <div class="folha-cabecalho"><div><h2 id="titulo-tentativas">Histórico dos lançamentos</h2><p>As revisões anteriores não são apagadas. Vazio retira o lançamento do cálculo.</p></div></div>
        <div class="folha-corpo">
            @forelse ($attempts->sortByDesc('created_at') as $attempt)
                <p><strong>{{ match ($attempt->kind) { 'instrument' => $instruments->firstWhere('id', $attempt->assessment_instrument_id)?->name ?? 'Instrumento', 'instrument_recovery' => 'Recuperação de '.($instruments->firstWhere('id', $attempt->assessment_instrument_id)?->name ?? 'avaliação'), 'parallel' => 'Recuperação paralela', default => 'Recuperação final' } }}</strong>
                    · revisão {{ $attempt->revision }} · {{ $attempt->assessment_date->format('d/m/Y') }} · {{ $display($attempt->grade) }}
                    @if ($latest->get($attempt->target_key)?->id === $attempt->id) (vigente) @endif
                    @if ($attempt->reason) · Correção justificada @endif
                </p>
            @empty
                <p>Nenhum lançamento registrado neste período.</p>
            @endforelse
        </div>
    </section>
@endsection
