<form class="cardapio-form" method="POST" action="{{ route('meals.versioned.recipe.save', $params) }}" data-cardapio-editor="recipe">
    @csrf
    @if ($head ?? null)<input type="hidden" name="anterior" value="{{ $head['id'] }}">@endif
    <label>Nome da preparação <input class="entrada" name="nome" maxlength="120" value="{{ $head['name'] ?? '' }}" required></label>
    <label>Modo de preparo (até 500 caracteres) <textarea class="entrada" name="preparo" maxlength="500" required>{{ $head['preparation'] ?? '' }}</textarea></label>
    <label>Rendimento em porções <input class="entrada" type="number" name="rendimento" min="1" max="100000" value="{{ $head['yield_portions'] ?? 1 }}" required></label>
    <input type="hidden" name="payload" data-payload>
    <h3>Ingredientes</h3>
    <p>Escolha o gênero cadastrado pela rede e informe o per capita em g ou ml, com até três casas decimais.</p>
    <div class="cardapio-items" data-items>
        @foreach ($head['ingredients'] ?? [['genre_id' => '', 'unit' => 'g', 'per_capita' => '']] as $item)
            @include('alimentacao.cardapio-ingrediente')
        @endforeach
    </div>
    <template data-row-template>@include('alimentacao.cardapio-ingrediente', ['item' => ['genre_id' => '', 'unit' => 'g', 'per_capita' => '']])</template>
    <div class="alimentacao-links"><button type="button" class="botao secundario" data-add-row>Adicionar ingrediente</button><button type="submit" class="botao" data-save disabled>Salvar nova versão em rascunho</button></div>
    <p role="alert" data-editor-error hidden></p>
    <noscript><p>Ative JavaScript para montar a lista de ingredientes.</p></noscript>
</form>
