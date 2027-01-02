<section id="indicadores-equidade" class="folha equidade-secao equidade-indicadores-protegidos" aria-labelledby="titulo-indicadores-equidade">
    <div class="folha-cabecalho">
        <div>
            <h2 id="titulo-indicadores-equidade">Indicadores de equidade</h2>
            <p>{{ $manager ? 'Rede municipal' : 'Própria escola: '.$school->name }}. Dados do cadastro de hoje. Não é indicador oficial.</p>
        </div>
    </div>
    <div class="folha-corpo">
        @if ($anoIndicadores)
            <form method="GET" action="{{ $url }}#indicadores-equidade" class="equidade-filtros">
                @foreach ($selection as $campo => $valor)
                    <input type="hidden" name="{{ $campo }}" value="{{ $valor }}">
                @endforeach
                <input type="hidden" name="indicadores" value="1">
                <label for="equidade-indicadores-ano">Ano letivo dos indicadores
                    <select id="equidade-indicadores-ano" name="ano_indicadores">
                        @foreach ($years as $option)
                            <option value="{{ $option->year }}" @selected($anoIndicadores->year === $option->year)>{{ $option->year }}</option>
                        @endforeach
                    </select>
                </label>
                <label for="equidade-indicadores-referencia">Data de referência
                    <input class="entrada" type="date" id="equidade-indicadores-referencia" name="referencia_indicadores"
                           value="{{ $referenciaInformada }}" aria-describedby="equidade-referencia-ajuda">
                </label>
                <label for="equidade-indicadores-mes">Mês da frequência
                    <select id="equidade-indicadores-mes" name="mes_indicadores">
                        @foreach (['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'] as $i => $mes)
                            <option value="{{ $i + 1 }}" @selected($mesIndicadores === $i + 1)>{{ $mes }}</option>
                        @endforeach
                    </select>
                </label>
                <button type="submit" class="botao">Consultar indicadores</button>
            </form>
            <p id="equidade-referencia-ajuda" class="texto-ajuda">Deixe a data vazia para usar a data do Censo do ano escolhido. Referência selecionada: {{ \Illuminate\Support\Carbon::parse($referenciaIndicadores)->format('d/m/Y') }}. O mês da frequência é independente da data de referência. Os filtros de escola e turma do painel anterior não alteram esta seção.</p>
            @if ($indicadores !== [])
                @php
                    $universoProjetado = $indicadores['universo'];
                    $dataCensoIndicadores = \App\Academics\CensusAgeGradeUniverse::dataReferenciaCenso($anoIndicadores->year)->toDateString();
                    $hojeIndicadores = today()->toDateString();
                    $semTotaisVisiveis = ($universoProjetado['rede']['valor'] ?? null) === null
                        && collect($universoProjetado['escolas'])->every(fn (array $unidade): bool => $unidade['total']['valor'] === null);
                    $sugerirHoje = $referenciaIndicadores === $dataCensoIndicadores
                        && $referenciaIndicadores !== $hojeIndicadores
                        && (! $universoProjetado['disponivel'] || $semTotaisVisiveis);
                @endphp
                @if ($sugerirHoje)
                    <p role="status">Os números na data do Censo estão ocultos ou ainda não existem. Você pode consultar a data de hoje, mantendo o ano letivo escolhido. A proteção continua valendo.</p>
                @endif
                <div class="acoes-linha">
                    @if ($sugerirHoje)
                        <a class="botao secundario" href="{{ $url.'?'.http_build_query([...$selection, 'indicadores' => 1, 'ano_indicadores' => $anoIndicadores->year, 'referencia_indicadores' => $hojeIndicadores, 'mes_indicadores' => $mesIndicadores, ...($fundeb !== null ? ['fundeb' => 1, 'ano_fundeb' => $anoFundeb] : [])]).'#indicadores-equidade' }}">Consultar com a data de hoje</a>
                    @endif
                    <a class="botao secundario" href="{{ $url.'?'.http_build_query(['ano_indicadores' => $anoIndicadores->year, 'referencia_indicadores' => $referenciaIndicadores, 'mes_indicadores' => $mesIndicadores, 'imprimir_indicadores' => 1]) }}">Versão para impressão A4</a>
                </div>
                @include('equity.indicators-data')
            @else
                <p>Consulte os indicadores para ver alunos da rede, frequência mensal, notas e resultados confirmados e cadastro preenchido.</p>
            @endif
        @else
            <p>Nenhum ano letivo cadastrado para consultar os indicadores.</p>
        @endif
    </div>
</section>
