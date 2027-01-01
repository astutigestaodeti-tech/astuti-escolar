<div class="equidade-dados-projetados">
    <h2>Observações pela rubrica da rede</h2>
    <p>Registros feitos pelos professores com a rubrica publicada pela Secretaria. Não some com a sondagem acima, porque o mesmo aluno pode estar nas duas. Quando o professor marca "Não observado", o aluno não entra no nível mais baixo.</p>
    @if (! $versionadas['disponivel'])
        <p role="status" class="aviso-vazio">Ainda não há observações pela rubrica para este ano e esta data.</p>
    @elseif ($versionadas['rubricas'] === [])
        <p class="aviso-vazio">Nenhuma rubrica publicada até a data de referência. A Secretaria publica a rubrica em Pedagógico, Rubricas de alfabetização.</p>
    @else
        @php
            $unidadesVersionadas = $versionadas['escolas'];
            if (isset($versionadas['rede'])) {
                array_unshift($unidadesVersionadas, ['nome_escola' => 'Rede municipal (todas as escolas)', ...$versionadas['rede']]);
            }
            $metricasVersionadas = [
                'elegiveis' => 'Alunos da etapa', 'registradas' => 'Alunos com registro', 'nao_registradas' => 'Alunos sem registro válido',
                'sem_registro' => 'Alunos sem registro', 'indeterminadas' => 'Registros sem nível definido',
                'escrita_observada' => 'Escrita observada', 'leitura_observada' => 'Leitura observada',
                'cobertura_escrita_pct' => 'Escrita observada (%)', 'cobertura_leitura_pct' => 'Leitura observada (%)',
            ];
            $dominiosVersionados = ['somente_escrita' => 'Somente escrita', 'somente_leitura' => 'Somente leitura', 'ambos' => 'Ambos os domínios', 'nenhum' => 'Nenhum domínio observado'];
            $metricasRubrica = [
                'registradas' => 'Alunos com registro nesta versão', 'escrita_observada' => 'Escrita observada', 'leitura_observada' => 'Leitura observada',
                'cobertura_escrita_pct' => 'Escrita observada (%)', 'cobertura_leitura_pct' => 'Leitura observada (%)',
            ];
        @endphp
        @foreach ($unidadesVersionadas as $unidade)
            <article class="equidade-bloco-indicador">
                <h3>{{ $unidade['nome_escola'] }} - observações pela rubrica</h3>
                @foreach ([14 => '1º ano', 15 => '2º ano'] as $etapa => $titulo)
                    @php
                        $bimestresVersionados = $unidade['etapas'][$etapa]['bimestres'];
                    @endphp
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }} - observações pela rubrica">
                        <table class="equidade-tabela-projetada">
                            <caption>{{ $titulo }} - quantos alunos têm registro</caption>
                            <thead><tr><th scope="col">Item</th>@foreach (range(1, 4) as $bimestre)<th scope="col">{{ $bimestre }}º bimestre</th>@endforeach</tr></thead>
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
                                <caption>{{ $titulo }} - rubrica (versão {{ $numero }})</caption>
                                <thead><tr><th scope="col">Item</th>@foreach (range(1, 4) as $bimestre)<th scope="col">{{ $bimestre }}º bimestre</th>@endforeach</tr></thead>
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
