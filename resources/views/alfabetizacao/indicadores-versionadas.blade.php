<div class="equidade-dados-projetados">
    <h2>Observações versionadas</h2>
    <p><strong>{{ $versionadas['rotulo'] }}</strong></p>
    <p>Data efetiva da observação e última revisão conhecida no corte. Cada registro pertence a uma única versão de rubrica por pessoa e bimestre. Não somar com a sondagem legada, que pode incluir as mesmas pessoas.</p>
    <p>O código 0 significa Não observado no domínio, não ausência de registro nem nível inferior de aprendizagem. A cobertura geral usa os elegíveis; a cobertura de cada versão usa seus registros. Os níveis de versões distintas não são equivalentes. A proteção pode ocultar todo um bloco relacionado.</p>
    @if (! $versionadas['disponivel'])
        <p role="status">Consulta versionada indisponível para este ano e corte.</p>
    @elseif ($versionadas['rubricas'] === [])
        <p>Nenhuma rubrica publicada até a data de referência.</p>
    @else
        @php
            $unidadesVersionadas = $versionadas['escolas'];
            if (isset($versionadas['rede'])) {
                array_unshift($unidadesVersionadas, ['nome_escola' => 'Rede municipal (escolas ativas)', ...$versionadas['rede']]);
            }
            $metricasVersionadas = [
                'elegiveis' => 'Elegíveis no corte', 'registradas' => 'Com registro', 'nao_registradas' => 'Sem registro admissível',
                'sem_registro' => 'Sem registro', 'indeterminadas' => 'Registros indeterminados',
                'escrita_observada' => 'Escrita observada', 'leitura_observada' => 'Leitura observada',
                'cobertura_escrita_pct' => 'Cobertura de escrita', 'cobertura_leitura_pct' => 'Cobertura de leitura',
            ];
            $dominiosVersionados = ['somente_escrita' => 'Somente escrita', 'somente_leitura' => 'Somente leitura', 'ambos' => 'Ambos os domínios', 'nenhum' => 'Nenhum domínio observado'];
            $metricasRubrica = [
                'registradas' => 'Registros nesta versão', 'escrita_observada' => 'Escrita observada', 'leitura_observada' => 'Leitura observada',
                'cobertura_escrita_pct' => 'Cobertura de escrita na versão', 'cobertura_leitura_pct' => 'Cobertura de leitura na versão',
            ];
        @endphp
        @foreach ($unidadesVersionadas as $unidade)
            <article class="equidade-bloco-indicador">
                <h3>{{ $unidade['nome_escola'] }} - observações versionadas</h3>
                @foreach ([14 => '1º ano', 15 => '2º ano'] as $etapa => $titulo)
                    @php
                        $bimestresVersionados = $unidade['etapas'][$etapa]['bimestres'];
                    @endphp
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }} - cobertura versionada">
                        <table class="equidade-tabela-projetada">
                            <caption>{{ $titulo }} - cobertura da coorte, sem somar níveis de rubricas</caption>
                            <thead><tr><th scope="col">Indicador</th>@foreach (range(1, 4) as $bimestre)<th scope="col">{{ $bimestre }}º bimestre</th>@endforeach</tr></thead>
                            <tbody>
                                @foreach ($metricasVersionadas as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th>@foreach ($bimestresVersionados as $dados)<td>{{ $valorAlfabetizacao($dados[$campo], str_ends_with($campo, '_pct')) }}</td>@endforeach</tr>
                                @endforeach
                                @foreach ($dominiosVersionados as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th>@foreach ($bimestresVersionados as $dados)<td>{{ $valorAlfabetizacao($dados['dominios'][$campo]) }}</td>@endforeach</tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @foreach ($versionadas['rubricas'] as $numero => $rubrica)
                        <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }} - Rubrica versão {{ $numero }}">
                            <table class="equidade-tabela-projetada">
                                <caption>{{ $titulo }} - Rubrica versão {{ $numero }}</caption>
                                <thead><tr><th scope="col">Indicador</th>@foreach (range(1, 4) as $bimestre)<th scope="col">{{ $bimestre }}º bimestre</th>@endforeach</tr></thead>
                                <tbody>
                                    @foreach ($metricasRubrica as $campo => $rotulo)
                                        <tr><th scope="row">{{ $rotulo }}</th>@foreach ($bimestresVersionados as $dados)<td>{{ $valorAlfabetizacao($dados['rubricas'][$numero][$campo], str_ends_with($campo, '_pct')) }}</td>@endforeach</tr>
                                    @endforeach
                                    @foreach ($dominiosVersionados as $campo => $rotulo)
                                        <tr><th scope="row">{{ $rotulo }}</th>@foreach ($bimestresVersionados as $dados)<td>{{ $valorAlfabetizacao($dados['rubricas'][$numero]['dominios'][$campo]) }}</td>@endforeach</tr>
                                    @endforeach
                                    @foreach (['escrita' => 'Escrita', 'leitura' => 'Leitura'] as $dominio => $rotulo)
                                        <tr><th colspan="5" scope="rowgroup">{{ $rotulo }}</th></tr>
                                        @foreach ($rubrica[$dominio] as $codigo => $nivel)
                                            <tr><th scope="row">{{ $nivel }}</th>@foreach ($bimestresVersionados as $dados)<td>{{ $valorAlfabetizacao($dados['rubricas'][$numero][$dominio][$codigo]) }}</td>@endforeach</tr>
                                        @endforeach
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endforeach
                @endforeach
            </article>
        @endforeach
    @endif
</div>
