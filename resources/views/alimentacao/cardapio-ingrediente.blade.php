<div class="cardapio-row" data-row>
    <label>Gênero <select class="entrada" data-genre required><option value="">Selecione</option>@foreach ($genres as $genre)<option value="{{ $genre->id }}" @selected($genre->id === $item['genre_id'])>{{ $genre->name }}</option>@endforeach</select></label>
    <label>Unidade <select class="entrada" data-unit required><option value="g" @selected($item['unit'] === 'g')>g</option><option value="ml" @selected($item['unit'] === 'ml')>ml</option></select></label>
    <label>Per capita <input class="entrada" type="number" min="0.001" max="10000" step="0.001" value="{{ $item['per_capita'] }}" data-quantity required></label>
    <button class="botao secundario" type="button" data-remove-row>Remover ingrediente</button>
</div>
