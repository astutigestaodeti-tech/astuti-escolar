{{--
    Fim de lista impressa: "Total: N alunos" e, antes, os filtros aplicados. Só aparece no papel.
    Quando a tabela tem filtro na própria tela, o total é recontado na hora de imprimir (lista-viva.js).
--}}
@props(['total', 'singular', 'plural', 'filtros' => []])
@php
    $filtros = array_filter($filtros, fn ($valor) => filled($valor));
@endphp
<div class="lista-impressa-resumo so-impressao">
    @if ($filtros !== [])
        <p class="lista-impressa-filtros">Filtros: @foreach ($filtros as $rotulo => $valor){{ $rotulo }}: {{ $valor }}@if (! $loop->last); @endif @endforeach.</p>
    @endif
    <p class="lista-impressa-total" data-total-lista data-singular="{{ $singular }}" data-plural="{{ $plural }}">Total: {{ number_format($total, 0, ',', '.') }} {{ $total === 1 ? $singular : $plural }}.</p>
</div>
