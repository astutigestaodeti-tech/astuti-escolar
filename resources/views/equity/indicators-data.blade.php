@php
    $titulosIndicadores = [
        'universo' => 'Alunos da rede',
        'frequencia' => 'Frequência mensal',
        'desempenho' => 'Notas e resultados confirmados',
        'cobertura' => 'Cadastro preenchido',
    ];
    $dimensoesIndicadores = ['raca' => 'Cor/raça', 'sexo' => 'Sexo', 'zona' => 'Zona de residência',
        'deficiencia' => 'Educação especial', 'raca_agregada_ppi' => 'Pretos, pardos e indígenas juntos'];
    $categoriasIndicadores = ['branca' => 'Branca', 'preta' => 'Preta', 'parda' => 'Parda',
        'amarela' => 'Amarela', 'indigena' => 'Indígena', 'nao_declarada' => 'Não declarada',
        'nao_declarado' => 'Não declarado', 'sem_informacao' => 'Sem informação',
        'female' => 'Feminino', 'male' => 'Masculino', 'urban' => 'Urbana', 'rural' => 'Rural',
        'sim' => 'Com condição registrada', 'nao' => 'Sem condição registrada',
        'informado' => 'Informado', 'ppi' => 'Preta + parda + indígena'];
    $motivosIndicadores = ['grupo_pequeno' => 'Menos de 5', 'supressao_complementar' => 'Oculto',
        'base_nao_comprovada' => 'Sem dados', 'pendencia' => 'A conferir', 'indisponivel' => 'Sem dados'];
    $valorIndicador = static function (?array $celula, string $formato = 'contagem') use ($motivosIndicadores): string {
        $motivo = $celula['motivo'] ?? null;
        $valor = $celula['valor'] ?? null;
        if ($motivo === 'sem_chamadas') {
            return 'Sem chamada no mês';
        }
        if ($motivo !== null || (! is_int($valor) && ! is_float($valor))) {
            return $motivosIndicadores[$motivo] ?? 'Sem dados';
        }

        return match ($formato) {
            'percentual' => number_format($valor, 1, ',', '.').'%',
            'media' => number_format($valor, 1, ',', '.'),
            default => number_format($valor, 0, ',', '.'),
        };
    };
@endphp

<div class="equidade-dados-projetados">
    <p><strong>Não é indicador oficial.</strong> Cor/raça, sexo, zona e educação especial vêm do cadastro de hoje, não de como estavam na data escolhida.</p>
    <p>Ano letivo {{ $anoIndicadores->year }}. Referência: {{ \Illuminate\Support\Carbon::parse($referenciaIndicadores)->format('d/m/Y') }}. Frequência: mês {{ $mesIndicadores }} do ano selecionado.</p>
    <p class="legenda-indicadores"><strong>Como ler:</strong> "Menos de 5" e "Oculto" escondem números de grupos pequenos, para não identificar os alunos. "Sem dados" e "A conferir" não são zero. Cada aluno conta uma vez.</p>
    @foreach ($titulosIndicadores as $tipo => $tituloIndicador)
        @php
            $projecao = $indicadores[$tipo];
            $colunas = match ($tipo) {
                'frequencia' => ['percentual' => ['Frequência', 'percentual']],
                'desempenho' => ['media_notas' => ['Média de notas', 'media'], 'taxa_aprovacao' => ['Aprovação confirmada', 'percentual'], 'taxa_retencao' => ['Retenção confirmada', 'percentual']],
                default => [],
            };
        @endphp
        <article class="equidade-bloco-indicador">
            <h3>{{ $tituloIndicador }}</h3>
            @if ($tipo === 'frequencia')
                <p>Frequência dos dias com chamada no mês. Mês sem chamada não quer dizer frequência zero.</p>
            @elseif ($tipo === 'desempenho')
                <p>Médias das notas lançadas e resultados finais já confirmados pela escola. Não são os resultados oficiais.</p>
            @elseif ($tipo === 'cobertura')
                <p>"Informado" quer dizer que o campo da educação especial foi preenchido, mesmo que sem deficiência. "Sem informação" não quer dizer que o aluno não tem deficiência.</p>
            @endif
            @if (! $projecao['disponivel'])
                <p class="aviso-vazio">Não há dados para esta data. Escolha uma data dentro do ano letivo, até hoje.</p>
            @else
                @if (isset($projecao['rede']))
                    <p><strong>Total de alunos da rede:</strong> {{ $valorIndicador($projecao['rede']) }}.</p>
                @endif
                @forelse ($projecao['escolas'] as $unidade)
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $tituloIndicador }} - {{ $unidade['nome_escola'] }}">
                        <table class="tabela equidade-tabela-projetada">
                            <caption>{{ $unidade['nome_escola'] }} - {{ $tituloIndicador }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Grupo</th>
                                    <th scope="col" class="numero">Alunos</th>
                                    @foreach ($colunas as [$rotulo, $formato])
                                        <th scope="col">{{ $rotulo }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            @if ($unidade['total']['valor'] === null)
                                <tbody>
                                    <tr>
                                        <td colspan="{{ 2 + count($colunas) }}">
                                            @if (in_array($unidade['total']['motivo'], ['grupo_pequeno', 'supressao_complementar'], true))
                                                Números desta escola ocultos: menos de 5 alunos no grupo.
                                            @else
                                                Ainda não há dados desta escola para a data escolhida.
                                            @endif
                                        </td>
                                    </tr>
                                </tbody>
                            @else
                                <tbody>
                                    <tr>
                                        <th scope="row">Total da escola</th>
                                        <td>{{ $valorIndicador($unidade['total']) }}</td>
                                        @foreach ($colunas as $campo => [$rotulo, $formato])
                                            <td>{{ $valorIndicador($unidade['total']['metricas'][$campo] ?? null, $formato) }}</td>
                                        @endforeach
                                    </tr>
                                </tbody>
                                @foreach (($unidade['recortes'] ?? $unidade['cobertura'] ?? []) as $dimensao => $grupos)
                                    <tbody>
                                        <tr><th scope="rowgroup" colspan="{{ 2 + count($colunas) }}">{{ $dimensoesIndicadores[$dimensao] }}</th></tr>
                                        @foreach ($grupos as $categoria => $celula)
                                            <tr>
                                                <th scope="row">{{ $categoriasIndicadores[$categoria] }}</th>
                                                <td>{{ $valorIndicador($celula) }}</td>
                                                @foreach ($colunas as $campo => [$rotulo, $formato])
                                                    <td>{{ $valorIndicador($celula['metricas'][$campo] ?? null, $formato) }}</td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                @endforeach
                            @endif
                        </table>
                    </div>
                @empty
                    <p class="aviso-vazio">Nenhuma escola ativa para mostrar. Confira o cadastro em Escolas.</p>
                @endforelse
            @endif
        </article>
    @endforeach
</div>
