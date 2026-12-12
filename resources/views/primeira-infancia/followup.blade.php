@php
    $methods = \App\PrimeiraInfancia\Followup::METHODS;
    $results = \App\PrimeiraInfancia\Followup::RESULTS;
    $actions = \App\PrimeiraInfancia\Followup::ACTIONS;
@endphp
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Contatos e providências</h2><p>Registre cada tentativa separadamente. Não inclua dados de saúde, diagnósticos, renda ou documentos.</p></div></div>
    <div class="folha-corpo">
        <form method="POST" action="{{ route('primeira-infancia.contact', $params) }}" style="display:grid;gap:12px;max-width:680px" autocomplete="off">
            @csrf
            <label>Data do contato <input name="contacted_on" value="{{ today('America/Sao_Paulo')->format('d/m/Y') }}" maxlength="10" required></label>
            <label>Forma <select name="method" required><option value="">Selecione</option>@foreach ($methods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
            <label>Resultado <select name="result" required><option value="">Selecione</option>@foreach ($results as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
            <label>Providência <select name="action" required>@foreach ($actions as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
            <label>Unidade indicada (se houver) <select name="school_id"><option value="">Não indicada</option>@foreach ($schools as $school)<option value="{{ $school->id }}">{{ $school->name }}</option>@endforeach</select></label>
            <label>Observação curta (opcional, até 300 caracteres) <textarea name="observation" maxlength="300" rows="3"></textarea></label>
            <div><button class="botao" type="submit">Registrar contato</button></div>
        </form>
    </div>
    <div class="rolagem">
        <table class="tabela">
            <thead><tr><th>Versão</th><th>Data</th><th>Forma</th><th>Resultado</th><th>Providência</th><th>Unidade</th><th>Observação</th><th>Registrado por</th></tr></thead>
            <tbody>
                @forelse ($contacts as $contact)
                    @php
                        $author = collect($events)->first(fn ($event) => $event->event_type === 'contact' && (int) $event->source_version === (int) $contact->version);
                    @endphp
                    <tr><td>{{ $contact->version }}</td><td>{{ \Carbon\Carbon::parse($contact->contacted_on)->format('d/m/Y') }}</td><td>{{ $methods[$contact->method] }}</td><td>{{ $results[$contact->result] }}</td><td>{{ $actions[$contact->action] }}</td><td>{{ $contact->school_name ?? '-' }}</td><td>{{ $contact->observation ?: '-' }}</td><td>{{ $author?->actor_name ?? 'Autoria histórica não registrada' }} @if ($author) / {{ \App\PrimeiraInfancia\History::sector($author->sector) }} / {{ \App\PrimeiraInfancia\History::dateTime($author->recorded_at) }} @endif</td></tr>
                @empty <tr><td colspan="8">Nenhum contato registrado.</td></tr> @endforelse
            </tbody>
        </table>
    </div>
</section>
<section class="folha">
    <div class="folha-cabecalho"><h2>Demanda por vaga</h2></div>
    <div class="folha-corpo">
        @if ($queueLink)
            <p>Pedido vinculado: <a href="{{ route('waitlist.show', ['municipio' => $municipality->slug, 'pedido' => $queueLink->id]) }}">{{ $queueLink->protocol }}</a>. {{ $queueLink->deleted_at ? 'Pedido arquivado' : (\App\Models\Tenant\WaitlistRequest::STATUSES[$queueLink->status] ?? 'A conferir') }}.</p>
        @elseif ($queueEligible)
            <p>A criança foi conferida como sem matrícula identificada. A família deve solicitar a vaga; não há prioridade automática pelo Cadastro Único.</p>
            <a class="botao" href="{{ route('primeira-infancia.queue.create', $params) }}">Registrar solicitação na lista de espera</a>
        @else
            <p>Confira primeiro a situação escolar. Se já existir um pedido, confirme a correspondência em vez de duplicá-lo.</p>
        @endif
    </div>
</section>
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Devolutiva e impressos</h2><p>Impressão sem envio automático. Somente a devolutiva confirmada fica disponível à conta do CadÚnico que encaminhou a ficha.</p></div></div>
    <div class="folha-corpo" style="display:grid;gap:12px">
        <p><a class="botao secundario" href="{{ route('primeira-infancia.print.referral', $params + ['tipo' => 'encaminhamento']) }}">Anexo I - Ficha de encaminhamento</a></p>
        @if ($feedback)
            <p>Última devolutiva: versão {{ $feedback->version }}, {{ \Carbon\Carbon::parse($feedback->recorded_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }} - {{ $feedback->snapshot['status'] }}. Responsável: {{ $feedback->snapshot['responsible'] }} / {{ \App\PrimeiraInfancia\History::sector($feedback->snapshot['sector'] ?? 'education') }}.</p>
            <p><a class="botao secundario" href="{{ route('primeira-infancia.print.referral', $params + ['tipo' => 'devolutiva']) }}">Anexo II - Imprimir devolutiva registrada</a></p>
        @endif
        <form method="POST" action="{{ route('primeira-infancia.feedback', $params) }}" style="display:grid;gap:10px">
            @csrf
            <input type="hidden" name="status_version" value="{{ $version }}">
            <input type="hidden" name="contact_version" value="{{ $contacts[0]->version ?? 0 }}">
            <input type="hidden" name="feedback_version" value="{{ $feedback->version ?? 0 }}">
            @php
                $selectedSituation = $feedback?->snapshot['school_situation'] ?? \App\PrimeiraInfancia\Followup::schoolSituation($history->first()->new_status);
                if ($feedback && (int) $feedback->status_version !== (int) $version) {
                    $selectedSituation = \App\PrimeiraInfancia\Followup::schoolSituation($history->first()->new_status);
                }
                $selectedActions = $feedback?->snapshot['actions'] ?? [];
                $selectedResult = $feedback?->snapshot['result'] ?? '';
                $selectedSchool = $feedback?->snapshot['school_id'] ?? null;
            @endphp
            <fieldset style="display:grid;gap:8px">
                <legend>Situação escolar</legend>
                @foreach (\App\PrimeiraInfancia\Followup::SCHOOL_SITUATIONS as $key => $label)
                    <label><input type="radio" name="school_situation" value="{{ $key }}" @checked($selectedSituation === $key) required> {{ $label }}</label>
                @endforeach
                <p>A rede privada é informada pela Educação, sem cruzamento automático.</p>
            </fieldset>
            <fieldset style="display:grid;gap:8px">
                <legend>Providências (marque todas as aplicáveis)</legend>
                @foreach (\App\PrimeiraInfancia\Followup::FEEDBACK_ACTIONS as $key => $label)
                    <label><input type="checkbox" name="feedback_actions[]" value="{{ $key }}" @checked(in_array($key, $selectedActions, true))> {{ $label }}</label>
                @endforeach
            </fieldset>
            <fieldset style="display:grid;gap:8px">
                <legend>Resultado</legend>
                @foreach (\App\PrimeiraInfancia\Followup::FEEDBACK_RESULTS as $key => $label)
                    <label><input type="radio" name="feedback_result" value="{{ $key }}" @checked($selectedResult === $key) required> {{ $label }}</label>
                @endforeach
                <label>Descrição de Outro (somente se selecionado) <input name="result_other" maxlength="200" value="{{ $feedback?->snapshot['result_other'] ?? '' }}"></label>
            </fieldset>
            <label>Unidade / demanda (unidade escolar, se aplicável)
                <select name="feedback_school_id"><option value="">Não indicada / outra unidade</option>
                    @foreach ($schools as $school)
                        <option value="{{ $school->id }}" @selected($selectedSchool === $school->id)>{{ $school->name }}</option>
                    @endforeach
                </select>
            </label>
            <label>Outra unidade ou demanda (opcional) <input name="unit_text" maxlength="120" value="{{ $selectedSchool === null ? ($feedback?->snapshot['unit'] ?? '') : '' }}"></label>
            <label>Observações da devolutiva (até 300 caracteres; somente o que pode ser compartilhado) <textarea name="feedback_observation" rows="3" maxlength="300">{{ $feedback?->snapshot['observation'] ?? '' }}</textarea></label>
            <p>Responsável: {{ auth()->user()->name }} / Educação. A data e a hora serão registradas pelo sistema.</p>
            <p>Situação: {{ $statuses[$history->first()->new_status] }}. Último contato: {{ isset($contacts[0]) ? $results[$contacts[0]->result].' / '.$actions[$contacts[0]->action] : 'Não registrado' }}.</p>
            <label><input type="checkbox" name="confirmed" value="1" required> Conferi as opções, a unidade e as observações desta devolutiva para compartilhar com a Assistência Social.</label>
            <div><button class="botao" type="submit">Registrar devolutiva</button></div>
        </form>
    </div>
</section>
