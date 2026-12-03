<div class="paginacao-acoes">
    @if ($paginator->onFirstPage())
        <span class="paginacao-inativa" aria-disabled="true">Anterior</span>
    @else
        <a class="botao secundario" rel="prev" href="{{ $paginator->previousPageUrl() }}"><x-icon name="voltar" :size="16" /> Anterior</a>
    @endif
    @if ($paginator->hasMorePages())
        <a class="botao secundario" rel="next" href="{{ $paginator->nextPageUrl() }}">Próxima <x-icon name="seta" :size="16" /></a>
    @else
        <span class="paginacao-inativa" aria-disabled="true">Próxima</span>
    @endif
</div>
