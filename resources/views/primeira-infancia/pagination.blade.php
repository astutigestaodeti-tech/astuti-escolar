@if ($pages->hasPages())
    <nav class="paginacao" aria-label="Páginas da primeira infância">
        <span class="paginacao-resumo">Página {{ $pages->currentPage() }} de {{ $pages->lastPage() }}</span>
        <div class="paginacao-acoes">
            @if ($pages->onFirstPage())<span class="paginacao-inativa">Anterior</span>@else<a href="{{ $pages->previousPageUrl() }}">Anterior</a>@endif
            @if ($pages->hasMorePages())<a href="{{ $pages->nextPageUrl() }}">Próxima</a>@else<span class="paginacao-inativa">Próxima</span>@endif
        </div>
    </nav>
@endif
