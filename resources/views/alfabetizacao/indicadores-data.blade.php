@php
    $indicadores = $consulta['indicadores'];
    $motivosAlfabetizacao = [
        'grupo_pequeno' => 'Menos de 5',
        'supressao_complementar' => 'Oculto',
        'bimestre_nao_comprovado' => 'Sem dados',
        'bimestre_ainda_nao_iniciado' => 'Não começou',
        'sem_avaliadas' => 'Sem sondagem',
        'base_nao_comprovada' => 'Sem dados',
        'data_observada_desconhecida' => 'Sem data',
    ];
    $valorAlfabetizacao = static function (array $celula, bool $percentual = false) use ($motivosAlfabetizacao): string {
        if ($celula['motivo'] !== null || (! is_int($celula['valor']) && ! is_float($celula['valor']))) {
            return $motivosAlfabetizacao[$celula['motivo']] ?? 'Sem dados';
        }

        return $percentual ? number_format($celula['valor'], 1, ',', '.').'%' : number_format($celula['valor'], 0, ',', '.');
    };
    $metricasAlfabetizacao = [
        'elegiveis' => 'Alunos da etapa', 'avaliadas' => 'Alunos avaliados', 'nao_avaliadas' => 'Alunos sem sondagem',
        'cobertura_pct' => 'Alunos avaliados (%)', 'escrita_alfabetica_pct' => 'Escrita alfabética (% dos avaliados)',
    ];
@endphp
<div class="equidade-dados-projetados">
    <h2>Sondagem de escrita e leitura</h2>
    <p>Resultado da sondagem lançada pelas escolas em cada bimestre, no 1º e no 2º ano. Cada aluno conta uma vez.</p>
    <p class="legenda-indicadores"><strong>Como ler:</strong> "Menos de 5" e "Oculto" escondem números de grupos pequenos, para não identificar as crianças. "Sem sondagem" e "Sem dados" não são zero: a escola ainda não lançou.</p>
    @if (! $indicadores['disponivel'])
        <p role="status" class="aviso-vazio">{{ $consulta['aviso_indisponivel'] ?? 'Ainda não há sondagem para este ano e esta data. As escolas lançam a sondagem na tela de Alfabetização de cada turma.' }}</p>
    @elseif ($indicadores['escolas'] === [])
        <p class="aviso-vazio">Nenhuma escola ativa para mostrar. Confira o cadastro das escolas em Escolas.</p>
    @else
        @php
            $unidadesAlfabetizacao = $indicadores['escolas'];
            if (isset($indicadores['rede'])) {
                array_unshift($unidadesAlfabetizacao, ['nome_escola' => 'Rede municipal (todas as escolas)', ...$indicadores['rede']]);
            }
        @endphp
        @foreach ($unidadesAlfabetizacao as $unidade)
            <article class="equidade-bloco-indicador">
                <h3>{{ $unidade['nome_escola'] }}</h3>
                @foreach ([14 => '1º ano', 15 => '2º ano'] as $etapa => $titulo)
                    @php
                        $bimestres = $unidade['etapas'][$etapa]['bimestres'];
                    @endphp
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }}">
                        <table class="equidade-tabela-projetada">
                            <caption>{{ $titulo }} - alunos avaliados e resultado</caption>
                            <thead>
                                <tr><th scope="col">Item</th>@foreach (range(1, 4) as $bimestre)<th scope="col">{{ $bimestre }}º bimestre</th>@endforeach</tr>
                            </thead>
                            <tbody>
                                @foreach ($metricasAlfabetizacao as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th>
                                        @foreach ($bimestres as $dados)
                                            <td>{{ $valorAlfabetizacao($dados[$campo], in_array($campo, ['cobertura_pct', 'escrita_alfabetica_pct'], true)) }}</td>
                                        @endforeach
                                    </tr>
                                @endforeach
                                @foreach (['escrita' => \App\Models\Tenant\LiteracyAssessment::WRITING, 'leitura' => \App\Models\Tenant\LiteracyAssessment::READING] as $dominio => $categorias)
                                    <tr><th colspan="5" scope="rowgroup">{{ $dominio === 'escrita' ? 'Escrita' : 'Leitura' }}</th></tr>
                                    @foreach ($categorias as $codigo => $rotulo)
                                        <tr><th scope="row">{{ $rotulo }}</th>
                                            @foreach ($bimestres as $dados)
                                                <td>{{ $valorAlfabetizacao($dados[$dominio][$codigo]) }}</td>
                                            @endforeach
                                        </tr>
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endforeach
            </article>
        @endforeach
    @endif
</div>

@if (isset($indicadores['versionadas']))
    @include('alfabetizacao.indicadores-versionadas', ['versionadas' => $indicadores['versionadas']])
@endif
