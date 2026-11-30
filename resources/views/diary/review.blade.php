@extends('layouts.municipal')

@section('title', 'Conferir chamada offline')

@section('trilha')
    <span aria-current="page">Conferência de chamada offline</span>
@endsection

@section('content')
    @php($params = ['municipio' => $municipality->slug, 'escola' => $school->id])
    @php($labels = ['present' => 'Presente', 'absent' => 'Falta', 'justified' => 'Justificada'])
    <div class="folha-titulo">
        <div><span class="contexto">{{ $school->name }}</span><h1>Conferir chamada offline</h1><p>{{ $class->name }} | {{ $operation->attendance_date->format('d/m/Y') }} | Professor: {{ $teacher ?? 'Conta não localizada' }}</p></div>
        <a class="botao secundario" href="{{ route('diary.management.school', $params) }}">Voltar ao painel</a>
    </div>
    <section class="folha">
        <div class="folha-cabecalho"><div><h2>Marcações recebidas e chamada atual</h2></div></div>
        <div class="folha-corpo">
            <p>{{ $operation->result_code === 'roster_conflict' ? 'A lista de matrículas divergiu.' : 'A chamada foi alterada no servidor.' }} Confira antes de aplicar. A resolução exige motivo e segundo fator recente.</p>
            <form method="post" action="{{ route('diary.management.resolve', [...$params, 'operacao' => $operation->operation_id]) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $session?->version ?? 0 }}">
                @forelse ($rows as $row)
                    <article class="diario-painel-item">
                        <h3>{{ $row['name'] }}</h3>
                        <p>Recebida: <strong>{{ $labels[$row['offline']] ?? 'Sem marcação' }}</strong> | Atual: <strong>{{ $labels[$row['current']] ?? 'Sem marcação' }}</strong></p>
                        @if ($row['selectable'])
                            <label><input type="checkbox" name="students[]" value="{{ $row['id'] }}"> Aplicar marcação recebida</label>
                        @else
                            <p>Sem marcação recebida válida para aplicar.</p>
                        @endif
                    </article>
                @empty
                    <p>Sem marcações disponíveis. A operação pode ser descartada com motivo.</p>
                @endforelse
                <div class="diario-painel-campo">
                    <label for="motivo">Motivo da resolução (10 a 500 caracteres)</label>
                    <textarea class="entrada" name="motivo" id="motivo" required minlength="10" maxlength="500" rows="3">{{ old('motivo') }}</textarea>
                </div>
                <p>Aplicar parcialmente preserva as marcações atuais não selecionadas. Depois de resolver, as marcações recebidas são apagadas do registro de conferência.</p>
                <div class="diario-conferencia-acoes" role="group" aria-label="Resolver operação">
                    <button type="submit" class="botao" name="decision" value="all">Aplicar todas</button>
                    <button type="submit" class="botao secundario" name="decision" value="partial">Aplicar selecionadas</button>
                    <button type="submit" class="botao secundario" name="decision" value="discard">Descartar operação</button>
                </div>
            </form>
        </div>
    </section>
@endsection
