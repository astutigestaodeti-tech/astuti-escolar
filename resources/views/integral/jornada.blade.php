<section id="jornada-comprovada" class="folha integral-secao integral-jornada-protegida" aria-labelledby="integral-jornada-titulo">
    <div class="folha-cabecalho">
        <div><h2 id="integral-jornada-titulo">Jornada comprovada</h2><p>Oferta cadastrada e vínculos no corte, com proteção de divulgação. Não substitui o retrato legado.</p></div>
    </div>
    <div class="folha-corpo">
        @if ($year)
            @php($urlJornada = $school ? route('integral.jornada.school', [...$params, 'escola' => $school->id]) : route('integral.jornada', $params))
            <form class="integral-filtros" action="{{ $urlJornada }}#jornada-comprovada" method="GET">
                <input type="hidden" name="ano" value="{{ $year->year }}">
                <label for="integral-corte-jornada">Data de referência
                    <input class="entrada" type="date" id="integral-corte-jornada" name="corte" value="{{ $corteJornada }}" required>
                </label>
                <button class="botao" type="submit">Consultar jornada comprovada</button>
            </form>
            <p class="texto-ajuda">A data de hoje é o padrão e a única que permite comprovar a jornada cadastrada. A consulta exige segundo fator recente.</p>
            @if ($jornada !== null)
                <div class="acoes-linha"><a class="botao secundario" href="{{ $urlJornada.'?'.http_build_query(['ano' => $year->year, 'corte' => $corteJornada, 'imprimir' => 1]) }}">Versão para impressão A4</a></div>
                @include('integral.jornada-data')
                @include('integral.jornada-operacional')
            @endif
        @else
            <p>Nenhum ano letivo cadastrado para esta consulta.</p>
        @endif
    </div>
</section>
