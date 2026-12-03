@if ($paginator->hasPages())
    <nav class="paginacao" aria-label="{{ $rotulo ?? 'Páginas de resultados' }}">
        <span class="paginacao-resumo">Página {{ $paginator->currentPage() }} de {{ $paginator->lastPage() }}</span>
        @include('pagination.acoes')
    </nav>
@endif
