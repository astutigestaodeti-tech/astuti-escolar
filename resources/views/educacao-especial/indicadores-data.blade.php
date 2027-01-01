@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Protegido - grupo pequeno',
        'supressao_complementar' => 'Protegido - proteção complementar',
        'base_nao_comprovada' => 'Indisponível - base não comprovada',
        'corte_indisponivel' => 'Indisponível - corte fora da referência',
        'sem_escolas_no_escopo' => 'Indisponível - sem escolas no escopo',
    ];
    $valorProtegido = static function (array $celula, bool $percentual = false) use ($motivos): string {
        if ($celula['motivo'] !== null || (! is_int($celula['valor']) && ! is_float($celula['valor']))) {
            return $motivos[$celula['motivo']] ?? 'Indisponível - base não comprovada';
        }

        return $percentual ? number_format($celula['valor'], 1, ',', '.').'%' : number_format($celula['valor'], 0, ',', '.');
    };
    $grupos = [
        'universo' => ['Universo de vínculos', [
            'elegiveis' => 'Elegíveis', 'curriculares' => 'Curriculares', 'aee' => 'AEE',
            'indeterminados' => 'Indeterminados', 'fora_escopo' => 'Fora do escopo',
        ], [
            'alocacao_ou_janela_nao_comprovada' => 'Alocação ou janela não comprovada',
            'tipo_nao_comprovado' => 'Tipo não comprovado',
            'conflito_de_vinculos_curriculares' => 'Conflito de vínculos curriculares',
        ]],
        'cadastro' => ['Cadastro declarado na emissão', [
            'declarados' => 'Declarados', 'sem_informacao' => 'Sem informação',
            'inconsistentes' => 'Inconsistentes', 'cobertura_pct' => 'Cobertura do cadastro (%)',
        ], [
            'cadastro_ausente' => 'Cadastro ausente',
            'lista_estruturada_invalida_ou_duplicada' => 'Lista estruturada inválida ou duplicada',
            'situacao_aee_invalida' => 'Situação AEE inválida',
            'situacao_aee_desconhecida' => 'Situação AEE desconhecida',
            'apoio_desconhecido' => 'Apoio desconhecido',
            'participacao_sem_escola_declarada' => 'Participação sem escola declarada',
            'dados_aee_sem_situacao_participa' => 'Dados AEE sem participação declarada',
            'registro_vazio_sem_negativa_confirmada' => 'Registro vazio sem negativa confirmada',
        ]],
        'comparacao_curricular' => ['Comparação curricular', [
            'publico_declarado_com_oferta_comprovada' => 'Público declarado com oferta comprovada',
            'publico_declarado_sem_oferta_comprovada' => 'Público declarado sem oferta comprovada no escopo',
            'oferta_comprovada_sem_publico_declarado' => 'Oferta comprovada sem público declarado',
            'publico_e_oferta_indeterminados' => 'Público e oferta indeterminados',
            'participacao_declarada_com_oferta_comprovada' => 'Participação declarada com oferta comprovada',
            'participacao_declarada_sem_oferta_comprovada' => 'Participação declarada sem oferta comprovada no escopo',
            'oferta_comprovada_sem_participacao_declarada' => 'Oferta comprovada sem participação declarada',
        ], [
            'oferta_aee_nao_comprovada_no_escopo' => 'Oferta AEE não comprovada no escopo',
            'aee_sem_publico_declarado' => 'AEE sem público declarado',
            'participacao_sem_alocacao_tipo_5_no_escopo' => 'Participação sem alocação tipo 5 no escopo',
            'situacao_aee_nao_confere_com_oferta' => 'Situação AEE não confere com oferta',
        ]],
        'oferta' => ['Oferta AEE no corte', [
            'vinculos_tipo_5_comprovados' => 'Vínculos tipo 5 comprovados',
            'com_publico_declarado' => 'Com público declarado',
            'sem_publico_declarado' => 'Sem público declarado',
        ], [
            'aee_sem_publico_declarado' => 'AEE sem público declarado',
            'aee_sem_curricular_comprovado_no_escopo' => 'AEE sem curricular comprovado no escopo',
            'aee_multiplo_no_escopo' => 'Múltiplos vínculos AEE no escopo',
            'aee_sem_participacao_declarada' => 'AEE sem participação declarada',
            'escola_ofertante_diverge_da_declarada' => 'Escola ofertante diverge da declarada',
        ]],
        'fontes_temporais' => ['Fontes temporais', [], [
            'escola_declarada_fora_do_escopo' => 'Escola declarada fora do escopo',
            'escola_declarada_sem_oferta_correspondente' => 'Escola declarada sem oferta correspondente',
            'inicio_aee_desconhecido' => 'Início AEE desconhecido',
            'inicio_aee_posterior_ao_corte' => 'Início AEE posterior ao corte',
            'cadastro_sem_vigencia_historica' => 'Cadastro sem vigência histórica',
            'registro_temporal_nao_comprovado' => 'Registro temporal não comprovado',
            'cadastro_registrado_ou_alterado_apos_corte' => 'Cadastro registrado ou alterado após corte',
            'atividade_global_sem_vigencia_por_oferta' => 'Atividade global sem vigência por oferta',
            'classe_especial_atributo_na_emissao' => 'Classe especial: atributo na emissão',
        ]],
        'mapeamento' => ['Correspondência entre cadastro e AEE', [], [
            'registro_30_17_29_desconhecidos' => 'Registro 30: campos 17 e 29 desconhecidos',
            'registro_30_17_2_publico_nao_declarado' => 'Registro 30: público não declarado',
            'categoria_sem_mapeamento_estruturado_v6' => 'Categoria sem mapeamento estruturado V6',
            'registro_30_17_desconhecido' => 'Registro 30: campo 17 desconhecido',
            'registro_30_29_desconhecido' => 'Registro 30: campo 29 desconhecido',
            'registro_30_49_negativa_nao_comprovada' => 'Registro 30: negativa não comprovada',
            'registro_30_recurso_incompativel_v6_provisorio' => 'Registro 30: incompatibilidade provisória V6',
            'registro_60_10_20_atividade_nao_comprovada' => 'Registro 60: atividade não comprovada',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p>Compara o cadastro dos alunos da educação especial com as turmas de AEE na data de referência. Serve para acompanhamento: não prova que o atendimento foi feito nem dá direito a repasse.</p>
    <p>Ano letivo {{ $consulta['ano'] }}. Referência: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. {{ $consulta['titulo_escopo'] }}.</p>
    <p>Unidade: vínculos, não pessoas distintas. Cadastro na emissão sem vigência histórica comprovada. Alocação tipo 5 comprova vínculo em turma AEE, não atendimento realizado, necessidade ou receita. Sem oferta comprovada no escopo não significa ausência de atendimento ou direito.</p>
    <p>Protegido indica grupo abaixo do limiar de cinco ou proteção complementar contra dedução. Comparação curricular e oferta podem ser protegidas integralmente. Pendências podem se sobrepor. Indisponível indica falta de base ou corte não disponível. Nenhum desses estados equivale a zero. Sem ranking. Uso institucional restrito; não é relatório externo.</p>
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
                                    <tr><th scope="row">{{ $rotulo }}</th><td>{{ $valorProtegido($unidade[$grupo][$campo], $campo === 'cobertura_pct') }}</td></tr>
                                @endforeach
                                <tr><th colspan="2" scope="rowgroup">Pendências de evidência</th></tr>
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
