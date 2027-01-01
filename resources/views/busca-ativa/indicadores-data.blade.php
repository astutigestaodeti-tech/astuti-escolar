@php
    $indicadores = $consulta['indicadores'];
    $motivos = [
        'grupo_pequeno' => 'Protegido - grupo pequeno',
        'supressao_complementar' => 'Protegido - proteção complementar',
        'base_nao_comprovada' => 'Indisponível - base não comprovada',
        'sem_triagens_comparaveis' => 'Indisponível - sem triagens comparáveis',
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
        'cobertura' => ['Cobertura da comparação (vínculos)', [
            'elegiveis' => 'Elegíveis', 'com_triagem_comparavel' => 'Com triagem comparável',
            'sem_triagem_comparavel' => 'Sem triagem comparável', 'universo_indeterminado' => 'Universo indeterminado',
            'fora_escopo' => 'Atividades adicionais fora do escopo', 'cobertura_pct' => 'Cobertura da comparação (%)',
        ], [
            'alocacao_ou_janela_nao_comprovada' => 'Alocação ou janela não comprovada',
            'conflito_de_vinculos' => 'Conflito de vínculos',
            'tipo_curricular_nao_comprovado' => 'Tipo curricular não comprovado',
            'calendario_sem_registro_explicito' => 'Calendário sem registro explícito',
            'modalidade_nao_comprovada' => 'Modalidade não comprovada',
            'marca_nao_reconhecida' => 'Marca não reconhecida',
            'triagem_legada_sem_denominador' => 'Triagem legada sem denominador',
            'marcas_concorrentes_na_turma' => 'Marcas concorrentes na turma',
            'dias_sem_marca_na_triagem_atual' => 'Dias sem marca na triagem atual',
            'triagem_atual_sem_marcas_no_mes' => 'Triagem atual sem marcas no mês',
            'triagem_atual_nao_comprovada' => 'Triagem atual não comprovada',
        ]],
        'triagens' => ['Triagens: legado versus atual (vínculos)', [
            'ambas_sinalizam' => 'Ambas sinalizam', 'somente_legada' => 'Somente legada',
            'somente_atual' => 'Somente atual', 'nenhuma_sinaliza_nas_marcas' => 'Nenhuma sinaliza nas marcas',
            'divergentes' => 'Triagens divergentes', 'indeterminadas' => 'Triagens indeterminadas',
        ], [
            'criterio_legado_exclusivo' => 'Critério legado exclusivo',
            'criterio_atual_exclusivo' => 'Critério atual exclusivo',
        ]],
        'titularidade' => ['Titularidade de casos', [
            'abertos_ou_encaminhados' => 'Abertos ou encaminhados', 'titularidade_comprovada' => 'Titularidade comprovada',
            'pendentes' => 'Titularidade pendente', 'estado_indeterminado' => 'Estado indeterminado',
        ], [
            'estado_do_caso_no_corte_nao_comprovado' => 'Estado do caso no corte não comprovado',
            'escopo_do_caso_divergente' => 'Escopo do caso divergente',
            'outro_vinculo_vigente_no_corte' => 'Outro vínculo vigente no corte',
            'titularidade_no_corte_nao_comprovada' => 'Titularidade no corte não comprovada',
        ]],
        'documentos' => ['Documentos e trilhas de entrega', [
            'emitidos_nao_revogados' => 'Emitidos não revogados', 'revogados' => 'Revogados',
            'indeterminados' => 'Indeterminados', 'sem_envio_registrado' => 'Sem envio registrado',
            'sem_recibo_registrado' => 'Sem recibo registrado', 'sem_trilha_de_entrega' => 'Sem trilha de entrega',
            'com_recibo_registrado' => 'Com recibo registrado',
        ], [
            'emissao_ou_escopo_nao_comprovado' => 'Emissão ou escopo não comprovado',
            'eca_sem_trilha_de_entrega_no_legado' => 'ECA sem trilha de entrega no legado',
            'envio_nao_comprovado_no_corte' => 'Envio não comprovado no corte',
            'recibo_nao_comprovado_no_corte' => 'Recibo não comprovado no corte',
        ]],
    ];
@endphp
<div class="equidade-dados-projetados">
    <p>Números da busca ativa para acompanhamento da rede. Eles mostram as triagens registradas até a data de referência; não são a frequência oficial, não abrem por si só um procedimento legal e não querem dizer que não há risco.</p>
    <p>Ano letivo {{ $consulta['ano'] }}. Referência: {{ \Illuminate\Support\Carbon::parse($consulta['corte'])->format('d/m/Y') }}. {{ $consulta['titulo_escopo'] }}.</p>
    <p>Parâmetros e atributos na emissão. Pendências podem se sobrepor. Ausência de chamada ou marca não é falta; ausência de sinalização não comprova ausência de risco.</p>
    <p>Protegido indica grupo abaixo do limiar de cinco ou proteção complementar contra dedução. Indisponível indica falta de base, corte não disponível ou ausência de triagens comparáveis. Nenhum desses estados equivale a zero. Sem ranking. Uso institucional restrito; não é relatório externo.</p>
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
