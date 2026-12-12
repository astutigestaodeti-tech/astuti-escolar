@extends('layouts.municipal')

@section('title', 'Conferência da primeira infância')

@section('content')
    @php
        $params = ['municipio' => $municipality->slug, 'ficha' => $referral->id];
        $version = $history->first()->version;
        $statuses = \App\PrimeiraInfancia\Records::STATUSES;
    @endphp
    <div class="folha-titulo"><div><span class="contexto">{{ $referral->protocol }}</span><h1>Conferência da ficha</h1><p>{{ $statuses[$history->first()->new_status] }}. Confirme a identidade antes de decidir.</p></div></div>
    @if (session('status'))
        <div class="status-sucesso" role="status">{{ session('status') }}</div>
    @endif
    @if (session('pi_error'))
        <div class="status-erro" role="alert">{{ session('pi_error') }}</div>
    @endif
    <section class="folha">
        <div class="folha-cabecalho"><h2>Ficha de identificação e encaminhamento</h2></div>
        <div class="folha-corpo">
            <p><strong>Criança:</strong> {{ $identity['nome_crianca'] }}. <strong>Nascimento:</strong> {{ \Carbon\Carbon::parse($identity['data_nascimento'])->format('d/m/Y') }}.</p>
            <p><strong>Faixa:</strong> {{ $referral->age_band === 'creche' ? 'Creche (0 a 3 anos)' : 'Pré-escola (4 e 5 anos)' }}.</p>
            <p><strong>Responsável:</strong> {{ $identity['responsavel'] ?: 'Não informado' }}. <strong>Telefone:</strong> {{ $identity['telefone'] ?: 'Não informado' }}.</p>
            <p><strong>Território:</strong> {{ \App\PrimeiraInfancia\Intake::territoryLabel($referral->territory) }}. <strong>Endereço:</strong> {{ $identity['endereco'] ?: 'Não informado' }}.</p>
            <p><strong>NIS:</strong> {{ $referral->nis_hmac === null ? 'Não informado' : 'Informado e protegido' }}. <strong>Situação relatada:</strong> {{ \App\PrimeiraInfancia\Intake::REASONS[$referral->reported_reason] }} {{ $identity['outra_situacao'] ?? '' }}.</p>
            <p>{{ $referral->age_band === 'creche' ? 'Creche depende da manifestação da família.' : 'Pré-escola é obrigatória. A Educação deve verificar e assegurar o acesso.' }}</p>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Sugestões do cruzamento</h2><p>Pontuação de evidências, não probabilidade estatística. Nenhuma sugestão altera a matrícula ou a fila.</p></div></div>
        <div class="folha-corpo">
            <form method="POST" action="{{ route('primeira-infancia.refresh', $params) }}">
                @csrf
                <button class="botao secundario" type="submit">Atualizar cruzamento</button>
            </form>
            @foreach ($suggestions as $suggestion)
                <div style="border-top:1px solid var(--borda, #ddd);padding:16px 0;display:grid;gap:10px">
                    @if ($suggestion->kind === 'none')
                        <p><strong>Não encontrado - a verificar.</strong> A ausência de correspondência não confirma ausência de matrícula.</p>
                    @else
                        <p><strong>{{ $suggestion->confidence === 'high' ? ($suggestion->kind === 'waitlist' ? 'Já existe pedido na fila de espera - conferir' : 'Encontrado com alta confiança') : 'Possível correspondência - conferir' }}</strong> ({{ $suggestion->score }}/100)</p>
                        @if ($suggestion->name !== null)
                            <p>{{ $suggestion->name }} | Nascimento: {{ $suggestion->birth ? \Carbon\Carbon::parse($suggestion->birth)->format('d/m/Y') : 'Não informado' }} | Responsável: {{ $suggestion->guardian ?: 'Não informado' }}</p>
                            @if ($suggestion->school)<p>Unidade: {{ $suggestion->school }}</p>@endif
                            @if ($suggestion->queue_protocol)<p>Protocolo da fila: {{ $suggestion->queue_protocol }}</p>@endif
                        @else
                            <p>Registro não disponível. Atualize o cruzamento antes de confirmar.</p>
                        @endif
                        <ul>
                            @foreach ($suggestion->criteria as $criterion)
                                <li>{{ \App\PrimeiraInfancia\Matcher::LABELS[$criterion] ?? 'Conferência adicional' }}</li>
                            @endforeach
                        </ul>
                        @if ($suggestion->name !== null)
                            <form method="POST" action="{{ route('primeira-infancia.decide', $params) }}" style="display:grid;gap:8px;max-width:600px">
                                @csrf
                                <input type="hidden" name="version" value="{{ $version }}">
                                <input type="hidden" name="suggestion" value="{{ $suggestion->id }}">
                                <input type="hidden" name="status" value="{{ $suggestion->kind === 'waitlist' ? 'solicitacao_ja_registrada' : ($suggestion->enrollment_id !== null ? 'matriculada' : 'situacao_nao_confirmada') }}">
                                <label><input type="checkbox" name="human_confirmed" value="1"> Conferi pessoalmente que é a mesma criança e a situação apresentada.</label>
                                <div style="display:flex;flex-wrap:wrap;gap:8px">
                                    <button class="botao" name="decision" value="confirm">Confirmar</button>
                                    <button class="botao secundario" name="decision" value="reject">Não é esta criança</button>
                                </div>
                            </form>
                        @endif
                    @endif
                </div>
            @endforeach
            <form method="POST" action="{{ route('primeira-infancia.decide', $params) }}" style="margin-top:12px">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <button class="botao secundario" name="decision" value="pending">Marcar a verificar</button>
            </form>
            <form method="POST" action="{{ route('primeira-infancia.decide', $params) }}" style="display:grid;gap:8px;margin-top:20px;max-width:600px">
                @csrf
                <input type="hidden" name="version" value="{{ $version }}">
                <input type="hidden" name="status" value="sem_matricula_identificada">
                <label><input type="checkbox" name="human_confirmed" value="1" required> Conferi os registros educacionais e não identifiquei matrícula. Sei que isso não confirma não frequência.</label>
                <button class="botao secundario" name="decision" value="confirm">Registrar sem matrícula identificada</button>
            </form>
        </div>
    </section>
    @include('primeira-infancia.followup')
    <section class="folha">
        <div class="folha-cabecalho"><h2>Histórico de situação</h2></div>
        <div class="rolagem">
            <table class="tabela">
                <thead><tr><th>Versão</th><th>Situação anterior</th><th>Nova situação</th><th>Data da conferência</th></tr></thead>
                <tbody>
                    @foreach ($history as $entry)
                        <tr><td>{{ $entry->version }}</td><td>{{ $statuses[$entry->previous_status] ?? '-' }}</td><td>{{ $statuses[$entry->new_status] }}</td><td>{{ \Carbon\Carbon::parse($entry->recorded_at)->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Histórico</h2><p>Registros em ordem cronológica, com nome, Secretaria e horário de Brasília. Novos registros preservam o anterior; não há edição ou exclusão.</p></div></div>
        <div class="rolagem">
            <table class="tabela">
                <thead><tr><th>Registro</th><th>Evento</th><th>Informação</th><th>Funcionário / Secretaria</th><th>Data e hora</th><th>Registro anterior</th></tr></thead>
                <tbody>
                    @php
                        $byId = collect($events)->keyBy('id');
                    @endphp
                    @forelse ($events as $event)
                        <tr>
                            <td>{{ $event->sequence }}</td>
                            <td>{{ \App\PrimeiraInfancia\History::EVENTS[$event->event_type] }}</td>
                            <td>{{ $event->detail }} @if ($event->source_version) (versão {{ $event->source_version }}) @endif</td>
                            <td>{{ $event->actor_name }} / {{ \App\PrimeiraInfancia\History::sector($event->sector) }}</td>
                            <td>{{ \App\PrimeiraInfancia\History::dateTime($event->recorded_at) }}</td>
                            <td>{{ $event->previous_event_id ? ($byId[$event->previous_event_id]->sequence ?? '-') : '-' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6">Autoria histórica anterior a esta versão do módulo não registrada.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <a class="botao secundario" href="{{ route('primeira-infancia.batch', ['municipio' => $municipality->slug, 'lote' => $referral->batch_id]) }}">Voltar ao lote</a>
@endsection
