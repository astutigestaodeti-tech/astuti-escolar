@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Menos de 5',
        'supressao_complementar' => 'Oculto',
        'base_nao_comprovada' => 'Sem dados',
        'corte_indisponivel' => 'Data fora do ano',
        'sem_escolas_no_escopo' => 'Sem escolas',
    ];
    $valorProtegido = static function (array $celula, bool $percentual = false) use ($motivos): string {
        if ($celula['motivo'] !== null || (! is_int($celula['valor']) && ! is_float($celula['valor']))) {
            return $motivos[$celula['motivo']] ?? 'Sem dados';
        }

        return $percentual ? number_format($celula['valor'], 1, ',', '.').'%' : number_format($celula['valor'], 0, ',', '.');
    };
    $grupos = [
        'universo' => ['Matrículas contadas', [
            'elegiveis' => 'Matrículas da data', 'curriculares' => 'Em turma comum', 'aee' => 'Em turma de AEE',
            'indeterminados' => 'A conferir', 'fora_escopo' => 'De outras escolas (não entram)',
        ], [
            'alocacao_ou_janela_nao_comprovada' => 'Turma ou período sem registro',
            'tipo_nao_comprovado' => 'Tipo de turma sem registro',
            'conflito_de_vinculos_curriculares' => 'Aluno em duas turmas comuns',
        ]],
        'cadastro' => ['Cadastro da educação especial', [
            'declarados' => 'Com cadastro preenchido', 'sem_informacao' => 'Sem informação',
            'inconsistentes' => 'Com dados que não batem', 'cobertura_pct' => 'Cadastro preenchido (%)',
        ], [
            'cadastro_ausente' => 'Sem cadastro',
            'lista_estruturada_invalida_ou_duplicada' => 'Lista de deficiências repetida ou inválida',
            'situacao_aee_invalida' => 'Situação no AEE inválida',
            'situacao_aee_desconhecida' => 'Situação no AEE sem informação',
            'apoio_desconhecido' => 'Apoio sem informação',
            'participacao_sem_escola_declarada' => 'Participa do AEE sem escola informada',
            'dados_aee_sem_situacao_participa' => 'Dados do AEE sem participação marcada',
            'registro_vazio_sem_negativa_confirmada' => 'Cadastro em branco sem confirmação de que não há',
        ]],
        'comparacao_curricular' => ['Cadastro e turma de AEE', [
            'publico_declarado_com_oferta_comprovada' => 'Público da educação especial com turma de AEE',
            'publico_declarado_sem_oferta_comprovada' => 'Público da educação especial sem turma de AEE',
            'oferta_comprovada_sem_publico_declarado' => 'Em turma de AEE sem cadastro da educação especial',
            'publico_e_oferta_indeterminados' => 'A conferir',
            'participacao_declarada_com_oferta_comprovada' => 'Marcado como participante e em turma de AEE',
            'participacao_declarada_sem_oferta_comprovada' => 'Marcado como participante sem turma de AEE',
            'oferta_comprovada_sem_participacao_declarada' => 'Em turma de AEE sem participação marcada',
        ], [
            'oferta_aee_nao_comprovada_no_escopo' => 'Sem turma de AEE registrada',
            'aee_sem_publico_declarado' => 'Turma de AEE sem cadastro da educação especial',
            'participacao_sem_alocacao_tipo_5_no_escopo' => 'Participante sem turma de AEE',
            'situacao_aee_nao_confere_com_oferta' => 'Situação no AEE diferente da turma',
        ]],
        'oferta' => ['Turmas de AEE na data', [
            'vinculos_tipo_5_comprovados' => 'Matrículas em turma de AEE',
            'com_publico_declarado' => 'Com cadastro da educação especial',
            'sem_publico_declarado' => 'Sem cadastro da educação especial',
        ], [
            'aee_sem_publico_declarado' => 'Turma de AEE sem cadastro da educação especial',
            'aee_sem_curricular_comprovado_no_escopo' => 'Em AEE sem turma comum',
            'aee_multiplo_no_escopo' => 'Em mais de uma turma de AEE',
            'aee_sem_participacao_declarada' => 'Em AEE sem participação marcada',
            'escola_ofertante_diverge_da_declarada' => 'AEE em escola diferente da informada',
        ]],
        'fontes_temporais' => ['Datas do cadastro', [], [
            'escola_declarada_fora_do_escopo' => 'Escola do AEE fora desta consulta',
            'escola_declarada_sem_oferta_correspondente' => 'Escola do AEE sem turma correspondente',
            'inicio_aee_desconhecido' => 'Início do AEE sem data',
            'inicio_aee_posterior_ao_corte' => 'AEE começa depois da data escolhida',
            'cadastro_sem_vigencia_historica' => 'Cadastro sem data de início',
            'registro_temporal_nao_comprovado' => 'Data do registro sem comprovação',
            'cadastro_registrado_ou_alterado_apos_corte' => 'Cadastro feito ou mudado depois da data',
            'atividade_global_sem_vigencia_por_oferta' => 'Atividade do AEE sem período',
            'classe_especial_atributo_na_emissao' => 'Classe especial conferida só na emissão',
        ]],
        'mapeamento' => ['Cadastro e Censo Escolar', [], [
            'registro_30_17_29_desconhecidos' => 'Censo (registro 30): campos 17 e 29 sem informação',
            'registro_30_17_2_publico_nao_declarado' => 'Censo (registro 30): público da educação especial não marcado',
            'categoria_sem_mapeamento_estruturado_v6' => 'Categoria sem correspondência no Censo',
            'registro_30_17_desconhecido' => 'Censo (registro 30): campo 17 sem informação',
            'registro_30_29_desconhecido' => 'Censo (registro 30): campo 29 sem informação',
            'registro_30_49_negativa_nao_comprovada' => 'Censo (registro 30): falta confirmar que não há recurso',
            'registro_30_recurso_incompativel_v6_provisorio' => 'Censo (registro 30): recurso que não combina, a conferir',
            'registro_60_10_20_atividade_nao_comprovada' => 'Censo (registro 60): atividade sem registro',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p>Compara o cadastro dos alunos da educação especial com as turmas de AEE na data de referência. Serve para acompanhamento: não prova que o atendimento foi feito nem dá direito a repasse.</p>
    <p>Os números contam matrículas, não pessoas: um aluno com duas matrículas conta duas vezes. Estar em turma de AEE não prova o atendimento, e estar sem turma de AEE não tira o direito ao atendimento.</p>
    <p class="legenda-indicadores"><strong>Como ler:</strong> "Menos de 5" e "Oculto" escondem números de grupos pequenos, para não identificar os alunos. "Sem dados" e os outros avisos não são zero: ainda não há registro para a data escolhida. Um aluno pode ter mais de uma pendência.</p>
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
                                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo][$campo], $campo === 'cobertura_pct') }}</td></tr>
                                @endforeach
                                <tr><th colspan="2" scope="rowgroup">O que falta conferir</th></tr>
                                @foreach ($pendencias as $campo => $rotulo)
                                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo]['pendencias'][$campo]) }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endforeach
            </article>
        @endforeach
    @endif
</div>
