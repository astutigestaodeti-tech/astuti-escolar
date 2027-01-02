@extends('layouts.municipal')

@section('title', 'Política de avaliação')
@section('body-class', 'pagina-notas')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/notas-boletim.css') }}?v={{ filemtime(public_path('css/notas-boletim.css')) }}">
@endpush

@php
    $params = ['municipio' => $municipality->slug, 'ano' => $year->id];
    $forms = ['numeric' => 'Numérica', 'concept' => 'Conceito', 'opinion' => 'Parecer', 'numeric_opinion' => 'Numérica com parecer'];
@endphp

@section('trilha')
    <a href="{{ route('academic.periods.index', $params) }}">Períodos avaliativos</a>
    <x-icon name="seta" :size="16" />
    <span aria-current="page">Política de avaliação</span>
@endsection

@section('content')
    <div class="folha-titulo">
        <div><span class="contexto">Configuração da rede</span><h1>Política de avaliação</h1>
            <p>Ano letivo {{ $year->year }}. Configuração por código Inep da etapa, sem inferir idade ou nome da turma.</p></div>
        <a class="botao secundario" href="{{ route('academic.periods.index', $params) }}">Períodos avaliativos</a>
    </div>
    @if (session('status'))<div class="status-sucesso" role="status">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="erro" role="alert"><ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul></div>@endif

    <section class="folha" aria-labelledby="titulo-politica">
        <div class="folha-cabecalho"><div><h2 id="titulo-politica">Grupo de etapa</h2>
            <p>{{ $policy['compatible'] ? 'Política compatível (padrão)' : 'Versão '.$policy['version'] }}. {{ $frozen ? 'Congelada após fechamento de período.' : 'Períodos ainda abertos.' }}</p></div></div>
        <div class="folha-corpo">
            <form class="notas-filtros" method="GET" action="{{ route('academic.assessment-policy.index', $params) }}">
                <label for="grupo">Grupo
                    <select id="grupo" name="grupo">
                        @foreach ($groups as $code => $label)<option value="{{ $code }}" @selected($group === $code)>{{ $label }}</option>@endforeach
                    </select>
                </label>
                <button class="botao secundario" type="submit">Consultar política</button>
            </form>
            <p class="texto-ajuda">Sem configuração, preserva-se a média e frequência de referência atuais. Em turmas multi, usa-se a etapa da matrícula. Sem código suficiente, mantém-se a política compatível.</p>
        </div>
    </section>
    <section class="folha notas-secao" aria-labelledby="titulo-config-politica">
        <div class="folha-cabecalho"><div><h2 id="titulo-config-politica">{{ $groups[$group] }}</h2><p>Gravar uma versão exige segundo fator recente.</p></div></div>
        <div class="folha-corpo">
            <form method="POST" action="{{ route('academic.assessment-policy.store', $params) }}" class="politica-avaliacao-form">
                @csrf
                <input type="hidden" name="stage_group" value="{{ $group }}">
                <input type="hidden" name="version" value="{{ $policy['version'] }}">
                <div class="politica-avaliacao-grid">
                    <label class="rotulo" for="forma">Forma de avaliação
                        <select class="entrada" id="forma" name="form">
                            @foreach ($forms as $code => $label)<option value="{{ $code }}" @selected(old('form', $policy['form']) === $code)>{{ $label }}</option>@endforeach
                        </select>
                    </label>
                    <label class="rotulo" for="maxima">Nota máxima
                        <select class="entrada" id="maxima" name="maximum">
                            @foreach ([10, 100] as $max)<option value="{{ $max }}" @selected((int) old('maximum', $policy['maximum']) === $max)>{{ $max }}</option>@endforeach
                        </select>
                    </label>
                    <label class="rotulo" for="casas">Casas decimais da nota
                        <select class="entrada" id="casas" name="decimals">
                            @foreach ([0, 1, 2] as $places)<option value="{{ $places }}" @selected((int) old('decimals', $policy['decimals']) === $places)>{{ $places }}</option>@endforeach
                        </select>
                    </label>
                    <label class="rotulo" for="minima">Média mínima
                        <input class="entrada" id="minima" name="minimum" type="number" step="0.01" min="0" max="100" required value="{{ old('minimum', $policy['minimum']) }}">
                    </label>
                    <label class="rotulo" for="frequencia-minima">Frequência mínima (%)
                        <input class="entrada" id="frequencia-minima" name="attendance_minimum" type="number" min="0" max="100" step="0.01" required value="{{ old('attendance_minimum', $policy['attendance_minimum']) }}">
                    </label>
                    <label class="rotulo" for="faltas-justificadas">Falta justificada na frequência
                        <select class="entrada" id="faltas-justificadas" name="justified_absences">
                            @foreach (\App\Academics\AssessmentCalculation::JUSTIFIED_ABSENCES as $valor => $rotulo)
                                <option value="{{ $valor }}" @selected(old('justified_absences', $policy['justified_absences'] ?? 'absence') === $valor)>{{ $rotulo }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="rotulo" for="formula">Fórmula da média
                        <select class="entrada" id="formula" name="formula">
                            <option value="arithmetic" @selected(old('formula', $policy['formula']) === 'arithmetic')>Aritmética</option>
                            <option value="weighted" @selected(old('formula', $policy['formula']) === 'weighted')>Ponderada</option>
                        </select>
                    </label>
                    <label class="rotulo" for="arredondamento">Arredondamento da média final
                        <select class="entrada" id="arredondamento" name="rounding">
                            <option value="none" @selected(old('rounding', $policy['rounding']) === 'none')>Nenhum</option>
                            <option value="tenth" @selected(old('rounding', $policy['rounding']) === 'tenth')>Décimo, a partir de 0,05</option>
                            <option value="half" @selected(old('rounding', $policy['rounding']) === 'half')>Meio ponto mais próximo</option>
                        </select>
                    </label>
                    <label class="rotulo" for="instrumentos">Instrumentos de avaliação
                        <select class="entrada" id="instrumentos" name="instruments">
                            <option value="0" @selected(! old('instruments', $policy['instruments']))>Somente nota consolidada</option>
                            <option value="1" @selected(old('instruments', $policy['instruments']))>Instrumentos com pesos</option>
                        </select>
                    </label>
                    @foreach (['partial_recovery' => 'Recuperação de cada avaliação parcial', 'parallel_recovery' => 'Recuperação paralela (por período)', 'final_recovery' => 'Recuperação final (anual)'] as $field => $label)
                        <label class="rotulo" for="{{ $field }}">{{ $label }}
                            <select class="entrada" id="{{ $field }}" name="{{ $field }}">
                                <option value="0" @selected(! old($field, $policy[$field] ?? false))>Desligada</option>
                                <option value="1" @selected(old($field, $policy[$field] ?? false))>Ligada</option>
                            </select>
                        </label>
                    @endforeach
                    <label class="rotulo" for="recovery-rule">Regra de substituição
                        <select class="entrada" id="recovery-rule" name="recovery_rule">
                            <option value="highest" @selected(old('recovery_rule', $policy['recovery_rule']) === 'highest')>Maior entre original e recuperação</option>
                            <option value="average" @selected(old('recovery_rule', $policy['recovery_rule']) === 'average')>Média entre original e recuperação</option>
                        </select>
                    </label>
                </div>
                <p class="texto-ajuda">Os pesos positivos só são usados na fórmula ponderada. Períodos sem nota não entram no divisor. A nota zero entra. Na política explícita, só a média final recebe o arredondamento escolhido.</p>
                <div class="politica-avaliacao-grid">
                    @foreach ($periods as $period)
                        <label class="rotulo" for="peso-{{ $period->number }}">Peso do {{ $period->number }}º {{ $period->kind }}
                            <input class="entrada" id="peso-{{ $period->number }}" type="number" min="0.01" max="1000" step="0.01" name="weights[]" value="{{ old('weights.'.($period->number - 1), $policy['weights'][$period->number - 1] ?? 1) }}">
                        </label>
                    @endforeach
                </div>
                <label class="rotulo" for="conceitos">Escala de conceitos (um por linha, na ordem definida pela rede)
                    <textarea class="entrada" id="conceitos" name="concepts_text" rows="4" maxlength="1000">{{ old('concepts_text', implode("\n", $policy['concepts'])) }}</textarea>
                </label>
                <p class="texto-ajuda">Conceitos e pareceres permanecem como configuração. Instrumentos e recuperação exigem forma numérica. As notas originais e todas as tentativas ficam preservadas; a última revisão é vigente.</p>
                @if ($frozen)
                    <label class="rotulo" for="motivo-recalculo">Motivo da nova versão
                        <textarea class="entrada" id="motivo-recalculo" name="reason" rows="3" minlength="10" maxlength="500" required>{{ old('reason') }}</textarea>
                    </label>
                    <label class="politica-avaliacao-check"><input type="checkbox" name="recalculate" value="1" required @checked(old('recalculate'))> Confirmo o recálculo explícito das médias com a nova política. Resultados confirmados exigirão revisão individual.</label>
                @endif
                <div class="formulario-acoes"><button class="botao" type="submit">{{ $frozen ? 'Registrar versão e recalcular' : 'Salvar política de avaliação' }}</button></div>
            </form>
        </div>
    </section>
    <section class="folha notas-secao" aria-labelledby="titulo-versoes">
        <div class="folha-cabecalho"><div><h2 id="titulo-versoes">Versões da política</h2><p>As versões anteriores são preservadas.</p></div></div>
        <div class="folha-corpo">
            @forelse ($history as $version)
                <p><strong>Versão {{ $version->version }}</strong> · {{ $version->created_at->format('d/m/Y H:i') }} · {{ $forms[$version->form] }} · Escala {{ $version->maximum }}. {{ $version->compatible ? 'Compatível congelada.' : ($version->recalculated ? 'Recálculo explícito.' : 'Configuração.') }}</p>
                @if ($version->reason)<p class="texto-ajuda">Motivo: {{ $version->reason }}</p>@endif
            @empty
                <p>Não há versão gravada. Política compatível implícita.</p>
            @endforelse
        </div>
    </section>
@endsection
