    @forelse ($rows as $row)
        <section class="folha cardapio-etapa"><div class="folha-corpo">
            <h2>{{ \Illuminate\Support\Carbon::parse($row['dia'])->format('d/m/Y') }}</h2>
            @forelse ($row['refeicoes'] as $meal)
                <article class="cardapio-row">
                    <h3>{{ $meals[$meal['meal_code']] }}</h3>
                    <p><strong>Previsto:</strong></p><ul>@foreach ($meal['previsto'] as $item)<li>{{ $item['name'] }} (ficha v{{ $item['revision'] }}) @if ($item['exception_id']) - substituição local @endif</li>@endforeach</ul>
                    @if ($school)
                        @if ($meal['servido'] === null)<p>Versão servida não confirmada.</p>
                        @else<p><strong>Versão servida confirmada:</strong></p><ul>@foreach ($meal['servido'] as $item)<li>{{ $item['name'] }} (ficha v{{ $item['revision'] }}) @if ($item['exception_id']) - substituição local @endif</li>@endforeach</ul>@endif
                    @else<p>Consulta central: execução por escola não apresentada.</p>@endif
                    @if ($canException && $meal['servido'] === null && $row['dia'] >= $today)
                        <form method="POST" action="{{ route('school.meals.versioned.exception', $params) }}" class="cardapio-form cardapio-controles">
                            @csrf<input type="hidden" name="versao" value="{{ $row['menu_version_id'] }}"><input type="hidden" name="dia" value="{{ $row['dia'] }}"><input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                            <h4>Registrar exceção local</h4>
                            <label>Preparação a substituir <select class="entrada" name="posicao" required><option value="">Selecione</option>@foreach ($meal['previsto'] as $item)@if ($item['exception_id'] === null)<option value="{{ $item['position'] }}">{{ $item['name'] }}</option>@endif @endforeach</select></label>
                            <label>Preparação substituta <select class="entrada" name="ficha" required><option value="">Selecione</option>@foreach ($recipes as $recipe)<option value="{{ $recipe->id }}">{{ $recipe->name }} - v{{ $recipe->revision }}</option>@endforeach</select></label>
                            <label>Motivo <select class="entrada" name="motivo" required><option value="">Selecione</option>@foreach ($reasons as $code => $reason)<option value="{{ $code }}">{{ $reason }}</option>@endforeach</select></label>
                            <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo a substituição local por ficha previamente validada pela RT.</label>
                            <div class="cozinha-acoes"><button type="submit">Registrar exceção local</button></div>
                        </form>
                    @endif
                    @if ($canConfirm && $meal['servido'] === null && $row['dia'] <= $today)
                        <form method="POST" action="{{ route('school.meals.versioned.confirm', $params) }}" class="cardapio-form cardapio-controles">
                            @csrf<input type="hidden" name="versao" value="{{ $row['menu_version_id'] }}"><input type="hidden" name="dia" value="{{ $row['dia'] }}"><input type="hidden" name="refeicao" value="{{ $meal['meal_code'] }}">
                            @foreach ($meal['previsto'] as $item)<input type="hidden" name="fichas[]" value="{{ $item['recipe_id'] }}">@endforeach
                            <label class="cardapio-check"><input type="checkbox" name="confirmacao" value="1" required> Confirmo que as preparações previstas acima foram efetivamente servidas, sem inferir quantidade.</label>
                            <div class="cozinha-acoes"><button type="submit">Confirmar versão servida</button></div>
                        </form>
                    @endif
                </article>
            @empty<p>Nenhuma oferta publicada registrada nesta categoria e data.</p>@endforelse
        </div></section>
    @empty<section class="folha"><div class="folha-corpo"><p>Nenhum ano letivo disponível.</p></div></section>@endforelse
