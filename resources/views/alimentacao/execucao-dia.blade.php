@extends('alimentacao.execucao-base')
@section('titulo', 'Execução das refeições - dia')
@section('registro')
<section class="folha"><div class="folha-corpo">
    <h2>{{ $categories[$category] }}</h2>
    <p>Aqui a cozinha registra as porções do dia (planejadas, produzidas, servidas e sobras), não o número de alunos que comeram. Campo em branco quer dizer "não informado", e não zero. Registrar as quantidades não substitui a confirmação do que foi servido, feita no Cardápio da semana.</p>
    @include('alimentacao.execucao-alunos-jornada', ['grupo' => $alunosJornada[$school->id][$category] ?? [], 'categoriaAlunos' => $category])
    <p>As porções e a cobertura do registro das refeições são independentes da quantidade de alunos.</p>
</div></section>
@forelse ($execution['refeicoes'] ?? [] as $meal)
    @php
        $current = $meal['atual'];
        $details = $recipes->get($meal['meal_code']);
        $fields = ['previsto' => ['Previstas', 'planned_portions'], 'produzido' => ['Produzidas', 'produced_portions'], 'servido' => ['Servidas', 'served_portions'], 'sobras' => ['Sobras', 'leftover_portions']];
    @endphp
    <section class="folha"><div class="folha-corpo">
        <h2>{{ $meals[$meal['meal_code']] }} - {{ $states[$meal['estado']] }}</h2>
        <p class="cardapio-rotulo">Planejado</p>
        <ul>@foreach ($details['previsto'] ?? [] as $item)<li>{{ $item['name'] }} <span class="ficha">ficha técnica, revisão {{ $item['revision'] }}</span> @if ($item['exception_id'])<span class="etiqueta-troca">troca nesta escola</span>@endif</li>@endforeach</ul>
        @if ($meal['confirmacao_tecnica_id'] !== null)
            <p class="cardapio-situacao confirmado">Servido, confirmado pela cozinha:</p>
            <ul>@foreach ($details['servido'] ?? [] as $item)<li>{{ $item['name'] }} <span class="ficha">ficha técnica, revisão {{ $item['revision'] }}</span></li>@endforeach</ul>
            @if ($meal['confirmacao_tecnica_sem_execucao_servida'])<p class="cardapio-situacao">A confirmação diz o que foi servido, mas não registra as quantidades de porções.</p>@endif
        @else
            <p class="cardapio-situacao pendente">A cozinha ainda não confirmou o que foi servido.</p>
        @endif
        @if ($current)
            <p>Revisão {{ $current['revision'] }} | Registro em {{ \Illuminate\Support\Carbon::parse($current['recorded_at'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</p>
            @if ($current['reason_code'] !== null)<p>Motivo: {{ ($zeroReasons + $cancelReasons)[$current['reason_code']] }}</p>@endif
            @if ($current['revision_reason_code'] !== null)<p>Motivo da revisão: {{ $revisionReasons[$current['revision_reason_code']] }}</p>@endif
        @endif
        <dl class="execucao-quantidades">
            @foreach ($fields as [$label, $field])<div><dt>{{ $label }}</dt><dd>{{ $current[$field] ?? 'Não informado' }}</dd></div>@endforeach
        </dl>
        @if ($canWrite)
            <form method="POST" action="{{ route($current ? 'school.meals.execution.revise' : 'school.meals.execution.store', $params) }}" class="cardapio-form execucao-controles">
                @csrf
                <input type="hidden" name="versao" value="{{ $execution['menu_version_id'] }}">
                <input type="hidden" name="dia" value="{{ $day }}">
                <input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                <h3>{{ $current ? 'Registrar revisão' : 'Registrar execução' }}</h3>
                @if ($current)
                    <input type="hidden" name="anterior" value="{{ $current['id'] }}">
                    <label>Motivo da revisão <select class="entrada" name="motivo_revisao" required><option value="">Selecione</option>@foreach ($revisionReasons as $code => $label)<option value="{{ $code }}">{{ $label }}</option>@endforeach</select></label>
                @endif
                <label>Situação <select class="entrada" name="estado" required><option value="">Selecione</option>@foreach ($states as $code => $label)@if ($code !== 'not_recorded')<option value="{{ $code }}" @selected($meal['estado'] === $code) @disabled($code === 'served' && $meal['confirmacao_tecnica_id'] === null)>{{ $label }}</option>@endif @endforeach</select></label>
                <p>Previsto: somente previstas. Produzido: produção positiva, sem servidas ou sobras. Servido: servidas positivas e versão técnica confirmada. Zero: servidas igual a 0 e motivo de zero. Cancelado: motivo de cancelamento, sem produção, servidas ou sobras. Deixe em branco os campos não aplicáveis; sobras exigem produção informada.</p>
                <div class="execucao-campos">@foreach ($fields as $name => [$label, $field])<label>Porções {{ mb_strtolower($label) }} <input class="entrada" type="number" name="{{ $name }}" min="0" max="1000000" step="1" value="{{ $current[$field] ?? '' }}"></label>@endforeach</div>
                <label>Versão servida (somente situação Servido) <select class="entrada" name="versao_servida"><option value="">Não se aplica</option>@if ($meal['confirmacao_tecnica_id'] !== null)<option value="{{ $meal['confirmacao_tecnica_id'] }}" @selected(($current['served_version_id'] ?? null) === $meal['confirmacao_tecnica_id'])>Confirmação técnica desta refeição</option>@endif</select></label>
                <label>Motivo de zero ou cancelamento <select class="entrada" name="motivo"><option value="">Não se aplica</option><optgroup label="Zero">@foreach ($zeroReasons as $code => $label)<option value="{{ $code }}" @selected((int) ($current['reason_code'] ?? 0) === $code)>{{ $label }}</option>@endforeach</optgroup><optgroup label="Cancelamento">@foreach ($cancelReasons as $code => $label)<option value="{{ $code }}" @selected((int) ($current['reason_code'] ?? 0) === $code)>{{ $label }}</option>@endforeach</optgroup></select></label>
                <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo pessoalmente a situação e as quantidades informadas, sem registrar consumo nominal.</label>
                <div class="formulario-acoes"><button class="botao" type="submit">{{ $current ? 'Salvar revisão' : 'Salvar registro' }}</button></div>
            </form>
        @endif
        @if ($meal['historico'] !== [])
            <details class="execucao-controles"><summary>Histórico imutável ({{ count($meal['historico']) }})</summary>
                @foreach ($meal['historico'] as $fact)
                    <article class="cardapio-row">
                        <h3>Revisão {{ $fact['revision'] }} - {{ $states[$fact['status']] }}</h3>
                        <p>{{ \Illuminate\Support\Carbon::parse($fact['recorded_at'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</p>
                        <dl class="execucao-quantidades">@foreach ($fields as [$label, $field])<div><dt>{{ $label }}</dt><dd>{{ $fact[$field] ?? 'Não informado' }}</dd></div>@endforeach</dl>
                        @if ($fact['reason_code'] !== null)<p>Motivo: {{ ($zeroReasons + $cancelReasons)[$fact['reason_code']] }}</p>@endif
                        @if ($fact['revision_reason_code'] !== null)<p>Motivo da revisão: {{ $revisionReasons[$fact['revision_reason_code']] }}</p>@endif
                        @if ($fact['served_version_id'])<p>Versão servida: {{ $fact['served_version_id'] }}</p>@endif
                    </article>
                @endforeach
            </details>
        @endif
    </div></section>
@empty
    <section class="folha"><div class="folha-corpo"><p class="vazio">Não há refeição no cardápio desta etapa nesta data.</p></div></section>
@endforelse
@endsection
