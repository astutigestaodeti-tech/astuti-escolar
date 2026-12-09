<form class="cardapio-form" method="POST" action="{{ route('meals.versioned.menu.save', $params) }}" data-cardapio-editor="menu">
    @csrf
    @if ($head ?? null)
        <input type="hidden" name="anterior" value="{{ $head['id'] }}">
        <input type="hidden" name="ano" value="{{ $head['school_year_id'] }}">
        <input type="hidden" name="categoria" value="{{ $head['category_code'] }}">
        <input type="hidden" name="fim" value="{{ $head['valid_until'] }}">
        <p>Categoria: {{ $categories[$head['category_code']] }}. Término exclusivo: {{ \Illuminate\Support\Carbon::parse($head['valid_until'])->format('d/m/Y') }}.</p>
    @else
        <label>Ano letivo <select class="entrada" name="ano" required><option value="">Selecione</option>@foreach ($years as $year)<option value="{{ $year->id }}">{{ $year->year }}</option>@endforeach</select></label>
        <label>Etapa/modalidade <select class="entrada" name="categoria" required>@foreach ($categories as $code => $name)<option value="{{ $code }}">{{ $name }}</option>@endforeach</select></label>
        <label>Término exclusivo <input class="entrada" type="date" name="fim" required></label>
    @endif
    <label>Início de vigência <input class="entrada" type="date" name="inicio" min="{{ $today }}" value="{{ $head['valid_from'] ?? $today }}" required></label>
    <p>Na revisão, mantenha o término, ano e categoria. A nova publicação só pode iniciar depois da publicação anterior; inclua todas as refeições pretendidas no novo período, sem herança automática.</p>
    <input type="hidden" name="payload" data-payload>
    <h3>Refeições por data</h3>
    <div class="cardapio-items" data-items>
        @foreach ($head['slots'] ?? [['day' => $today, 'meal' => 2, 'recipes' => ['']]] as $slot)
            @include('alimentacao.cardapio-refeicao')
        @endforeach
    </div>
    <template data-row-template>@include('alimentacao.cardapio-refeicao', ['slot' => ['day' => $today, 'meal' => 2, 'recipes' => ['']]])</template>
    <div class="alimentacao-links"><button type="button" class="botao secundario" data-add-row>Adicionar refeição</button><button type="submit" class="botao" data-save disabled>Salvar nova versão em rascunho</button></div>
    <p role="alert" data-editor-error hidden></p>
    <noscript><p>Ative JavaScript para montar as refeições.</p></noscript>
</form>
