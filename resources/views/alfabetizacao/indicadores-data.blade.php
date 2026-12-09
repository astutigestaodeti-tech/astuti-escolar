@php
    $indicadores = $consulta['indicadores'];
    $motivosAlfabetizacao = [
        'grupo_pequeno' => 'Protegido - grupo pequeno',
        'supressao_complementar' => 'Protegido - proteção complementar',
        'bimestre_nao_comprovado' => 'Indisponível - bimestre não comprovado',
        'bimestre_ainda_nao_iniciado' => 'Indisponível - bimestre ainda não iniciado',
        'sem_avaliadas' => 'Indisponível - sem avaliações admissíveis',
        'base_nao_comprovada' => 'Indisponível - base não comprovada',
        'data_observada_desconhecida' => 'Indisponível - data observada desconhecida',
    ];
    $valorAlfabetizacao = static function (array $celula, bool $percentual = false) use ($motivosAlfabetizacao): string {
        if ($celula['motivo'] !== null || (! is_int($celula['valor']) && ! is_float($celula['valor']))) {
            return $motivosAlfabetizacao[$celula['motivo']] ?? 'Indisponível - base não comprovada';
        }

        return $percentual ? number_format($celula['valor'], 1, ',', '.').'%' : number_format($celula['valor'], 0, ',', '.');
    };
    $metricasAlfabetizacao = [
        'elegiveis' => 'Elegíveis', 'avaliadas' => 'Avaliadas', 'nao_avaliadas' => 'Não avaliadas',
        'cobertura_pct' => 'Cobertura', 'escrita_alfabetica_pct' => 'Escrita alfabética entre avaliadas',
    ];
@endphp
<div class="equidade-dados-projetados">
    <h2>Sondagem legada</h2>
    <p><strong>{{ $indicadores['rotulo'] }}</strong></p>
    <p>{{ $indicadores['rotulo_escrita_alfabetica'] }} A data de lançamento não é a data observada da avaliação; esta permanece desconhecida.</p>
    <p>Ano letivo {{ $consulta['ano'] }}. Referência: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. {{ $consulta['titulo_escopo'] }}.</p>
    <p>Unidade: pessoas distintas. Protegido indica grupo com menos de cinco pessoas ou proteção complementar contra dedução. Indisponível indica falta de base, bimestre não disponível ou ausência de avaliações admissíveis. Nenhum desses estados equivale a zero. Sem ranking.</p>
    @if (! $indicadores['disponivel'])
        <p role="status">Consulta indisponível para o ano letivo e a referência selecionados.</p>
    @elseif ($indicadores['escolas'] === [])
        <p>Nenhuma escola disponível no escopo autorizado.</p>
    @else
        @php
            $unidadesAlfabetizacao = $indicadores['escolas'];
            if (isset($indicadores['rede'])) {
                array_unshift($unidadesAlfabetizacao, ['nome_escola' => 'Rede municipal (escolas ativas)', ...$indicadores['rede']]);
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
                            <caption>{{ $titulo }} - distribuição e cobertura</caption>
                            <thead>
                                <tr><th scope="col">Indicador</th>@foreach (range(1, 4) as $bimestre)<th scope="col">{{ $bimestre }}º bimestre</th>@endforeach</tr>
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
