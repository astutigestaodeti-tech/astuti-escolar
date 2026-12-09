<form method="POST" action="{{ route('school.students.aee.session', $row['params']) }}" class="apoio-form apoio-subform">
    @csrf
    <input type="hidden" name="oferta" value="{{ $session['offerId'] }}">
    <input type="hidden" name="dia" value="{{ $day }}">
    <input type="hidden" name="resultado" value="{{ $outcome }}">
    @if ($session['session'] !== null)<input type="hidden" name="anterior" value="{{ $session['session']['id'] }}">@endif
    <h4>{{ $outcome === 1 ? 'Registrar realização' : 'Registrar cancelamento' }}</h4>
    @if ($outcome === 1)
        <label>Presença individual na sessão do AEE <select class="entrada" name="presenca" required><option value="">Selecione</option>@foreach ($presences as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
    @else
        <label>Motivo de cancelamento <select class="entrada" name="cancelamento" required><option value="">Selecione</option>@foreach ($reasons as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
        <p>Cancelamento não registra presença nem falta curricular. Não complemente o motivo com texto livre.</p>
    @endif
    <label>Observação pedagógica opcional (até 250 caracteres) <input class="entrada" type="text" name="observacao" minlength="3" maxlength="250" autocomplete="off" value="{{ ($session['session']['outcome_code'] ?? null) === $outcome ? ($session['session']['pedagogical_note'] ?? '') : '' }}"></label>
    <label class="apoio-confirmacao"><input type="checkbox" name="confirmacao" value="1" required> Confirmo o resultado informado, sem alterar a frequência curricular.</label>
    <div class="acoes-linha"><button type="submit" class="botao">{{ $outcome === 1 ? 'Registrar realização' : 'Registrar cancelamento' }}</button></div>
</form>
