@extends('layouts.municipal')

@section('title', 'Gestão do diário offline')

@section('trilha')
    <span aria-current="page">Diário offline</span>
@endsection

@section('content')
    @php($params = ['municipio' => $municipality->slug])
    <div class="folha-titulo">
        <div><span class="contexto">Gestão do diário</span><h1>Diário offline</h1><p>{{ $school?->name ?? ($manager ? 'Rede municipal' : 'Direção escolar') }}</p></div>
        @if ($school)
            <a class="botao secundario" href="{{ route('diary.management.index', $params) }}">Voltar ao painel</a>
        @endif
    </div>
    @if ($schools->isNotEmpty())
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Minhas escolas</h2></div></div>
            <div class="folha-corpo">
                @foreach ($schools as $unit)
                    <p><a href="{{ route('diary.management.school', [...$params, 'escola' => $unit->id]) }}">{{ $unit->name }}</a></p>
                @endforeach
            </div>
        </section>
    @endif
    @if ($manager)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Validade offline</h2></div></div>
            <div class="folha-corpo">
                <p>De 24 a 168 horas, padrão de 72 horas. A mudança vale apenas para novas habilitações. Exige segundo fator recente.</p>
                <form method="post" action="{{ route('diary.management.policy', $params) }}">
                    @csrf
                    <div class="diario-painel-campo"><label for="offline-hours">Horas de autorização</label>
                        <input class="entrada" id="offline-hours" name="hours" type="number" min="24" max="168" required value="{{ old('hours', $municipality->diary_offline_hours) }}">
                    </div>
                    <p><button type="submit" class="botao">Salvar validade</button></p>
                </form>
            </div>
        </section>
    @endif
    @if ($devices !== null)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Aparelhos</h2></div></div>
            <div class="folha-corpo">
                <p>Este painel mostra apenas o que o servidor conhece. Chamadas ainda no aparelho, sem envio, não podem ser vistas aqui. A revogação só chega quando o aparelho volta à internet.</p>
                @forelse ($devices as $device)
                    <article class="diario-painel-item">
                        <h3>{{ $device->name }}</h3>
                        <p>Professor: {{ $names->get($device->user_id, 'Conta não localizada') }}</p>
                        <p>Habilitação: {{ $device->created_at->format('d/m/Y H:i') }} | Validade: {{ $device->offline_valid_until->format('d/m/Y H:i') }}</p>
                        <p>Última sincronização: {{ $device->last_synced_at?->format('d/m/Y H:i') ?? 'Nenhuma' }} | Situação: {{ $device->revoked_at ? 'Revogado' : ($device->offline_valid_until->isPast() ? 'Vencido' : 'Habilitado') }}</p>
                        @if (!$device->revoked_at)
                            <form method="post" action="{{ $school ? route('diary.management.revoke-school', [...$params, 'escola' => $school->id, 'aparelho' => $device->id]) : route('diary.management.revoke-network', [...$params, 'aparelho' => $device->id]) }}">
                                @csrf
                                <div class="diario-painel-campo">
                                    <label for="revogar-{{ $device->id }}">Motivo da revogação (10 a 500 caracteres)</label>
                                    <textarea class="entrada" id="revogar-{{ $device->id }}" name="motivo" minlength="10" maxlength="500" rows="2" required></textarea>
                                </div>
                                <p><button class="botao secundario" type="submit">Revogar aparelho</button></p>
                            </form>
                        @endif
                    </article>
                @empty
                    <p>Nenhum aparelho encontrado.</p>
                @endforelse
                {{ $devices->withQueryString()->links() }}
            </div>
        </section>
    @endif
    @if ($operations !== null)
        <section class="folha">
            <div class="folha-cabecalho"><div><h2>Conferência de chamadas</h2></div></div>
            <div class="folha-corpo">
                @forelse ($operations as $operation)
                    <article class="diario-painel-item">
                        <h3>{{ $classes->get($operation->school_class_id, 'Turma') }} | {{ $operation->attendance_date->format('d/m/Y') }}</h3>
                        <p>Professor: {{ $names->get($operation->user_id, 'Conta não localizada') }}</p>
                        <p>{{ match ($operation->result_code) { 'version_conflict' => 'A chamada foi alterada no servidor', 'roster_conflict' => 'A lista de matrículas divergiu', default => 'Divergência' } }}</p>
                        @if ($operation->status === 'review')
                            <p><a class="botao" href="{{ route('diary.management.review', [...$params, 'escola' => $school->id, 'operacao' => $operation->operation_id]) }}">Conferir operação</a></p>
                        @else
                            <p>{{ $operation->status === 'resolved_applied' ? 'Resolvida aplicada' : 'Resolvida descartada' }} em {{ $operation->resolved_at?->format('d/m/Y H:i') }} por {{ $names->get($operation->resolved_by, 'Conta não localizada') }}.</p>
                        @endif
                    </article>
                @empty
                    <p>Nenhuma operação em conferência.</p>
                @endforelse
                {{ $operations->withQueryString()->links() }}
            </div>
        </section>
    @endif
@endsection
