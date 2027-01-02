@php
    $target = match (true) {
        $instrument === null => $kind,
        $kind === 'instrument_recovery' => 'recovery:'.$instrument->id,
        default => 'instrument:'.$instrument->id,
    };
    $previous = $latest->get($target);
@endphp
<form method="POST" action="{{ $action }}" class="politica-avaliacao-form">
    @csrf
    @foreach ($selection as $field => $value)<input type="hidden" name="{{ $field }}" value="{{ $value }}">@endforeach
    <input type="hidden" name="policy_id" value="{{ $policy['id'] }}">
    <input type="hidden" name="kind" value="{{ $kind }}">
    @if ($instrument)<input type="hidden" name="instrument_id" value="{{ $instrument->id }}">@endif
    <div class="politica-avaliacao-grid">
        @if ($kind === 'instrument_definition')
            <label class="rotulo" for="nome-{{ $key }}">Nome
                <input class="entrada" id="nome-{{ $key }}" name="name" required maxlength="120" value="{{ $instrument?->name }}">
            </label>
            <label class="rotulo" for="peso-{{ $key }}">Peso
                <input class="entrada" type="number" id="peso-{{ $key }}" name="weight" min="0.01" max="1000" step="0.01" required value="{{ $instrument?->weight ?? 1 }}">
            </label>
            <label class="rotulo" for="tipo-{{ $key }}">Tipo da avaliação
                <select class="entrada" id="tipo-{{ $key }}" name="tipo">
                    @foreach (\App\Models\Tenant\AssessmentInstrument::TYPES as $valor => $rotulo)
                        <option value="{{ $valor }}" @selected(($instrument?->instrument_type ?? 'prova') === $valor)>{{ $rotulo }}</option>
                    @endforeach
                </select>
            </label>
            <label class="rotulo" for="ativo-{{ $key }}">Situação
                <select class="entrada" id="ativo-{{ $key }}" name="ativo">
                    <option value="1" @selected($instrument?->active !== false)>Ativa (entra na média)</option>
                    <option value="0" @selected($instrument?->active === false)>Inativa (fora da média, notas guardadas)</option>
                </select>
            </label>
        @else
            <input type="hidden" name="revision" value="{{ $previous?->revision ?? 0 }}">
            <label class="rotulo" for="nota-{{ $key }}">Nota (vazio para retirar do cálculo)
                <input class="entrada" id="nota-{{ $key }}" name="grade" inputmode="decimal" maxlength="6" value="{{ $previous?->grade === null ? '' : number_format((float) $previous->grade, $policy['decimals'], ',', '') }}">
            </label>
            @if ($kind === 'instrument')
                <label class="rotulo" for="situacao-{{ $key }}">Situação do aluno
                    <select class="entrada" id="situacao-{{ $key }}" name="situacao">
                        @foreach (\App\Models\Tenant\AssessmentAttempt::STUDENT_STATUSES as $valor => $rotulo)
                            <option value="{{ $valor }}" @selected(($previous?->student_status ?? 'normal') === $valor)>{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        @endif
        @if ($kind === 'instrument')
            <input type="hidden" name="data" value="{{ $instrument->assessment_date->toDateString() }}">
        @else
            <label class="rotulo" for="data-{{ $key }}">Data
                <input class="entrada" type="date" id="data-{{ $key }}" name="data" min="{{ $kind === 'instrument_recovery' ? $instrument->assessment_date->toDateString() : $period->starts_on->toDateString() }}" max="{{ $date }}" value="{{ $kind === 'instrument_recovery' ? ($previous?->assessment_date?->toDateString() ?? $date) : ($instrument?->assessment_date?->toDateString() ?? $date) }}" required>
            </label>
        @endif
    </div>
    @if ($window['closed'])
        <label class="rotulo" for="motivo-{{ $key }}">Motivo da correção
            <textarea class="entrada" id="motivo-{{ $key }}" name="motivo" minlength="10" maxlength="500" rows="2" required></textarea>
        </label>
    @endif
    <div class="formulario-acoes"><button class="botao" type="submit">{{ $label }}</button></div>
</form>
