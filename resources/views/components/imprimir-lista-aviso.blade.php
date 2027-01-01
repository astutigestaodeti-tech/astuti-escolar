{{-- Na aba aberta por "Imprimir lista": chama a impressão e avisa quando a lista passou do limite. --}}
@props(['paginador', 'limite' => 1000])
@if (request()->boolean('imprimir'))
    <div data-imprimir-ao-abrir hidden></div>
    @if ($paginador->total() > $paginador->count())
        <p class="nota" role="note">Impressão com os primeiros {{ number_format($limite, 0, ',', '.') }} de {{ number_format($paginador->total(), 0, ',', '.') }} registros. Refine a busca para imprimir o restante.</p>
    @endif
@endif
