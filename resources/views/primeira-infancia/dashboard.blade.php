@php
    $statusLabels = \App\PrimeiraInfancia\Records::STATUSES;
    $ageLabels = ['creche' => 'Creche (0 a 3)', 'pre_escola' => 'Pré-escola (4 e 5)'];
    $filters = $dashboard['filters'];
@endphp
<section class="folha">
    <div class="folha-cabecalho"><div><h2>Acompanhamento das crianças</h2><p>Pré-escola: matrícula obrigatória, sem matrícula automática. Contagens das fichas em retenção conforme os filtros.</p></div></div>
    <div class="folha-corpo" style="display:grid;gap:16px">
        <form method="GET" action="{{ route('primeira-infancia.index', ['municipio' => $municipality->slug]) }}" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end">
            <label>Lote <select name="batch_id"><option value="">Todos</option>
                @foreach ($dashboard['batches'] as $item)
                    <option value="{{ $item->id }}" @selected(($filters['batch_id'] ?? '') === $item->id)>{{ \Carbon\Carbon::parse($item->reference_month)->format('m/Y') }} - {{ \Carbon\Carbon::parse($item->received_on ?? $item->sent_on)->format('d/m/Y') }} ({{ substr($item->id, 0, 8) }})</option>
                @endforeach
            </select></label>
            <label>Situação <select name="status"><option value="">Todas</option>
                @foreach (array_diff_key($statusLabels, ['matriculada_privada' => true]) as $key => $label)<option value="{{ $key }}" @selected(($filters['status'] ?? '') === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <label>Faixa <select name="age_band"><option value="">Todas</option>
                @foreach ($ageLabels as $key => $label)<option value="{{ $key }}" @selected(($filters['age_band'] ?? '') === $key)>{{ $label }}</option>@endforeach
            </select></label>
            <label>Território <select name="territory"><option value="">Todos</option>
                @foreach ($dashboard['territories'] as $key)<option value="{{ $key }}" @selected(($filters['territory'] ?? '') === $key)>{{ \App\PrimeiraInfancia\Intake::territoryLabel($key) }}</option>@endforeach
            </select></label>
            <button type="submit" class="botao">Filtrar</button>
            <a class="botao secundario" href="{{ route('primeira-infancia.index', ['municipio' => $municipality->slug]) }}">Limpar</a>
        </form>
        <h3>Por situação</h3>
        <div style="display:flex;flex-wrap:wrap;gap:16px">
            @foreach (array_diff_key($statusLabels, ['matriculada_privada' => true]) as $key => $label)
                <div><strong>{{ $dashboard['status'][$key] ?? 0 }}</strong> {{ $label }}</div>
            @endforeach
        </div>
        <h3>Por faixa</h3>
        <div style="display:flex;flex-wrap:wrap;gap:16px">
            @foreach ($ageLabels as $key => $label)
                <div><strong>{{ $dashboard['age'][$key] ?? 0 }}</strong> {{ $label }}</div>
            @endforeach
        </div>
        <h3>Por território</h3>
        <div style="display:flex;flex-wrap:wrap;gap:16px">
            @forelse ($dashboard['territory'] as $key => $total)
                <div><strong>{{ $total }}</strong> {{ \App\PrimeiraInfancia\Intake::territoryLabel($key) }}</div>
            @empty <p>Nenhuma ficha.</p> @endforelse
        </div>
    </div>
    <div class="rolagem">
        <table class="tabela">
            <thead><tr><th>Protocolo</th><th>Faixa</th><th>Território</th><th>Envio / recebimento</th><th>Situação</th><th>Prazos do lote</th><th>Prazo da devolutiva</th><th>Conferência</th></tr></thead>
            <tbody>
                @forelse ($dashboard['rows'] as $row)
                    @php
                        $deadline = \App\PrimeiraInfancia\Followup::deadline($row->feedback_due, \App\PrimeiraInfancia\Followup::feedbackCurrent($row));
                    @endphp
                    <tr>
                        <td>{{ $row->protocol }}</td>
                        <td>{{ $ageLabels[$row->age_band] }} @if ($row->age_band === 'pre_escola')<strong>Obrigatória</strong>@endif</td>
                        <td>{{ \App\PrimeiraInfancia\Intake::territoryLabel($row->territory) }}</td>
                        <td>{{ \Carbon\Carbon::parse($row->received_on ?? $row->sent_on)->format('d/m/Y') }}</td>
                        <td>{{ $statusLabels[$row->status] }}</td>
                        <td>Organização: {{ \Carbon\Carbon::parse($row->preparation_due)->format('d/m/Y') }} ({{ \App\PrimeiraInfancia\Followup::deadline($row->preparation_due) }}, execução não registrada). Envio: {{ \Carbon\Carbon::parse($row->sending_due)->format('d/m/Y') }} ({{ $row->sent_on ? 'Envio registrado' : \App\PrimeiraInfancia\Followup::deadline($row->sending_due) }})</td>
                        <td>{{ \Carbon\Carbon::parse($row->feedback_due)->format('d/m/Y') }} <strong @if ($deadline === 'Vencida') style="color:#a11" @elseif (str_starts_with($deadline, 'Vence')) style="color:#855500" @endif>{{ $deadline }}</strong></td>
                        <td><a href="{{ route('primeira-infancia.show', ['municipio' => $municipality->slug, 'ficha' => $row->id]) }}">Abrir ficha</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8">Nenhuma ficha corresponde aos filtros.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="folha-corpo">
        @include('primeira-infancia.pagination', ['pages' => $dashboard['rows']])
    </div>
</section>
