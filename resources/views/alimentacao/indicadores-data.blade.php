@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Menos de 5',
        'supressao_complementar' => 'Oculto',
        'base_nao_comprovada' => 'Sem dados',
        'sem_dias_letivos' => 'Sem dias letivos',
        'sem_sugestao_comprovavel' => 'Sem sugestão',
        'sem_slots_comparaveis' => 'Sem registros para comparar',
        'sem_slots_validos' => 'Sem registros válidos',
        'sem_slots_validos_letivos' => 'Sem registros em dia letivo',
        'sem_slots_validos_nao_letivos' => 'Sem registros em dia sem aula',
        'sem_sugestao_atual' => 'Sem sugestão atual',
        'sem_base_de_cobertura_no_corte' => 'Sem dados na data',
        'sem_marcas_comprovadas' => 'Sem chamada',
        'corte_indisponivel' => 'Data fora do ano',
        'sem_escolas_no_escopo' => 'Sem escolas',
        'fonte_estruturada_nao_disponivel' => 'Ainda não registrada no sistema',
    ];
    $valorProtegido = static function (array $celula, bool $percentual = false) use ($motivos): string {
        if ($celula['motivo'] !== null || (! is_int($celula['valor']) && ! is_float($celula['valor']))) {
            return $motivos[$celula['motivo']] ?? 'Sem dados';
        }

        return $percentual ? number_format($celula['valor'], 1, ',', '.').'%' : number_format($celula['valor'], 0, ',', '.');
    };
    $grupos = [
        'calendario' => ['Dias de aula e registros da cozinha (soma das escolas)', [
            'dias_letivos' => 'Dias letivos', 'dias_letivos_com_registro' => 'Dias letivos com registro da cozinha',
            'dias_letivos_sem_registro' => 'Dias letivos sem registro da cozinha', 'dias_nao_letivos_com_registro' => 'Dias sem aula com registro da cozinha',
            'cobertura_registro_pct' => 'Dias letivos com registro (%)',
        ], [
            'calendario_sem_entradas_explicitas' => 'Escolas sem calendário preenchido',
            'dia_letivo_sem_registro' => 'Dia letivo sem registro',
            'registro_em_dia_nao_letivo' => 'Registro em dia sem aula',
        ]],
        'sugestao' => ['Presentes sugeridos pela chamada', [
            'dias_letivos_com_sugestao_parcial_ou_total' => 'Dias letivos com sugestão',
            'dias_letivos_sem_sugestao_comprovavel' => 'Dias letivos sem sugestão',
            'dias_nao_letivos_com_chamada' => 'Dias sem aula com chamada',
            'presencas_identificadas_pessoas_dia' => 'Presenças na chamada (soma dos dias)',
            'slots_comparaveis' => 'Registros comparados', 'slots_sugestao_divergente' => 'Registros com sugestão diferente',
            'cobertura_sugestao_pct' => 'Dias letivos com sugestão (%)',
        ], [
            'dia_letivo_sem_chamada' => 'Dia letivo sem chamada', 'etapa_legada_ambigua' => 'Etapa antiga sem definição',
            'chamada_sem_marca_compativel' => 'Chamada sem marca de presença válida', 'etapas_sem_marca_compativel' => 'Etapas sem marca de presença válida (dias)',
            'chamada_em_dia_nao_letivo' => 'Chamada em dia sem aula',
            'chamada_registrada_ou_corrigida_apos_corte' => 'Chamada feita ou corrigida depois da data (dias)',
            'slot_sem_sugestao_armazenada_comprovavel' => 'Registro sem sugestão guardada',
            'slot_sem_sugestao_atual_comprovavel' => 'Registro sem sugestão atual',
            'sugestao_atual_diverge_da_armazenada' => 'Sugestão atual diferente da guardada',
        ]],
        'porcoes' => ['Refeições registradas pela cozinha', [
            'slots_registrados' => 'Registros feitos', 'slots_validos' => 'Registros válidos', 'slots_invalidos' => 'Registros inválidos',
            'slots_zero_confirmado' => 'Registros com zero confirmado', 'quantidade_registrada' => 'Porções registradas',
            'quantidade_em_dia_letivo' => 'Porções em dia letivo', 'quantidade_em_dia_nao_letivo' => 'Porções em dia sem aula',
            'slots_validos_letivos' => 'Registros válidos em dia letivo', 'slots_validos_nao_letivos' => 'Registros válidos em dia sem aula',
            'escola_dias_com_quantidade_positiva' => 'Dias com porções servidas (soma das escolas)',
            'slots_com_sugestao_atual' => 'Registros com sugestão atual',
            'slots_quantidade_diferente_da_sugestao' => 'Registros com porções diferentes da sugestão',
        ], [
            'quantidade_ou_confirmacao_invalida' => 'Porções ou confirmação inválidas',
            'registro_confirmado_ou_alterado_apos_corte' => 'Registro confirmado ou mudado depois da data',
        ]],
        'titularidade' => ['Matrículas que recebem alimentação na data', [
            'curriculares_elegiveis' => 'Em turma comum', 'aee' => 'Em AEE', 'complementares' => 'Em atividades complementares',
            'indeterminados' => 'A conferir',
        ], [
            'alocacao_nao_comprovada' => 'Turma sem registro',
            'participacao_adicional_sem_contrato_T04_S04' => 'Atividade extra sem refeição prevista',
            'conflito_de_vinculos' => 'Aluno em duas matrículas',
            'tipo_curricular_nao_comprovado' => 'Tipo de turma sem registro',
            'sem_etapa' => 'Sem etapa', 'etapa_divergente' => 'Etapa diferente da turma', 'etapa_fora_escopo' => 'Etapa fora desta consulta',
            'modalidade_sem_slot_legado' => 'Modalidade sem registro antigo',
        ]],
        'modalidades' => ['Matrículas por etapa na data', [
            'creche' => 'Creche', 'pre_escola' => 'Pré-escola', 'fundamental_iniciais' => 'Fundamental - anos iniciais',
            'fundamental_finais' => 'Fundamental - anos finais', 'eja' => 'EJA', 'sem_etapa' => 'Sem etapa',
        ], []],
        'jornada' => ['Jornada das matrículas na data', [
            'integral_comprovado' => 'Integral', 'parcial_comprovado' => 'Parcial',
            'inferido' => 'Deduzida pela turma', 'desconhecido' => 'Sem informação', 'divergente' => 'Diferente da turma',
        ], [
            'jornada_inferido' => 'Jornada deduzida pela turma', 'jornada_desconhecido' => 'Jornada sem informação', 'jornada_divergente' => 'Jornada diferente da turma',
        ]],
        'cobertura_no_corte' => ['Chamada das matrículas na data', [
            'esperados' => 'Matrículas com aula', 'com_marca' => 'Com chamada', 'sem_marca_comprovada' => 'Sem chamada',
            'presentes_identificados' => 'Presentes', 'cobertura_pct' => 'Matrículas com chamada (%)',
        ], [
            'turma_sem_chamada' => 'Turma sem chamada',
            'marca_ausente_ou_concorrente' => 'Sem marca ou com duas marcas',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p>Números da alimentação escolar para acompanhamento da rede: presentes sugeridos e quantidades registradas pela cozinha. Não são o número de alunos que comeram, não são prescrição da nutricionista e não servem de base para repasse.</p>
    <p>Orientação alimentar: {{ $motivos[$indicadores['orientacao_alimentar']['motivo']] ?? 'Ainda não registrada no sistema' }}.</p>
    <p>Cada registro da cozinha é uma refeição de uma etapa num dia. As presenças são somadas dia a dia, então o mesmo aluno conta uma vez por dia. Porções servidas não provam o que foi comido, e estes números não substituem a conferência da nutricionista.</p>
    <p class="legenda-indicadores"><strong>Como ler:</strong> "Menos de 5" e "Oculto" escondem números de grupos pequenos, para não identificar os alunos. "Sem dados" e os outros avisos não são zero: ainda não há registro para a data escolhida. Dias e porções registrados como zero aparecem como 0.</p>
    @if (! $indicadores['disponivel'])
        <p role="status" class="aviso-vazio">Não há dados para esta data. Escolha uma data dentro do ano letivo, até hoje.</p>
    @elseif ($indicadores['escolas'] === [])
        <p role="status" class="aviso-vazio">Nenhuma escola ativa para mostrar. Confira o cadastro em Escolas.</p>
    @else
        @php
            $unidades = $indicadores['escolas'];
            if (isset($indicadores['rede'])) {
                array_unshift($unidades, ['nome_escola' => 'Rede municipal (todas as escolas)', ...$indicadores['rede']]);
            }
        @endphp
        @foreach ($unidades as $unidade)
            <article class="equidade-bloco-indicador">
                <h3>{{ $unidade['nome_escola'] }}</h3>
                @foreach ($grupos as $grupo => [$titulo, $campos, $pendencias])
                    <div class="rolagem equidade-rolagem" tabindex="0" role="region" aria-label="{{ $unidade['nome_escola'] }} - {{ $titulo }}">
                        <table class="equidade-tabela-projetada">
                            <caption>{{ $titulo }}</caption>
                            <thead><tr><th scope="col">Indicador</th><th scope="col" class="numero">Quantidade</th></tr></thead>
                            <tbody>
                                @foreach ($campos as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo][$campo], str_ends_with($campo, '_pct')) }}</td></tr>
                                @endforeach
                                @if ($pendencias !== [])
                                    <tr><th colspan="2" scope="rowgroup">O que falta conferir</th></tr>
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
