    @php
        $diasSemana = ['domingo', 'segunda-feira', 'terça-feira', 'quarta-feira', 'quinta-feira', 'sexta-feira', 'sábado'];
    @endphp
    <div class="cardapio-semana">
    @forelse ($rows as $row)
        @php
            $dataDia = \Illuminate\Support\Carbon::parse($row['dia']);
        @endphp
        <section class="cardapio-dia-cartao {{ $row['dia'] === $today ? 'hoje' : '' }}" aria-labelledby="dia-{{ $row['dia'] }}">
            <header class="cardapio-dia-cabecalho">
                <h2 id="dia-{{ $row['dia'] }}"><span class="dia-semana">{{ ucfirst($diasSemana[$dataDia->dayOfWeek]) }}</span> <span class="dia-data">{{ $dataDia->format('d/m/Y') }}</span></h2>
                @if ($row['dia'] === $today)<span class="etiqueta-hoje">Hoje</span>@endif
            </header>
            @forelse ($row['refeicoes'] as $meal)
                <article class="cardapio-row">
                    <h3>{{ $meals[$meal['meal_code']] }}</h3>
                    <p class="cardapio-rotulo">Planejado</p><ul class="cardapio-itens">@foreach ($meal['previsto'] as $item)<li>{{ $item['name'] }} <span class="ficha">ficha técnica, revisão {{ $item['revision'] }}</span> @if ($item['exception_id'])<span class="etiqueta-troca">troca nesta escola</span>@endif</li>@endforeach</ul>
                    @if ($school)
                        @if ($meal['servido'] === null)<p class="cardapio-situacao pendente">A cozinha ainda não confirmou o que foi servido.</p>
                        @else<p class="cardapio-situacao confirmado">Servido, confirmado pela cozinha:</p><ul class="cardapio-itens">@foreach ($meal['servido'] as $item)<li>{{ $item['name'] }} <span class="ficha">ficha técnica, revisão {{ $item['revision'] }}</span> @if ($item['exception_id'])<span class="etiqueta-troca">troca nesta escola</span>@endif</li>@endforeach</ul>@endif
                    @else<p class="cardapio-situacao">Na visão da rede, o que cada escola serviu fica na tela Execução das refeições.</p>@endif
                    @if ($canException && $meal['servido'] === null && $row['dia'] >= $today)
                        <form method="POST" action="{{ route('school.meals.versioned.exception', $params) }}" class="cardapio-form cardapio-controles">
                            @csrf<input type="hidden" name="versao" value="{{ $row['menu_version_id'] }}"><input type="hidden" name="dia" value="{{ $row['dia'] }}"><input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                            <h4>Trocar uma preparação nesta escola</h4>
                            <label>Preparação que sai <select class="entrada" name="posicao" required><option value="">Selecione</option>@foreach ($meal['previsto'] as $item)@if ($item['exception_id'] === null)<option value="{{ $item['position'] }}">{{ $item['name'] }}</option>@endif @endforeach</select></label>
                            <label>Preparação que entra <select class="entrada" name="ficha" required><option value="">Selecione</option>@foreach ($recipes as $recipe)<option value="{{ $recipe->id }}">{{ $recipe->name }} (revisão {{ $recipe->revision }})</option>@endforeach</select></label>
                            <label>Motivo <select class="entrada" name="motivo" required><option value="">Selecione</option>@foreach ($reasons as $code => $reason)<option value="{{ $code }}">{{ $reason }}</option>@endforeach</select></label>
                            <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a troca por uma preparação já aprovada pela nutricionista responsável.</label>
                            <div class="formulario-acoes"><button class="botao secundario" type="submit">Registrar a troca</button></div>
                        </form>
                    @endif
                    @if ($canConfirm && $meal['servido'] === null && $row['dia'] <= $today)
                        <form method="POST" action="{{ route('school.meals.versioned.confirm', $params) }}" class="cardapio-form cardapio-controles">
                            @csrf<input type="hidden" name="versao" value="{{ $row['menu_version_id'] }}"><input type="hidden" name="dia" value="{{ $row['dia'] }}"><input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                            @foreach ($meal['previsto'] as $item)<input type="hidden" name="fichas[]" value="{{ $item['recipe_id'] }}">@endforeach
                            <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo que as preparações planejadas acima foram servidas. Não é preciso informar quantidades.</label>
                            <div class="formulario-acoes"><button class="botao" type="submit"><x-icon name="conferir" :size="16" /> Confirmar o que foi servido</button></div>
                        </form>
                    @endif
                </article>
            @empty<p class="vazio">Ainda não há cardápio publicado para esta etapa nesta data.</p>@endforelse
        </section>
    @empty<section class="folha"><div class="folha-corpo"><p>Nenhum ano letivo disponível.</p></div></section>@endforelse
    </div>
