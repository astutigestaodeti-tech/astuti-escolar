<form method="POST" action="{{ route('school.students.aee.offer', $params) }}" class="apoio-form">
    @csrf
    @if ($offer !== null)<input type="hidden" name="anterior" value="{{ $offer['id'] }}">@endif
    <label>Professor AEE <select class="entrada" name="professor" required>
        <option value="">Selecione</option>
        @foreach ($teachers as $teacher)
            <option value="{{ $teacher->id }}" @selected(($offer['staff_member_id'] ?? null) === $teacher->id)>{{ $teacher->full_name }}</option>
        @endforeach
    </select></label>
    @if ($teachers === [])<p class="apoio-pendencia">Nenhum professor ativo cadastrado nesta escola. Isso não impede atendimento.</p>@endif
    <div class="apoio-grade">
        <label>Espaço <select class="entrada" name="espaco" required><option value="">Selecione</option>@foreach ($spaces as $code => $label)<option value="{{ $code }}" @selected(($offer['space_code'] ?? null) === $code)>{{ $label }}</option>@endforeach</select></label>
        <label>Dia da semana <select class="entrada" name="dia_semana" required><option value="">Selecione</option>@foreach ($days as $code => $label)<option value="{{ $code }}" @selected(($offer['weekday'] ?? null) === $code)>{{ $label }}</option>@endforeach</select></label>
        <label>Horário inicial (HH:MM) <input class="entrada" name="hora_inicio" type="text" inputmode="text" placeholder="08:00" maxlength="5" pattern="([01][0-9]|2[0-3]):[0-5][0-9]" value="{{ $offer['startClock'] ?? '' }}" required></label>
        <label>Horário final (HH:MM) <input class="entrada" name="hora_fim" type="text" inputmode="text" placeholder="09:00" maxlength="5" pattern="([01][0-9]|2[0-3]):[0-5][0-9]|24:00" value="{{ $offer['endClock'] ?? '' }}" required></label>
        <label>Início da vigência <input class="entrada" type="date" name="inicio" min="{{ max($start, $offer['valid_from'] ?? $start) }}" value="{{ max($day, $start, $offer['valid_from'] ?? $start) }}" required></label>
        <label>Fim exclusivo da vigência <input class="entrada" type="date" name="fim" value="{{ $offer['valid_until'] ?? '' }}" required></label>
    </div>
    <p>O fim é exclusivo. Confirme a designação do professor e a compatibilidade dos horários e espaços; o cadastro não comprova formação específica em AEE.</p>
    <div class="acoes-linha"><button type="submit" class="botao">{{ $offer === null ? 'Registrar oferta' : 'Registrar nova versão da oferta' }}</button></div>
</form>
