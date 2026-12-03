@if ($paginator->hasPages())
    <nav class="paginacao" aria-label="{{ $rotulo ?? 'Páginas de resultados' }}">
        <span class="paginacao-resumo">Página {{ $paginator->currentPage() }}</span>
        @include('pagination.acoes')
    </nav>
@endif
