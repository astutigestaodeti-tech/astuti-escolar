<label>Próxima ação <select class="entrada" name="acao" required>
    <option value="">Selecione</option>
    @foreach ($actions as $code => $label)
        <option value="{{ $code }}" @selected((int) ($plan['next_action_code'] ?? 0) === $code)>{{ $label }}</option>
    @endforeach
</select></label>
<label>Prazo interno <input class="entrada" type="date" name="prazo" min="{{ $minDue }}" max="{{ $maxDue }}" value="{{ isset($plan['due_on']) && $plan['due_on'] >= $minDue && $plan['due_on'] <= $maxDue ? $plan['due_on'] : $minDue }}" required></label>
<p>De 1 a 30 dias corridos. Não adie providências urgentes por causa deste prazo.</p>
