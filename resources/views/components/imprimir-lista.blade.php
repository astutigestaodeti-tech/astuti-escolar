{{--
    Botão "Imprimir lista" do padrão das telas. Sem "completa", imprime o que está na tela
    (respeita o filtro da própria tabela). Com "completa", abre a lista inteira da busca atual,
    sem paginação, na mesma aba: a página chama a impressão e, ao terminar, volta para a lista.
--}}
@props(['completa' => false])
@if ($completa)
    <a class="botao secundario so-tela" href="{{ request()->fullUrlWithQuery(['imprimir' => 1, 'page' => null]) }}" data-imprimir-completa>
        <x-icon name="imprimir" :size="16" /> Imprimir lista
    </a>
@else
    <button type="button" class="botao secundario so-tela" data-imprimir-lista>
        <x-icon name="imprimir" :size="16" /> Imprimir lista
    </button>
@endif
