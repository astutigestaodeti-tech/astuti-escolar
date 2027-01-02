@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Menos de 5',
        'supressao_complementar' => 'Oculto',
        'base_nao_comprovada' => 'Sem dados',
        'sem_triagens_comparaveis' => 'Sem comparação',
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
        'cobertura' => ['Alunos acompanhados pela triagem', [
            'elegiveis' => 'Alunos da triagem', 'com_triagem_comparavel' => 'Com as duas triagens',
            'sem_triagem_comparavel' => 'Sem as duas triagens', 'universo_indeterminado' => 'Sem como saber',
            'fora_escopo' => 'Atividades extras (não entram)', 'cobertura_pct' => 'Alunos com as duas triagens (%)',
        ], [
            'alocacao_ou_janela_nao_comprovada' => 'Turma ou período sem registro',
            'conflito_de_vinculos' => 'Aluno em duas matrículas',
            'tipo_curricular_nao_comprovado' => 'Tipo de aula sem registro',
            'calendario_sem_registro_explicito' => 'Calendário sem dias letivos',
            'modalidade_nao_comprovada' => 'Modalidade sem registro',
            'marca_nao_reconhecida' => 'Marca de chamada desconhecida',
            'triagem_legada_sem_denominador' => 'Triagem antiga sem total de aulas',
            'marcas_concorrentes_na_turma' => 'Duas marcas no mesmo dia',
            'dias_sem_marca_na_triagem_atual' => 'Dias sem chamada',
            'triagem_atual_sem_marcas_no_mes' => 'Mês sem chamada',
            'triagem_atual_nao_comprovada' => 'Triagem atual sem dados',
        ]],
        'triagens' => ['Triagem antiga e triagem atual', [
            'ambas_sinalizam' => 'As duas apontam risco', 'somente_legada' => 'Só a antiga aponta',
            'somente_atual' => 'Só a atual aponta', 'nenhuma_sinaliza_nas_marcas' => 'Nenhuma aponta',
            'divergentes' => 'Resultados diferentes', 'indeterminadas' => 'Sem como comparar',
        ], [
            'criterio_legado_exclusivo' => 'Critério só da triagem antiga',
            'criterio_atual_exclusivo' => 'Critério só da triagem atual',
        ]],
        'titularidade' => ['Responsável pelos casos', [
            'abertos_ou_encaminhados' => 'Casos abertos ou encaminhados', 'titularidade_comprovada' => 'Com responsável',
            'pendentes' => 'Sem responsável', 'estado_indeterminado' => 'Situação a conferir',
        ], [
            'estado_do_caso_no_corte_nao_comprovado' => 'Situação do caso na data sem registro',
            'escopo_do_caso_divergente' => 'Caso de outra escola',
            'outro_vinculo_vigente_no_corte' => 'Aluno com outra matrícula na data',
            'titularidade_no_corte_nao_comprovada' => 'Responsável na data sem registro',
        ]],
        'documentos' => ['Documentos e entregas', [
            'emitidos_nao_revogados' => 'Emitidos e válidos', 'revogados' => 'Cancelados',
            'indeterminados' => 'A conferir', 'sem_envio_registrado' => 'Sem envio registrado',
            'sem_recibo_registrado' => 'Sem recibo registrado', 'sem_trilha_de_entrega' => 'Sem registro de entrega',
            'com_recibo_registrado' => 'Com recibo',
        ], [
            'emissao_ou_escopo_nao_comprovado' => 'Emissão sem registro',
            'eca_sem_trilha_de_entrega_no_legado' => 'Ofício do ECA antigo sem registro de entrega',
            'envio_nao_comprovado_no_corte' => 'Envio na data sem registro',
            'recibo_nao_comprovado_no_corte' => 'Recibo na data sem registro',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p>Números da busca ativa até a data escolhida. Não são a frequência oficial nem abrem procedimento legal sozinhos, e "Nenhuma aponta" não quer dizer que não há risco. Um aluno pode aparecer em mais de uma pendência.</p>
    <p class="legenda-indicadores"><strong>Como ler:</strong> "Menos de 5" e "Oculto" escondem números de grupos pequenos, para não identificar os alunos. "Sem dados" e os outros avisos não são zero: ainda não há registro para a data escolhida.</p>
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
