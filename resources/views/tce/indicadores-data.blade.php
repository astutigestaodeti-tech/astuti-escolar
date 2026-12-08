@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Protegido - grupo pequeno',
        'supressao_complementar' => 'Protegido - proteção complementar',
        'comparacao_protegida' => 'Protegido - comparação protegida',
        'base_nao_comprovada' => 'Indisponível - base não comprovada',
        'base_de_corte_nao_comprovada' => 'Indisponível - base do corte não comprovada',
        'base_de_comparacao_nao_comprovada' => 'Indisponível - base de comparação não comprovada',
        'base_de_cobertura_nao_comprovada' => 'Indisponível - base de cobertura não comprovada',
        'sem_registros_de_matricula_no_ano' => 'Indisponível - sem registros de matrícula no ano',
        'calendario_anual_sem_registro_explicito' => 'Indisponível - calendário anual sem registro explícito',
        'calendario_ate_corte_sem_registro_explicito' => 'Indisponível - calendário até o corte sem registro explícito',
        'referencia_anual_nao_comprovada' => 'Indisponível - referência anual não comprovada',
        'aplicabilidade_minimo_nao_comprovada' => 'Indisponível - aplicabilidade do mínimo não comprovada',
        'sem_turma_com_alocacao_curricular_comprovada_no_periodo' => 'Indisponível - sem turma com alocação curricular comprovada',
        'escola_fora_do_escopo_ativo_do_consumidor' => 'Indisponível - escola fora do escopo ativo do consumidor',
        'exercicio_do_consumidor_distinto_ou_indisponivel' => 'Indisponível - exercício do consumidor distinto ou indisponível',
        'divergencia_de_contagem' => 'Divergência de contagem',
        'status_atual_nao_reconstitui_corte' => 'Status atual não reconstitui o corte',
        'estoque_atual_nao_e_movimento_da_competencia' => 'Estoque atual não é movimento da competência',
        'referencia_censitaria_distinta_do_corte' => 'Referência censitária distinta do corte',
        'ativos_e_concluidos_com_turma_atual_antes_da_protecao' => 'Ativos e concluídos com turma atual, antes da proteção',
        'ano_configurado_sem_cadastro' => 'Ano configurado sem cadastro',
        'exercicio_configurado_diverge_do_selecionado' => 'Exercício configurado diverge do selecionado',
        'status_atual_e_referencia_censitaria_distintos_do_corte' => 'Status atual e referência censitária distintos do corte',
    ];
    $valorProtegido = static function (array $celula) use ($motivos): string {
        if ($celula['motivo'] !== null || ! is_int($celula['valor'])) {
            return $motivos[$celula['motivo']] ?? 'Indisponível - base não comprovada';
        }

        return number_format($celula['valor'], 0, ',', '.');
    };
    $recortes = [
        'painel_rede' => ['Painel da rede', 'Matrículas ativas pelo status atual na emissão; não reconstitui o corte.'],
        'relatorio_mensal' => ['Relatório mensal da Secretaria', 'Matrículas ativas na emissão; estoque atual, não movimentos da competência.'],
        'conferencia_censo' => ['Conferência do Censo', 'Exercício configurado e referências etária e censitária; status atual distinto do corte.'],
        'equidade' => ['Equidade', 'Ativos e concluídos com turma atual, antes da proteção.'],
        'hoje_na_escola' => ['Hoje na escola', 'Referência vigente na emissão e último dia letivo transcorrido.'],
        'frequencia_mensal' => ['Frequência mensal', 'Competência e turma atual, com fim inclusivo, sem cobertura esperada.'],
        'presenca' => ['Sistema Presença', 'Mês do exercício civil, com alocação temporal e cobertura própria.'],
        'tempo_integral' => ['Tempo integral', 'Subuniverso de jornada e pessoas distintas, não comparável ao total de vínculos.'],
        'alfabetizacao' => ['Alfabetização', 'Subuniverso textual de 1º e 2º anos, não comparável ao total de vínculos.'],
        'fila' => ['Fila de espera', 'Pedido por ano de ingresso não equivale a matrícula.'],
        'educacenso' => ['Educacenso', 'Referência oficial e universo de registros distintos do corte.'],
        'ano_civil' => ['Ano civil', 'Exercício civil não equivale ao ano letivo.'],
    ];
    $consumidores = [
        'painel_rede' => 'Painel da rede',
        'relatorio_mensal' => 'Relatório mensal da Secretaria',
        'conferencia_censo' => 'Conferência do Censo',
        'equidade_universo_bruto' => 'Equidade (universo bruto antes da proteção)',
    ];
    $grupos = [
        'matriculas' => ['Matrículas (vínculos)', [
            'registros_no_ano' => 'Registros no ano',
            'candidatos_no_corte' => 'Candidatos no corte',
            'comprovadas_no_corte' => 'Comprovadas no corte',
            'curriculares' => 'Curriculares',
            'adicionais' => 'Adicionais',
            'indeterminadas' => 'Indeterminadas',
        ]],
        'calendario' => ['Calendário', [
            'dias_planejados_ano' => 'Dias planejados no ano',
            'dias_planejados_ate_corte' => 'Dias planejados até o corte',
            'dias_abaixo_referencia' => 'Dias abaixo da referência provisória',
        ]],
        'cobertura' => ['Cobertura de chamadas (turmas-dia)', [
            'turmas_com_alocacao_no_periodo' => 'Turmas com alocação no período',
            'turmas_sem_calendario_explicito' => 'Turmas sem calendário explícito',
            'turmas_dia_esperadas' => 'Turmas-dia esperadas',
            'turmas_dia_com_chamada' => 'Turmas-dia com chamada',
            'turmas_dia_sem_chamada' => 'Turmas-dia sem chamada',
            'sessoes_sem_marca' => 'Sessões sem marca',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p><strong>Validação provisória C04.</strong> Inventário interno de evidências; não resposta, nota, remessa ou conformidade TCE-SP.</p>
    <p>Ano letivo {{ $consulta['ano'] }}. Corte: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. Rede municipal (escolas ativas).</p>
    <p>Referência provisória de 200 dias anuais por escola, quando a aplicabilidade é comprovada. Na rede, os dias são somas de escola-dias. A cobertura é de turmas-dia, não de pessoas, e não comprova presença individual nem cumprimento de carga horária.</p>
    <p>Protegido indica grupo pequeno ou proteção complementar contra dedução. Indisponível indica ausência de base comprovada. Nenhum desses estados equivale a zero. A diferença é a contagem na emissão menos as matrículas comprovadas no corte, quando comparáveis. Não há ranking nem remessa.</p>
    @if (! $indicadores['disponivel'])
        <p role="status">Indisponível - corte fora da referência do ano letivo ou futuro.</p>
    @elseif ($indicadores['escolas'] === [])
        <p role="status">Indisponível - nenhuma escola no escopo autorizado.</p>
    @else
        <p>Atributos na emissão: {{ $indicadores['atributos_na_emissao'] ?? 'Indisponível' }}.</p>
        <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="Recortes dos consumidores">
            <table class="equidade-tabela-projetada">
                <caption>Recortes dos consumidores</caption>
                <thead><tr><th scope="col">Consumidor</th><th scope="col">Regra de recorte</th><th scope="col">Referência</th></tr></thead>
                <tbody>
                    @foreach ($recortes as $chave => [$nome, $regra])
                        @php $recorte = $indicadores['recortes'][$chave]; @endphp
                        <tr>
                            <th scope="row">{{ $nome }}</th><td>{{ $regra }}</td>
                            <td>
                                @if (isset($recorte['exercicio'])) Exercício: {{ $recorte['exercicio'] }}. @endif
                                @if (isset($recorte['competencia'])) Competência: {{ $recorte['competencia'] }}. @endif
                                @if ($chave === 'conferencia_censo')
                                    Etária: {{ $recorte['referencia_etaria'] ?? 'Indisponível' }}.
                                    Censitária: {{ $recorte['referencia_censitaria'] ?? 'Indisponível' }}.
                                    {{ $motivos[$recorte['motivo']] ?? 'Indisponível - base não comprovada' }}.
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @php
            $unidades = $indicadores['escolas'];
            array_unshift($unidades, ['nome_escola' => 'Rede municipal (escolas ativas)', ...$indicadores['rede']]);
        @endphp
        @foreach ($unidades as $unidade)
            <article class="equidade-bloco-indicador">
                <h3>{{ $unidade['nome_escola'] }}</h3>
                @foreach ($grupos as $grupo => [$titulo, $campos])
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }}">
                        <table class="equidade-tabela-projetada">
                            <caption>{{ $titulo }}</caption>
                            <thead><tr><th scope="col">Indicador</th><th scope="col">Valor protegido</th></tr></thead>
                            <tbody>
                                @foreach ($campos as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo][$campo]) }}</td></tr>
                                @endforeach
                                @if ($grupo === 'calendario')
                                    <tr><th scope="row">Mínimo anual provisório por escola</th><td>{{ $valorProtegido($unidade[$grupo]['minimo_anual_provisorio_por_escola'] ?? $unidade[$grupo]['minimo_anual_provisorio']) }}</td></tr>
                                @endif
                            </tbody>
                        </table>
                    </div>
                    @if ($grupo === 'matriculas')
                        <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - Comparação dos consumidores">
                            <table class="equidade-tabela-projetada">
                                <caption>Comparação dos consumidores</caption>
                                <thead><tr><th scope="col">Consumidor</th><th scope="col">Contagem na emissão</th><th scope="col">Diferença para o corte</th><th scope="col">Motivo</th></tr></thead>
                                <tbody>
                                    @foreach ($consumidores as $chave => $nome)
                                        @php $consumidor = $unidade['consumidores'][$chave]; @endphp
                                        <tr><th scope="row">{{ $nome }}</th><td>{{ $valorProtegido($consumidor['contagem_na_emissao']) }}</td><td>{{ $valorProtegido($consumidor['diferenca_para_corte']) }}</td><td>{{ $motivos[$consumidor['motivo']] ?? 'Indisponível - base de comparação não comprovada' }}</td></tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                @endforeach
            </article>
        @endforeach
    @endif
</div>
