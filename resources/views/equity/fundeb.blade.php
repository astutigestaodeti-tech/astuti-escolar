<section id="fundeb-ponderadas" class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-fundeb-ponderadas">
    <div class="folha-cabecalho">
        <div>
            <h2 id="titulo-fundeb-ponderadas">Fundeb: matrículas ponderadas</h2>
            <p>Consulta de apoio interno à gestão municipal, independente dos demais filtros do painel.</p>
        </div>
    </div>
    <div class="folha-corpo">
        <form method="GET" action="{{ $url }}#fundeb-ponderadas" class="equidade-filtros">
            @foreach ($selection as $campo => $valor)
                <input type="hidden" name="{{ $campo }}" value="{{ $valor }}">
            @endforeach
            @if ($indicadores !== [])
                <input type="hidden" name="indicadores" value="1">
                <input type="hidden" name="ano_indicadores" value="{{ $anoIndicadores->year }}">
                <input type="hidden" name="referencia_indicadores" value="{{ $referenciaIndicadores }}">
                <input type="hidden" name="mes_indicadores" value="{{ $mesIndicadores }}">
            @endif
            <input type="hidden" name="fundeb" value="1">
            <label for="fundeb-exercicio">Exercício do Fundeb
                <select name="ano_fundeb" id="fundeb-exercicio">
                    @foreach ($exerciciosFundeb as $exercicio)
                        <option value="{{ $exercicio }}" @selected($anoFundeb === $exercicio)>{{ $exercicio }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="botao">Consultar Fundeb</button>
        </form>
        @if ($fundeb !== null)
            <div class="acoes-linha"><a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano_fundeb' => $anoFundeb, 'imprimir_fundeb' => 1]) }}">Versão Fundeb para impressão A4</a></div>
            @include('equity.fundeb-data')
        @else
            <p>{{ \App\Fundeb\MatriculasPonderadas::ROTULO }}</p>
        @endif
    </div>
</section>
