@php
    $titulosIndicadores = [
        'universo' => 'Universo temporal',
        'frequencia' => 'Frequência mensal',
        'desempenho' => 'Notas e resultados confirmados',
        'cobertura' => 'Cobertura de atributos',
    ];
    $dimensoesIndicadores = ['raca' => 'Cor/raça', 'sexo' => 'Sexo', 'zona' => 'Zona de residência',
        'deficiencia' => 'Educação especial', 'raca_agregada_ppi' => 'Recorte agregado PPI'];
    $categoriasIndicadores = ['branca' => 'Branca', 'preta' => 'Preta', 'parda' => 'Parda',
        'amarela' => 'Amarela', 'indigena' => 'Indígena', 'nao_declarada' => 'Não declarada',
        'nao_declarado' => 'Não declarado', 'sem_informacao' => 'Sem informação',
        'female' => 'Feminino', 'male' => 'Masculino', 'urban' => 'Urbana', 'rural' => 'Rural',
        'sim' => 'Com condição registrada', 'nao' => 'Sem condição registrada',
        'informado' => 'Informado', 'ppi' => 'Preta + parda + indígena'];
    $motivosIndicadores = ['grupo_pequeno' => 'Grupo pequeno', 'supressao_complementar' => 'Proteção complementar',
        'base_nao_comprovada' => 'Base não comprovada', 'pendencia' => 'Pendência', 'indisponivel' => 'Indisponível'];
    $valorIndicador = static function (?array $celula, string $formato = 'contagem') use ($motivosIndicadores): string {
        $motivo = $celula['motivo'] ?? null;
        $valor = $celula['valor'] ?? null;
        if ($motivo === 'sem_chamadas') {
            return 'Sem chamadas registradas no mês';
        }
        if ($motivo !== null || (! is_int($valor) && ! is_float($valor))) {
            return 'Protegido - '.($motivosIndicadores[$motivo] ?? 'Base não comprovada');
        }

        return match ($formato) {
            'percentual' => number_format($valor, 1, ',', '.').'%',
            'media' => number_format($valor, 1, ',', '.'),
            default => number_format($valor, 0, ',', '.'),
        };
    };
@endphp

<div class="equidade-dados-projetados">
    <p><strong>Atributos na emissão, não é indicador oficial.</strong> Os atributos cadastrais não são uma fotografia histórica da data de referência.</p>
    <p>Ano letivo {{ $anoIndicadores->year }}. Referência: {{ \Illuminate\Support\Carbon::parse($referenciaIndicadores)->format('d/m/Y') }}. Frequência: mês {{ $mesIndicadores }} do ano selecionado.</p>
    <p>Protegido indica grupo com menos de cinco pessoas distintas, proteção complementar contra dedução, base não comprovada ou pendência. Os resultados protegidos não equivalem a zero. Não há ranking.</p>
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
                <p>Frequência calculada sobre dias com chamada e cobertura comprovada, não sobre participação no Saeb. Sem chamadas registradas no mês não significa frequência zero.</p>
            @elseif ($tipo === 'desempenho')
                <p>Médias de notas registradas e taxas de decisões finais confirmadas. Não equivalem a resultados oficiais.</p>
            @elseif ($tipo === 'cobertura')
                <p>Informado em educação especial significa presença de registro estruturado, mesmo vazio; sem informação não significa ausência de deficiência.</p>
            @endif
            @if (! $projecao['disponivel'])
                <p>Indisponível para a referência selecionada. Não representa zero.</p>
            @else
                @if (isset($projecao['rede']))
                    <p><strong>Total de pessoas distintas da rede:</strong> {{ $valorIndicador($projecao['rede']) }}.</p>
                @endif
                @forelse ($projecao['escolas'] as $unidade)
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $tituloIndicador }} - {{ $unidade['nome_escola'] }}">
                        <table class="tabela equidade-tabela-projetada">
                            <caption>{{ $unidade['nome_escola'] }} - {{ $tituloIndicador }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Grupo</th>
                                    <th scope="col">Pessoas distintas</th>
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
                                                Dados desta escola protegidos (menos de 5 pessoas ou proteção complementar)
                                            @else
                                                Dados desta escola protegidos (base não comprovada)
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
                    <p>Não há escolas disponíveis para esta consulta.</p>
                @endforelse
            @endif
        </article>
    @endforeach
</div>
