<div class="cardapio-row" data-row>
    <label>Data <input class="entrada" type="date" value="{{ $slot['day'] }}" data-day required></label>
    <label>Refeição <select class="entrada" data-meal required>@foreach ($meals as $code => $label)<option value="{{ $code }}" @selected($code === (int) $slot['meal'])>{{ $label }}</option>@endforeach</select></label>
    <div class="cardapio-items" data-preparations>
        @foreach ($slot['recipes'] as $selected)
            <div class="cardapio-preparacao" data-preparation>@include('alimentacao.cardapio-preparacao')<button class="botao secundario" type="button" data-remove-preparation>Remover preparação</button></div>
        @endforeach
    </div>
    <template data-preparation-template><div class="cardapio-preparacao" data-preparation>@include('alimentacao.cardapio-preparacao', ['selected' => ''])<button class="botao secundario" type="button" data-remove-preparation>Remover preparação</button></div></template>
    <div class="alimentacao-links"><button class="botao secundario" type="button" data-add-preparation>Adicionar preparação</button><button class="botao secundario" type="button" data-remove-row>Remover refeição</button></div>
</div>
