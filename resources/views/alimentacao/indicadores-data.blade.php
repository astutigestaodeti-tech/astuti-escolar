@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Protegido - grupo pequeno',
        'supressao_complementar' => 'Protegido - proteção complementar',
        'base_nao_comprovada' => 'Indisponível - base não comprovada',
        'sem_dias_letivos' => 'Indisponível - sem dias letivos',
        'sem_sugestao_comprovavel' => 'Indisponível - sem sugestão comprovável',
        'sem_slots_comparaveis' => 'Indisponível - sem slots comparáveis',
        'sem_slots_validos' => 'Indisponível - sem slots válidos',
        'sem_slots_validos_letivos' => 'Indisponível - sem slots válidos em dia letivo',
        'sem_slots_validos_nao_letivos' => 'Indisponível - sem slots válidos em dia não letivo',
        'sem_sugestao_atual' => 'Indisponível - sem sugestão atual',
        'sem_base_de_cobertura_no_corte' => 'Indisponível - sem base de cobertura no corte',
        'sem_marcas_comprovadas' => 'Indisponível - sem marcas comprovadas',
        'corte_indisponivel' => 'Indisponível - corte fora da referência',
        'sem_escolas_no_escopo' => 'Indisponível - sem escolas no escopo',
        'fonte_estruturada_nao_disponivel' => 'Indisponível - fonte estruturada não disponível',
    ];
    $valorProtegido = static function (array $celula, bool $percentual = false) use ($motivos): string {
        if ($celula['motivo'] !== null || (! is_int($celula['valor']) && ! is_float($celula['valor']))) {
            return $motivos[$celula['motivo']] ?? 'Indisponível - base não comprovada';
        }

        return $percentual ? number_format($celula['valor'], 1, ',', '.').'%' : number_format($celula['valor'], 0, ',', '.');
    };
    $grupos = [
        'calendario' => ['Calendário (dias de aula somados das escolas)', [
            'dias_letivos' => 'Dias letivos', 'dias_letivos_com_registro' => 'Dias letivos com registro',
            'dias_letivos_sem_registro' => 'Dias letivos sem registro', 'dias_nao_letivos_com_registro' => 'Dias não letivos com registro',
            'cobertura_registro_pct' => 'Cobertura de registros (%)',
        ], [
            'calendario_sem_entradas_explicitas' => 'Calendário sem entradas explícitas (escolas)',
            'dia_letivo_sem_registro' => 'Dia letivo sem registro',
            'registro_em_dia_nao_letivo' => 'Registro em dia não letivo',
        ]],
        'sugestao' => ['Sugestão de presentes', [
            'dias_letivos_com_sugestao_parcial_ou_total' => 'Dias letivos com sugestão parcial ou total',
            'dias_letivos_sem_sugestao_comprovavel' => 'Dias letivos sem sugestão comprovável',
            'dias_nao_letivos_com_chamada' => 'Dias não letivos com chamada',
            'presencas_identificadas_pessoas_dia' => 'Presenças identificadas (pessoas-dia)',
            'slots_comparaveis' => 'Slots comparáveis', 'slots_sugestao_divergente' => 'Slots com sugestão divergente',
            'cobertura_sugestao_pct' => 'Cobertura de sugestões (%)',
        ], [
            'dia_letivo_sem_chamada' => 'Dia letivo sem chamada', 'etapa_legada_ambigua' => 'Etapa legada ambígua',
            'chamada_sem_marca_compativel' => 'Chamada sem marca compatível', 'etapas_sem_marca_compativel' => 'Etapas sem marca compatível (dias)',
            'chamada_em_dia_nao_letivo' => 'Chamada em dia não letivo',
            'chamada_registrada_ou_corrigida_apos_corte' => 'Chamada registrada ou corrigida após corte (dias)',
            'slot_sem_sugestao_armazenada_comprovavel' => 'Slot sem sugestão armazenada comprovável',
            'slot_sem_sugestao_atual_comprovavel' => 'Slot sem sugestão atual comprovável',
            'sugestao_atual_diverge_da_armazenada' => 'Sugestão atual diverge da armazenada (slots)',
        ]],
        'porcoes' => ['Porções e serviços registrados', [
            'slots_registrados' => 'Slots registrados', 'slots_validos' => 'Slots válidos', 'slots_invalidos' => 'Slots inválidos',
            'slots_zero_confirmado' => 'Slots com zero confirmado', 'quantidade_registrada' => 'Quantidade registrada',
            'quantidade_em_dia_letivo' => 'Quantidade em dia letivo', 'quantidade_em_dia_nao_letivo' => 'Quantidade em dia não letivo',
            'slots_validos_letivos' => 'Slots válidos em dias letivos', 'slots_validos_nao_letivos' => 'Slots válidos em dias não letivos',
            'escola_dias_com_quantidade_positiva' => 'Escola-dias com quantidade positiva',
            'slots_com_sugestao_atual' => 'Slots com sugestão atual',
            'slots_quantidade_diferente_da_sugestao' => 'Slots com quantidade diferente da sugestão',
        ], [
            'quantidade_ou_confirmacao_invalida' => 'Quantidade ou confirmação inválida (slots)',
            'registro_confirmado_ou_alterado_apos_corte' => 'Registro confirmado ou alterado após corte (slots)',
        ]],
        'titularidade' => ['Titularidade no corte (vínculos)', [
            'curriculares_elegiveis' => 'Curriculares elegíveis', 'aee' => 'AEE', 'complementares' => 'Atividades complementares',
            'indeterminados' => 'Indeterminados',
        ], [
            'alocacao_nao_comprovada' => 'Alocação não comprovada',
            'participacao_adicional_sem_contrato_T04_S04' => 'Participação adicional sem contrato T04/S04',
            'conflito_de_vinculos' => 'Conflito de vínculos',
            'tipo_curricular_nao_comprovado' => 'Tipo curricular não comprovado',
            'sem_etapa' => 'Sem etapa', 'etapa_divergente' => 'Etapa divergente', 'etapa_fora_escopo' => 'Etapa fora do escopo',
            'modalidade_sem_slot_legado' => 'Modalidade sem slot legado',
        ]],
        'modalidades' => ['Modalidades curriculares no corte (vínculos)', [
            'creche' => 'Creche', 'pre_escola' => 'Pré-escola', 'fundamental_iniciais' => 'Fundamental - anos iniciais',
            'fundamental_finais' => 'Fundamental - anos finais', 'eja' => 'EJA', 'sem_etapa' => 'Sem etapa comprovada',
        ], []],
        'jornada' => ['Jornada curricular no corte (vínculos)', [
            'integral_comprovado' => 'Integral comprovado', 'parcial_comprovado' => 'Parcial comprovado',
            'inferido' => 'Inferido', 'desconhecido' => 'Desconhecido', 'divergente' => 'Divergente',
        ], [
            'jornada_inferido' => 'Jornada inferida', 'jornada_desconhecido' => 'Jornada desconhecida', 'jornada_divergente' => 'Jornada divergente',
        ]],
        'cobertura_no_corte' => ['Cobertura de marcas no corte (vínculos)', [
            'esperados' => 'Esperados', 'com_marca' => 'Com marca', 'sem_marca_comprovada' => 'Sem marca comprovada',
            'presentes_identificados' => 'Presentes identificados', 'cobertura_pct' => 'Cobertura de marcas (%)',
        ], [
            'turma_sem_chamada' => 'Turma sem chamada (vínculos)',
            'marca_ausente_ou_concorrente' => 'Marca ausente ou concorrente',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p>Números da alimentação escolar para acompanhamento da rede: presentes sugeridos e quantidades registradas pela cozinha. Não são o número de alunos que comeram, não são prescrição da nutricionista e não servem de base para repasse.</p>
    <p>Ano letivo {{ $consulta['ano'] }}. Referência: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. {{ $consulta['titulo_escopo'] }}.</p>
    <p>Orientação alimentar: {{ $motivos[$indicadores['orientacao_alimentar']['motivo']] ?? 'Indisponível - fonte estruturada não disponível' }}.</p>
    <p>Escola-dias somam dias por escola; pessoas-dia somam presenças por escola e dia, não pessoas distintas no período. Slot é um registro por data, etapa e tipo de refeição. Porções não comprovam consumo. Fontes na emissão; o diagnóstico não reconstrói registros históricos de correção nem substitui a validação do responsável técnico.</p>
    <p>Protegido indica grupo abaixo de cinco ou proteção complementar contra dedução, inclusive nos resultados de comparação por slot. Indisponível indica ausência de base comprovada. Esses estados não equivalem a zero. Dias e quantidades operacionais podem ser zero quando comprovados. Sem ranking. Uso institucional restrito; não é relatório externo.</p>
    @if (! $indicadores['disponivel'])
        <p role="status">Indisponível - corte fora da referência do ano letivo ou futuro.</p>
    @elseif ($indicadores['escolas'] === [])
        <p role="status">Indisponível - nenhuma escola no escopo autorizado.</p>
    @else
        @php
            $unidades = $indicadores['escolas'];
            if (isset($indicadores['rede'])) {
                array_unshift($unidades, ['nome_escola' => 'Rede municipal (escolas ativas)', ...$indicadores['rede']]);
            }
        @endphp
        @foreach ($unidades as $unidade)
            <article class="equidade-bloco-indicador">
                <h3>{{ $unidade['nome_escola'] }}</h3>
                @foreach ($grupos as $grupo => [$titulo, $campos, $pendencias])
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }}">
                        <table class="equidade-tabela-projetada">
                            <caption>{{ $titulo }}</caption>
                            <thead><tr><th scope="col">Indicador</th><th scope="col">Valor protegido</th></tr></thead>
                            <tbody>
                                @foreach ($campos as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo][$campo], str_ends_with($campo, '_pct')) }}</td></tr>
                                @endforeach
                                @if ($pendencias !== [])
                                    <tr><th colspan="2" scope="rowgroup">Pendências de evidência</th></tr>
                                    @foreach ($pendencias as $campo => $rotulo)
                                        <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo]['pendencias'][$campo]) }}</td></tr>
                                    @endforeach
                                @endif
                            </tbody>
                        </table>
                    </div>
                @endforeach
            </article>
        @endforeach
    @endif
</div>
