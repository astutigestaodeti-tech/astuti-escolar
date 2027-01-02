<?php

namespace App\Equity;

use App\Academics\SmallCellSuppression;
use App\Models\Tenant\LiteracyAssessment;
use InvalidArgumentException;

/** Projeção de divulgação, sem consultas, sem chaves de escola ou de pessoa. */
final class ProtecaoDeDivulgacao
{
    private const LIMITE = SmallCellSuppression::LIMITE_PUBLICACAO;

    private const COBERTURA = ['informado', 'nao_declarado', 'sem_informacao'];

    private const PPI = ['preta', 'parda', 'indigena'];

    /**
     * Recebe uma única saída interna, já autorizada, dos serviços de equidade.
     * Os totais de fotografia usam vigentes (conflitos excluídos); no mês,
     * apenas a prova de pessoas distintas produzida na agregação é aceita.
     * Não somar pessoas de escolas diferentes se houve transferência.
     */
    public function para(array $dados): array
    {
        if (($dados['exige_projecao_de_divulgacao'] ?? false) !== true || ! is_array($dados['escolas'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna de equidade inválida.');
        }

        $resultado = [
            'projetada_para_divulgacao' => true,
            'disponivel' => ($dados['disponivel'] ?? false) === true,
            'rotulo' => 'Agregados protegidos; atributos na emissão; não é indicador oficial.',
            'rede' => $this->celula(null, 'indisponivel'),
            'escolas' => [],
        ];
        foreach (['ano_letivo', 'mes'] as $campo) {
            if (is_int($dados[$campo] ?? null) && $dados[$campo] >= 1 && $dados[$campo] <= ($campo === 'mes' ? 12 : 9999)) {
                $resultado[$campo] = $dados[$campo];
            }
        }
        foreach (['referencia', 'inicio', 'fim', 'atributos_na_emissao'] as $campo) {
            if (is_string($dados[$campo] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $dados[$campo])) {
                $resultado[$campo] = $dados[$campo];
            }
        }
        if (! $resultado['disponivel'] || $dados['escolas'] === []) {
            return $resultado;
        }

        $unidades = [];
        $tipo = null;
        foreach ($dados['escolas'] as $escola) {
            $atual = $this->tipo($escola);
            if ($tipo !== null && $tipo !== $atual) {
                throw new InvalidArgumentException('Fontes de equidade diferentes na mesma projeção.');
            }
            $tipo = $atual;
            $unidades[] = $this->unidade($escola, $tipo);
        }

        $totais = array_column($unidades, 'quantidade');
        $soma = in_array(null, $totais, true) ? null : array_sum($totais);
        $rede = $tipo === 'frequencia' ? $this->contagem($dados['pessoas_distintas_rede'] ?? null) : $soma;
        // Na fotografia, vigentes não têm concorrência entre escolas.
        // No mês, a união pode não ser aditiva (transferências). O total
        // exato junto às escolas revelaria também o tamanho da sobreposição.
        $aditiva = $rede !== null && $rede === $soma;
        $motivos = array_column($unidades, 'motivo');
        $ocultarRede = ! $aditiva;
        $this->completar($totais, $motivos, $aditiva ? $rede : null, $ocultarRede);
        $resultado['rede'] = $this->celula($rede, $this->motivo($rede) ?? ($ocultarRede ? 'supressao_complementar' : null));

        foreach ($unidades as $i => $unidade) {
            // Se o total escolar é protegido, nenhuma parcela ou média da
            // escola pode reconstruí-lo. A lista mantém a ordem de entrada.
            $resultado['escolas'][] = $this->projetarUnidade($unidade, $motivos[$i]);
        }

        return $resultado;
    }

    /**
     * AEE sobrepõe a escolarização: a partição é de matrículas, não de
     * pessoas. Publicar segmentos independentes, com proteção comum
     * das contagens e das duas ponderações exatas. A rede não acrescenta
     * valores às escolas divulgadas.
     */
    public function paraFundeb(array $ponderadas, array $universo): array
    {
        if (($ponderadas['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($universo['exige_projecao_de_divulgacao'] ?? false) !== true
            || array_keys($ponderadas['escolas']) !== array_keys($universo['escolas'])) {
            throw new InvalidArgumentException('Fonte interna Fundeb inválida.');
        }
        $escolas = [];
        $mapas = [];
        foreach ($ponderadas['escolas'] as $id => $escola) {
            $projetada = $this->projetarFundebUnidade($escola, $universo['escolas'][$id]);
            $escolas[] = $projetada;
            $mapa = [];
            foreach ($projetada['segmentos'] as $linha) {
                $mapa[$this->fundebChave($linha)] = $linha;
            }
            $mapas[] = $mapa;
        }

        $rede = $this->projetarFundebUnidade($ponderadas['rede'], $universo['rede'], rede: true);
        foreach (['vaaf', 'vaat'] as $campo) {
            $rede[$campo] = $this->fundebRedeCelula($rede[$campo], array_column($escolas, $campo), decimal: true);
        }
        foreach ($rede['segmentos'] as &$linha) {
            $chave = $this->fundebChave($linha);
            foreach (['matriculas', 'vaaf', 'vaat'] as $campo) {
                $parcelas = [];
                foreach ($mapas as $i => $mapa) {
                    // O produtor lista todos os segmentos positivos da
                    // escola com simulação disponível. Ausência de linha
                    // nesse caso é ausência de contribuição, não uma
                    // célula ocultada; a projeção preserva todas as linhas.
                    $parcelas[] = $mapa[$chave][$campo] ?? ($escolas[$i]['estado'] === 'simulacao_local'
                        ? ['valor' => $campo === 'matriculas' ? 0 : '0.000000', 'motivo' => null]
                        : ['valor' => null, 'motivo' => 'indisponivel']);
                }
                $linha[$campo] = $this->fundebRedeCelula($linha[$campo], $parcelas, decimal: $campo !== 'matriculas');
            }
            // Manter juntas as três representações da mesma contagem.
            if ($linha['matriculas']['valor'] === null || $linha['vaaf']['valor'] === null || $linha['vaat']['valor'] === null) {
                foreach (['matriculas', 'vaaf', 'vaat'] as $campo) {
                    if ($linha[$campo]['valor'] !== null) {
                        $linha[$campo] = ['valor' => null, 'motivo' => 'supressao_complementar'];
                    }
                }
            }
        }
        unset($linha);
        foreach ($rede['pendencias'] as $motivo => &$celula) {
            // Ausência de pendência escolar é parcela menor que cinco
            // no contrato anterior, não autorização de divulgar a rede.
            $celula = $this->fundebRedeCelula($celula, array_map(
                fn (array $escola): array => $escola['pendencias'][$motivo] ?? $this->celula(null, 'grupo_pequeno'), $escolas));
        }
        unset($celula);

        return [
            'projetada_para_divulgacao' => true,
            'rede' => $rede,
            'escolas' => $escolas,
        ];
    }

    private function projetarFundebUnidade(array $unidade, array $universo, bool $rede = false): array
    {
        $total = $this->contagem($unidade['matriculas_incluidas'] ?? null);
        $motivoEscola = $this->motivo($this->contagem($universo['alunos_distintos'] ?? null));
        $valores = $motivos = $fatores = $linhas = [];
        $sensivelPequeno = false;
        foreach ($unidade['segmentos'] as $linha) {
            $n = $this->contagem($linha['matriculas'] ?? null);
            $grupo = $universo['segmentos'][$linha['segmento']] ?? [];
            $distintos = $this->contagem($grupo['alunos_distintos'] ?? null);
            $motivo = $this->motivo($n) ?? $this->motivo($distintos);
            $a = $this->fundebInteiro($linha['vaaf']);
            $t = $this->fundebInteiro($linha['vaat']);
            if ($n === null || $n === 0 || $a === null || $t === null || $a === 0 || $t === 0
                || $a % $n !== 0 || $t % $n !== 0) {
                $motivo = 'base_nao_comprovada';
            }
            $fatores[] = $motivo === 'base_nao_comprovada' ? null : [intdiv($a, $n), intdiv($t, $n)];
            $valores[] = $n;
            $motivos[] = $motivo;
            $linhas[] = $linha;
            if (in_array($linha['segmento'], ['educacao_especial', 'aee'], true) && $motivo !== null) {
                $sensivelPequeno = true;
            }
        }
        if ($sensivelPequeno) {
            foreach ($linhas as $i => $linha) {
                if (in_array($linha['segmento'], ['educacao_especial', 'aee'], true)) {
                    $motivos[$i] ??= 'supressao_complementar';
                }
            }
        }
        $ocultarTotal = $motivoEscola !== null;
        if ($ocultarTotal) {
            foreach ($motivos as &$motivo) {
                $motivo ??= 'supressao_complementar';
            }
            unset($motivo);
        } elseif (! $rede) {
            // As matrículas, não os alunos distintos, são aditivas.
            // Quando a partição é indisponível não anunciar o total.
            if ($total === null || $this->fundebSoma($valores) !== $total) {
                $ocultarTotal = true;
            }
            $motivosIniciais = $motivos;
            $this->completar($valores, $motivos, $total, $ocultarTotal);
            foreach (['vaaf', 'vaat'] as $campo) {
                if ($this->fundebInteiro($unidade[$campo]) !== $this->fundebSoma(array_map(
                    fn (array $linha): ?int => $this->fundebInteiro($linha[$campo]), $linhas))) {
                    $ocultarTotal = true;
                }
            }
            // Dois totais ponderados com fatores públicos podem resolver
            // duas incógnitas. Só preservar ambos se houver, para CADA
            // célula oculta, outra distribuição inteira que conserva as
            // três somas, as faixas, a presença da linha e a testemunha.
            if (! $ocultarTotal && $total !== null && ! $this->fundebAlternativas($valores, $motivos, $motivosIniciais, $fatores, $linhas, $total)) {
                $ocultarTotal = true;
            }
        }
        $motivoTotal = $ocultarTotal ? 'supressao_complementar' : null;
        $saida = [
            'estado' => $unidade['estado'],
            'motivo' => $unidade['motivo'],
            'vaaf' => $this->fundebDecimal($unidade['vaaf'], $motivoTotal),
            'vaat' => $this->fundebDecimal($unidade['vaat'], $motivoTotal),
            'segmentos' => [],
            'pendencias' => [],
        ];
        foreach ($linhas as $i => $linha) {
            $saida['segmentos'][] = [
                'segmento' => $linha['segmento'],
                'multiplicador' => $linha['multiplicador'],
                'matriculas' => $this->celula($valores[$i], $motivos[$i]),
                'vaaf' => $this->fundebDecimal($linha['vaaf'], $motivos[$i]),
                'vaat' => $this->fundebDecimal($linha['vaat'], $motivos[$i]),
            ];
        }
        foreach ($unidade['pendencias'] as $motivo => $n) {
            $n = $this->contagem($n);
            $saida['pendencias'][$motivo] = $this->celula($n, $this->motivo($n)
                ?? ($motivoEscola !== null ? 'supressao_complementar' : null));
        }

        return $saida;
    }

    /**
     * Prova conservadora de não unicidade. Transferir uma matrícula
     * entre duas linhas ocultas com o mesmo par de fatores e tipo
     * preserva a soma simples, VAAF e VAAT, inclusive multiplicadores.
     * Se não houver essa testemunha para cada linha, não publicar os
     * totais ponderados (não tentar resolver um sistema por float).
     */
    private function fundebAlternativas(array $valores, array $motivos, array $motivosIniciais, array $fatores, array $linhas, int $total): bool
    {
        $ocultos = array_keys(array_filter($motivos, fn (?string $m): bool => $m !== null));
        foreach ($ocultos as $i) {
            if ($fatores[$i] === null || ! in_array($motivos[$i], ['grupo_pequeno', 'supressao_complementar'], true)
                || ($motivos[$i] === 'grupo_pequeno' && $valores[$i] >= self::LIMITE)) {
                return false;
            }
            $alternativa = false;
            foreach ($ocultos as $j) {
                if ($i === $j || $fatores[$j] !== $fatores[$i] || $linhas[$j]['tipo'] !== $linhas[$i]['tipo']
                    || ! in_array($motivos[$j], ['grupo_pequeno', 'supressao_complementar'], true)
                    || ($motivos[$j] === 'grupo_pequeno' && $valores[$j] >= self::LIMITE)) {
                    continue;
                }
                // As linhas do produtor são estritamente positivas:
                // uma alternativa zero removeria a própria linha.
                foreach ([1, -1] as $delta) {
                    if (! $this->fundebPodeVariar($i, $delta, $valores, $motivos)
                        || ! $this->fundebPodeVariar($j, -$delta, $valores, $motivos)) {
                        continue;
                    }
                    $candidato = $valores;
                    $candidato[$i] += $delta;
                    $candidato[$j] -= $delta;
                    $reprojetados = $motivosIniciais;
                    $ocultarTotal = false;
                    $this->completar($candidato, $reprojetados, $total, $ocultarTotal);
                    if (! $ocultarTotal && $reprojetados === $motivos) {
                        $alternativa = true;
                        break 2;
                    }
                }
            }
            if (! $alternativa) {
                return false;
            }
        }

        return true;
    }

    private function fundebPodeVariar(int $i, int $delta, array $valores, array $motivos): bool
    {
        $n = $valores[$i] + $delta;
        if ($motivos[$i] === 'grupo_pequeno') {
            return $n >= 1 && $n < self::LIMITE;
        }
        if ($n < self::LIMITE) {
            return false;
        }
        foreach ($valores as $j => $valor) {
            if ($motivos[$j] === null && ($n > $valor || ($n === $valor && $i > $j))) {
                return false;
            }
        }

        return true;
    }

    private function fundebChave(array $linha): string
    {
        return $linha['segmento'].'|'.($linha['multiplicador'] ?? '');
    }

    private function fundebDecimal(?string $decimal, ?string $motivo): array
    {
        if ($decimal === null) {
            return ['valor' => null, 'motivo' => 'indisponivel'];
        }
        if ($this->fundebInteiro($decimal) === null) {
            return ['valor' => null, 'motivo' => 'base_nao_comprovada'];
        }

        return ['valor' => $motivo === null ? $decimal : null, 'motivo' => $motivo];
    }

    // Dois fatores em milésimos: o produtor usa seis casas exatas.
    private function fundebInteiro(?string $decimal): ?int
    {
        if ($decimal === null || preg_match('/\A(?:0|[1-9][0-9]*)\.[0-9]{6}\z/D', $decimal) !== 1) {
            return null;
        }
        $digitos = ltrim(str_replace('.', '', $decimal), '0');
        $limite = (string) PHP_INT_MAX;
        if (strlen($digitos) > strlen($limite) || (strlen($digitos) === strlen($limite) && strcmp($digitos, $limite) > 0)) {
            return null;
        }

        return (int) $digitos;
    }

    private function fundebSoma(array $valores): ?int
    {
        $soma = 0;
        foreach ($valores as $n) {
            if (! is_int($n) || $n < 0 || $n > PHP_INT_MAX - $soma) {
                return null;
            }
            $soma += $n;
        }

        return $soma;
    }

    private function fundebRedeCelula(array $celula, array $escolas, bool $decimal = false): array
    {
        if (in_array($celula['motivo'], ['indisponivel', 'base_nao_comprovada'], true)) {
            return $celula;
        }
        if (! $decimal) {
            return $this->alfabetizacaoRedeCelula($celula, $escolas);
        }
        $total = $this->fundebInteiro($celula['valor']);
        $soma = $this->fundebSoma(array_map(fn (array $e): ?int => $this->fundebInteiro($e['valor']), $escolas));
        if ($total === null || $soma !== $total) {
            return ['valor' => null, 'motivo' => 'supressao_complementar'];
        }

        return $celula;
    }

    public const ETAPAS_TEMPO_INTEGRAL = [
        'creche' => 'Creche', 'pre_escola' => 'Pré-escola', 'fundamental_iniciais' => 'Fundamental - anos iniciais',
        'fundamental_finais' => 'Fundamental - anos finais', 'eja' => 'EJA', 'sem_etapa' => 'Etapa não comprovada',
    ];

    public const ESTADOS_TEMPO_INTEGRAL = [
        'integral_comprovado' => 'Integral comprovado', 'parcial_comprovado' => 'Parcial comprovado',
        'inferido' => 'Deduzido', 'desconhecido' => 'Sem informação', 'divergente' => 'Diferente',
    ];

    /**
     * Uma partição de etapa x estado, com pessoas e vínculos publicados
     * juntos somente se a aditividade de pessoas estiver comprovada.
     * Não divulgar marginais de etapas/estados: elas permitiriam resolver
     * células ocultas por equações. Na rede, somente totais redundantes
     * com as escolas divulgáveis; não permitir dedução por subtração.
     */
    public function paraTempoIntegral(array $dados): array
    {
        if (($dados['uso_interno'] ?? false) !== true || ($dados['exige_projecao_de_divulgacao'] ?? false) !== true
            || ! is_array($dados['escolas'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna de tempo integral inválida.');
        }
        $saida = ['projetada_para_divulgacao' => true, 'disponivel' => ($dados['disponivel'] ?? false) === true,
            'escolas' => [], 'rede' => null];
        if (! $saida['disponivel']) {
            return $saida;
        }
        foreach ($dados['escolas'] as $unidade) {
            $saida['escolas'][] = $this->projetarTempoIntegralUnidade($unidade);
        }
        $rede = $dados['rede'] ?? [];
        $n = $this->contagem($rede['pessoas_distintas'] ?? null);
        $v = $this->contagem($rede['vinculos'] ?? null);
        $visiveis = array_column(array_column($saida['escolas'], 'total'), 'valor');
        $motivo = $this->motivo($n);
        if ($motivo === null && ($n !== $v || in_array(null, $visiveis, true) || $n !== array_sum($visiveis))) {
            $motivo = 'supressao_complementar';
        }
        $saida['rede'] = $this->celula($n, $motivo);

        return $saida;
    }

    private function projetarTempoIntegralUnidade(array $unidade): array
    {
        $n = $this->contagem($unidade['pessoas_distintas'] ?? null);
        $v = $this->contagem($unidade['vinculos'] ?? null);
        $motivo = $this->motivo($n);
        $valores = [];
        $motivos = [];
        foreach (self::ETAPAS_TEMPO_INTEGRAL as $etapa => $rotulo) {
            foreach (self::ESTADOS_TEMPO_INTEGRAL as $estado => $titulo) {
                $celula = $unidade['etapas'][$etapa]['estados'][$estado] ?? [];
                $pessoas = $this->contagem($celula['pessoas_distintas'] ?? null);
                $vinculos = $this->contagem($celula['vinculos'] ?? null);
                $valores[] = $pessoas;
                $motivos[] = $this->motivo($pessoas);
                // Sem aditividade não é seguro publicar dois totais com
                // sobreposição ou permitir obter o número de duplicatas.
                if ($pessoas !== $vinculos) {
                    $motivo ??= 'supressao_complementar';
                }
            }
        }
        if ($n !== $v || in_array(null, $valores, true) || $n !== array_sum($valores)) {
            $motivo ??= 'base_nao_comprovada';
        }
        $ocultar = $motivo !== null;
        if (! $ocultar) {
            $this->completar($valores, $motivos, $n, $ocultar);
        }
        if ($ocultar) {
            return ['total' => $this->celula($n, $motivo ?? 'supressao_complementar'), 'etapas' => []];
        }
        $etapas = [];
        $i = 0;
        foreach (self::ETAPAS_TEMPO_INTEGRAL as $etapa => $rotulo) {
            foreach (self::ESTADOS_TEMPO_INTEGRAL as $estado => $titulo) {
                $etapas[$etapa][$estado] = $this->celula($valores[$i], $motivos[$i]);
                $i++;
            }
        }

        return ['total' => $this->celula($n, null), 'etapas' => $etapas];
    }

    private const COBERTURA_BUSCA_ATIVA = [
        'elegiveis', 'com_triagem_comparavel', 'sem_triagem_comparavel', 'universo_indeterminado', 'fora_escopo',
    ];

    private const TRIAGENS_BUSCA_ATIVA = [
        'ambas_sinalizam', 'somente_legada', 'somente_atual', 'nenhuma_sinaliza_nas_marcas',
    ];

    private const TITULARIDADE_BUSCA_ATIVA = [
        'abertos_ou_encaminhados', 'titularidade_comprovada', 'pendentes', 'estado_indeterminado',
    ];

    private const DOCUMENTOS_BUSCA_ATIVA = [
        'sem_envio_registrado', 'sem_recibo_registrado', 'sem_trilha_de_entrega', 'com_recibo_registrado',
    ];

    private const PENDENCIAS_UNIVERSO_BUSCA_ATIVA = [
        'alocacao_ou_janela_nao_comprovada', 'conflito_de_vinculos', 'tipo_curricular_nao_comprovado',
    ];

    private const PENDENCIAS_COBERTURA_BUSCA_ATIVA = [
        'calendario_sem_registro_explicito', 'modalidade_nao_comprovada', 'marca_nao_reconhecida',
        'triagem_legada_sem_denominador', 'marcas_concorrentes_na_turma', 'dias_sem_marca_na_triagem_atual',
        'triagem_atual_sem_marcas_no_mes', 'triagem_atual_nao_comprovada',
    ];

    private const PENDENCIAS_TITULARIDADE_BUSCA_ATIVA = [
        'escopo_do_caso_divergente', 'outro_vinculo_vigente_no_corte', 'titularidade_no_corte_nao_comprovada',
    ];

    /**
     * Projeção de uma fotografia interna já autorizada. As partições
     * compartilham totais entre grupos; nenhuma marginal ou duplicata de
     * pendência acrescenta uma equação para recuperar parcela protegida.
     * A rede só repete valores divulgados por todas as escolas.
     */
    public function paraBuscaAtiva(array $dados): array
    {
        if (($dados['uso_interno'] ?? false) !== true
            || ($dados['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($dados['projetada_para_divulgacao'] ?? false) === true
            || ($dados['estado_regra_juridica'] ?? null) !== 'provisorio_B04'
            || ! is_array($dados['escolas'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna de busca ativa inválida.');
        }

        $disponivel = ($dados['disponivel'] ?? false) === true;
        $saida = [
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'projetada_para_divulgacao' => true,
            'estado_regra_juridica' => 'provisorio_B04',
            'rotulo' => 'Diagnóstico provisório de triagens na emissão, não frequência oficial, gatilho jurídico ou ausência de risco.',
            'disponivel' => $disponivel,
            'motivo' => $disponivel ? null : 'corte_indisponivel',
            'escolas' => [], 'rede' => null,
        ];
        if (is_int($dados['ano_letivo'] ?? null) && $dados['ano_letivo'] >= 1 && $dados['ano_letivo'] <= 9999) {
            $saida['ano_letivo'] = $dados['ano_letivo'];
        }
        foreach (['corte', 'atributos_na_emissao'] as $campo) {
            $saida[$campo] = $this->dataAlfabetizacao($dados[$campo] ?? null);
        }
        if (! $disponivel || $dados['escolas'] === []) {
            if ($disponivel) {
                $saida['motivo'] = 'sem_escolas_no_escopo';
            }

            return $saida;
        }

        foreach ($dados['escolas'] as $escola) {
            $saida['escolas'][] = $this->projetarBuscaAtivaUnidade($escola);
        }
        $rede = $this->projetarBuscaAtivaUnidade($dados['rede'] ?? []);
        foreach ($rede as $grupo => &$campos) {
            foreach ($campos as $campo => &$celula) {
                if ($campo === 'pendencias') {
                    foreach ($celula as $chave => &$pendencia) {
                        $pendencia = $this->buscaAtivaRedeCelula($pendencia,
                            array_map(fn (array $u): array => $u[$grupo]['pendencias'][$chave], $saida['escolas']));
                    }
                    unset($pendencia);
                } elseif (! in_array($campo, ['motivo', 'cobertura_pct'], true)) {
                    $celula = $this->buscaAtivaRedeCelula($celula,
                        array_map(fn (array $u): array => $u[$grupo][$campo], $saida['escolas']));
                }
            }
            unset($celula);
        }
        unset($campos);
        $rede['cobertura']['cobertura_pct'] = $this->buscaAtivaPercentual(
            $rede['cobertura']['com_triagem_comparavel'], $rede['cobertura']['elegiveis']);
        $saida['rede'] = $rede;

        return $saida;
    }

    private function projetarBuscaAtivaUnidade(array $unidade): array
    {
        $c = $unidade['cobertura'] ?? [];
        $t = $unidade['triagens'] ?? [];
        $casos = $unidade['titularidade'] ?? [];
        $docs = $unidade['documentos'] ?? [];
        $pequena = $this->celula(null, 'supressao_complementar');
        $indisponivel = $this->celula(null, 'base_nao_comprovada');
        $semTriagem = $this->celula(null, 'sem_triagens_comparaveis');
        $r = [
            'cobertura' => array_fill_keys(self::COBERTURA_BUSCA_ATIVA, $indisponivel),
            'triagens' => array_fill_keys([...self::TRIAGENS_BUSCA_ATIVA, 'divergentes', 'indeterminadas'], $indisponivel),
            'titularidade' => array_fill_keys(self::TITULARIDADE_BUSCA_ATIVA, $indisponivel),
            'documentos' => array_fill_keys(['emitidos_nao_revogados', 'revogados', 'indeterminados', ...self::DOCUMENTOS_BUSCA_ATIVA], $indisponivel),
        ];
        $r['cobertura']['pendencias'] = array_fill_keys([...self::PENDENCIAS_UNIVERSO_BUSCA_ATIVA, ...self::PENDENCIAS_COBERTURA_BUSCA_ATIVA], $indisponivel);
        $r['triagens']['pendencias'] = array_fill_keys(['criterio_legado_exclusivo', 'criterio_atual_exclusivo'], $indisponivel);
        $r['titularidade']['pendencias'] = array_fill_keys(['estado_do_caso_no_corte_nao_comprovado', ...self::PENDENCIAS_TITULARIDADE_BUSCA_ATIVA], $indisponivel);
        $r['documentos']['pendencias'] = array_fill_keys(['emissao_ou_escopo_nao_comprovado', 'eca_sem_trilha_de_entrega_no_legado',
            'envio_nao_comprovado_no_corte', 'recibo_nao_comprovado_no_corte'], $indisponivel);

        // E = C + S; S reaparece nas triagens. Se uma parcela é pequena,
        // ocultar C/S juntos (sem anunciar a faixa de cada um), e também
        // todos os seus descendentes, duplicatas e pendências sobrepostas.
        $n = $this->contagem($c['elegiveis'] ?? null);
        $com = $this->contagem($c['com_triagem_comparavel'] ?? null);
        $sem = $this->contagem($c['sem_triagem_comparavel'] ?? null);
        $i = $this->contagem($t['indeterminadas'] ?? null);
        $r['triagens']['motivo'] = 'base_nao_comprovada';
        if ($n !== null && $com !== null && $sem !== null && $com <= $n && $n - $com === $sem && $i === $sem) {
            $r['cobertura']['elegiveis'] = $this->celula($n, $this->motivo($n));
            $r['triagens']['motivo'] = $com === 0 ? 'sem_triagens_comparaveis' : null;
            if ($com === 0) {
                // Indisponibilidade sem observações, não uma célula
                // protegida. Não distinguir E=0 de E pequeno por rótulo.
                $r['cobertura']['com_triagem_comparavel'] = $semTriagem;
                $r['cobertura']['sem_triagem_comparavel'] = $this->celula($sem, $this->motivo($sem));
                $r['triagens']['indeterminadas'] = $r['cobertura']['sem_triagem_comparavel'];
                foreach ([...self::TRIAGENS_BUSCA_ATIVA, 'divergentes'] as $campo) {
                    $r['triagens'][$campo] = $semTriagem;
                }
                $r['triagens']['pendencias'] = array_fill_keys(array_keys($r['triagens']['pendencias']), $semTriagem);
            } elseif ($this->motivo($n) !== null || $this->motivo($com) !== null || $this->motivo($sem) !== null) {
                $r['cobertura']['com_triagem_comparavel'] = $pequena;
                $r['cobertura']['sem_triagem_comparavel'] = $pequena;
                foreach ([...self::TRIAGENS_BUSCA_ATIVA, 'divergentes', 'indeterminadas'] as $campo) {
                    $r['triagens'][$campo] = $pequena;
                }
                $r['triagens']['pendencias'] = array_fill_keys(array_keys($r['triagens']['pendencias']), $pequena);
            } else {
                $r['cobertura']['com_triagem_comparavel'] = $this->celula($com, null);
                $r['cobertura']['sem_triagem_comparavel'] = $this->celula($sem, null);
                $r['triagens']['indeterminadas'] = $r['cobertura']['sem_triagem_comparavel'];
                $particao = $this->buscaAtivaParticao($t, self::TRIAGENS_BUSCA_ATIVA, $com, $r['cobertura']['com_triagem_comparavel']);
                foreach ($particao as $campo => $celula) {
                    $r['triagens'][$campo] = $celula;
                }
                // D = L + A: só repetir D se ambas as parcelas forem
                // públicas. Nem o motivo da máscara deve revelar sua faixa.
                $l = $particao['somente_legada']['valor'];
                $a = $particao['somente_atual']['valor'];
                $d = $this->contagem($t['divergentes'] ?? null);
                $r['triagens']['divergentes'] = $l !== null && $a !== null
                    ? ($d === $l + $a ? $this->celula($d, $this->motivo($d)) : $indisponivel) : $pequena;
                foreach (['criterio_legado_exclusivo' => 'somente_legada', 'criterio_atual_exclusivo' => 'somente_atual'] as $motivo => $campo) {
                    $r['triagens']['pendencias'][$motivo] = $this->buscaAtivaDuplicata($t['pendencias'] ?? [], $motivo, $particao[$campo]);
                }
            }

            // Os motivos de cobertura se sobrepõem. Vários implicam S e
            // dois deles têm união S. Sem prova de independência, não
            // publicar parcialmente esse conjunto de motivos: evita novas
            // restrições por inclusão/exclusão sobre uma parcela oculta.
            $pendencias = $this->buscaAtivaValores($c['pendencias'] ?? [], self::PENDENCIAS_COBERTURA_BUSCA_ATIVA, true);
            $publicar = $r['cobertura']['elegiveis']['valor'] !== null
                && $r['cobertura']['sem_triagem_comparavel']['valor'] !== null
                && ($com === 0 || $r['cobertura']['com_triagem_comparavel']['valor'] !== null)
                && ! in_array(null, $pendencias, true);
            foreach ($pendencias as $valor) {
                $publicar = $publicar && $this->motivo($valor) === null && $valor <= $n;
            }
            foreach ($pendencias as $motivo => $valor) {
                $r['cobertura']['pendencias'][$motivo] = $publicar
                    ? $this->celula($valor, null) : $pequena;
            }
        }
        $r['cobertura']['cobertura_pct'] = $this->buscaAtivaPercentual(
            $r['cobertura']['com_triagem_comparavel'], $r['cobertura']['elegiveis']);

        // Os candidatos indeterminados (três motivos exclusivos) e as
        // atividades adicionais são independentes da partição curricular.
        foreach (['universo_indeterminado', 'fora_escopo'] as $campo) {
            $valor = $this->contagem($c[$campo] ?? null);
            $r['cobertura'][$campo] = $this->celula($valor, $this->motivo($valor));
        }
        foreach ($this->buscaAtivaParticao($c['pendencias'] ?? [], self::PENDENCIAS_UNIVERSO_BUSCA_ATIVA,
            $this->contagem($c['universo_indeterminado'] ?? null), $r['cobertura']['universo_indeterminado'], true) as $motivo => $celula) {
            $r['cobertura']['pendencias'][$motivo] = $celula;
        }

        $abertos = $this->contagem($casos['abertos_ou_encaminhados'] ?? null);
        $r['titularidade']['abertos_ou_encaminhados'] = $this->celula($abertos, $this->motivo($abertos));
        foreach ($this->buscaAtivaParticao($casos, ['titularidade_comprovada', 'pendentes'], $abertos,
            $r['titularidade']['abertos_ou_encaminhados']) as $campo => $celula) {
            $r['titularidade'][$campo] = $celula;
        }
        foreach ($this->buscaAtivaParticao($casos['pendencias'] ?? [], self::PENDENCIAS_TITULARIDADE_BUSCA_ATIVA,
            $this->contagem($casos['pendentes'] ?? null), $r['titularidade']['pendentes'], true) as $motivo => $celula) {
            $r['titularidade']['pendencias'][$motivo] = $celula;
        }
        $estado = $this->contagem($casos['estado_indeterminado'] ?? null);
        $r['titularidade']['estado_indeterminado'] = $this->celula($estado, $this->motivo($estado));
        $r['titularidade']['pendencias']['estado_do_caso_no_corte_nao_comprovado'] = $this->buscaAtivaDuplicata(
            $casos['pendencias'] ?? [], 'estado_do_caso_no_corte_nao_comprovado', $r['titularidade']['estado_indeterminado']);

        foreach (['emitidos_nao_revogados', 'revogados', 'indeterminados'] as $campo) {
            $valor = $this->contagem($docs[$campo] ?? null);
            $r['documentos'][$campo] = $this->celula($valor, $this->motivo($valor));
        }
        foreach ($this->buscaAtivaParticao($docs, self::DOCUMENTOS_BUSCA_ATIVA,
            $this->contagem($docs['emitidos_nao_revogados'] ?? null), $r['documentos']['emitidos_nao_revogados']) as $campo => $celula) {
            $r['documentos'][$campo] = $celula;
        }
        foreach (['emissao_ou_escopo_nao_comprovado' => 'indeterminados', 'eca_sem_trilha_de_entrega_no_legado' => 'sem_trilha_de_entrega',
            'envio_nao_comprovado_no_corte' => 'sem_envio_registrado', 'recibo_nao_comprovado_no_corte' => 'sem_recibo_registrado'] as $motivo => $campo) {
            $r['documentos']['pendencias'][$motivo] = $this->buscaAtivaDuplicata($docs['pendencias'] ?? [], $motivo, $r['documentos'][$campo]);
        }

        return $r;
    }

    private function buscaAtivaValores(array $bruto, array $chaves, bool $pendencias = false): array
    {
        $valores = [];
        foreach ($chaves as $chave) {
            $valores[$chave] = $this->contagem($bruto[$chave] ?? ($pendencias ? 0 : null));
        }

        return $valores;
    }

    private function buscaAtivaParticao(array $bruto, array $chaves, ?int $total, array $pai, bool $pendencias = false): array
    {
        $valores = array_values($this->buscaAtivaValores($bruto, $chaves, $pendencias));
        if ($total === null || in_array(null, $valores, true) || array_sum($valores) !== $total) {
            return array_fill_keys($chaves, $this->celula(null, 'base_nao_comprovada'));
        }
        if ($pai['valor'] === null) {
            return array_fill_keys($chaves, $this->celula(null, 'supressao_complementar'));
        }
        $motivos = array_map(fn (int $n): ?string => $this->motivo($n), $valores);
        $ocultarTotal = false;
        $this->completar($valores, $motivos, $total, $ocultarTotal);
        if ($ocultarTotal) {
            // Pai compartilhado: não anunciar faixas que fixem uma
            // parcela. O pai permanece, toda a distribuição é mascarada.
            return array_fill_keys($chaves, $this->celula(null, 'supressao_complementar'));
        }
        $r = [];
        foreach ($chaves as $i => $chave) {
            $r[$chave] = $this->celula($valores[$i], $motivos[$i]);
        }

        return $r;
    }

    private function buscaAtivaDuplicata(array $pendencias, string $motivo, array $origem): array
    {
        // Repetir só o que já é público; não tornar o motivo da
        // pendência uma segunda fonte de informação sobre a célula.
        if ($origem['valor'] === null) {
            return $this->celula(null, $origem['motivo'] === 'base_nao_comprovada'
                ? 'base_nao_comprovada' : 'supressao_complementar');
        }
        $valor = $this->contagem($pendencias[$motivo] ?? 0);

        return $valor === $origem['valor'] ? $origem : $this->celula(null, 'base_nao_comprovada');
    }

    private function buscaAtivaRedeCelula(array $rede, array $escolas): array
    {
        if (in_array($rede['motivo'], ['sem_triagens_comparaveis', 'base_nao_comprovada'], true)) {
            return $rede;
        }
        $valores = array_column($escolas, 'valor');
        if ($rede['valor'] === null || in_array(null, $valores, true) || $rede['valor'] !== array_sum($valores)) {
            return $this->celula(null, 'supressao_complementar');
        }

        return $rede;
    }

    private function buscaAtivaPercentual(array $com, array $total): array
    {
        if ($com['motivo'] === 'sem_triagens_comparaveis') {
            return $this->celula(null, 'sem_triagens_comparaveis');
        }

        return $this->alfabetizacaoPercentual($com, $total);
    }

    private const CAMPOS_EDUCACAO_ESPECIAL = [
        'universo' => ['elegiveis', 'curriculares', 'aee', 'indeterminados', 'fora_escopo'],
        'cadastro' => ['declarados', 'sem_informacao', 'inconsistentes'],
        'comparacao_curricular' => [
            'publico_declarado_com_oferta_comprovada', 'publico_declarado_sem_oferta_comprovada',
            'oferta_comprovada_sem_publico_declarado', 'publico_e_oferta_indeterminados',
            'participacao_declarada_com_oferta_comprovada', 'participacao_declarada_sem_oferta_comprovada',
            'oferta_comprovada_sem_participacao_declarada',
        ],
        'oferta' => ['vinculos_tipo_5_comprovados', 'com_publico_declarado', 'sem_publico_declarado'],
        'fontes_temporais' => [],
        'mapeamento' => [],
    ];

    private const PENDENCIAS_EDUCACAO_ESPECIAL = [
        'universo' => ['alocacao_ou_janela_nao_comprovada', 'tipo_nao_comprovado', 'conflito_de_vinculos_curriculares'],
        'cadastro' => [
            'cadastro_ausente', 'lista_estruturada_invalida_ou_duplicada', 'situacao_aee_invalida',
            'situacao_aee_desconhecida', 'apoio_desconhecido', 'participacao_sem_escola_declarada',
            'dados_aee_sem_situacao_participa', 'registro_vazio_sem_negativa_confirmada',
        ],
        'comparacao_curricular' => [
            'oferta_aee_nao_comprovada_no_escopo', 'aee_sem_publico_declarado',
            'participacao_sem_alocacao_tipo_5_no_escopo', 'situacao_aee_nao_confere_com_oferta',
        ],
        'oferta' => [
            'aee_sem_publico_declarado', 'aee_sem_curricular_comprovado_no_escopo', 'aee_multiplo_no_escopo',
            'aee_sem_participacao_declarada', 'escola_ofertante_diverge_da_declarada',
        ],
        'fontes_temporais' => [
            'escola_declarada_fora_do_escopo', 'escola_declarada_sem_oferta_correspondente',
            'inicio_aee_desconhecido', 'inicio_aee_posterior_ao_corte', 'cadastro_sem_vigencia_historica',
            'registro_temporal_nao_comprovado', 'cadastro_registrado_ou_alterado_apos_corte',
            'atividade_global_sem_vigencia_por_oferta', 'classe_especial_atributo_na_emissao',
        ],
        'mapeamento' => [
            'registro_30_17_29_desconhecidos', 'registro_30_17_2_publico_nao_declarado',
            'categoria_sem_mapeamento_estruturado_v6', 'registro_30_17_desconhecido', 'registro_30_29_desconhecido',
            'registro_30_49_negativa_nao_comprovada', 'registro_30_recurso_incompativel_v6_provisorio',
            'registro_60_10_20_atividade_nao_comprovada',
        ],
    ];

    /**
     * Fotografia interna, por vínculo, não por pessoa distinta. Não
     * publicar marginais sensíveis que permitam recompor outra seção.
     * A rede não acrescenta nenhuma contagem às escolas divulgadas.
     */
    public function paraEducacaoEspecial(array $dados): array
    {
        if (($dados['uso_interno'] ?? false) !== true
            || ($dados['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($dados['projetada_para_divulgacao'] ?? false) === true
            || ($dados['unidade'] ?? null) !== 'vinculos'
            || ($dados['estado_mapeamento'] ?? null) !== 'provisorio_S03'
            || ($dados['estado_vigencia_cadastro'] ?? null) !== 'desconhecido'
            || ! is_array($dados['escolas'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna de educação especial inválida.');
        }

        $disponivel = ($dados['disponivel'] ?? false) === true;
        $saida = [
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'projetada_para_divulgacao' => true,
            'unidade' => 'vinculos',
            'estado_mapeamento' => 'provisorio_S03',
            'estado_vigencia_cadastro' => 'desconhecido',
            'rotulo' => 'Cadastro declarado na emissão versus alocação AEE no corte; diagnóstico provisório, não prova de execução ou direito a repasse.',
            'disponivel' => $disponivel, 'motivo' => $disponivel ? null : 'corte_indisponivel',
            'escolas' => [], 'rede' => null,
        ];
        foreach (['ano_letivo', 'ano_leiaute'] as $campo) {
            if (is_int($dados[$campo] ?? null) && $dados[$campo] >= 1 && $dados[$campo] <= 9999) {
                $saida[$campo] = $dados[$campo];
            }
        }
        foreach (['corte', 'atributos_na_emissao'] as $campo) {
            $saida[$campo] = $this->dataAlfabetizacao($dados[$campo] ?? null);
        }
        if (! $disponivel || $dados['escolas'] === []) {
            if ($disponivel) {
                $saida['motivo'] = 'sem_escolas_no_escopo';
            }

            return $saida;
        }

        foreach ($dados['escolas'] as $escola) {
            $saida['escolas'][] = $this->projetarEducacaoEspecialUnidade($escola);
        }
        $rede = $this->projetarEducacaoEspecialUnidade($dados['rede'] ?? []);
        foreach ($rede as $grupo => &$campos) {
            foreach ($campos as $campo => &$celula) {
                if ($campo === 'pendencias') {
                    foreach ($celula as $chave => &$pendencia) {
                        $pendencia = $this->alfabetizacaoRedeCelula($pendencia,
                            array_map(fn (array $u): array => $u[$grupo]['pendencias'][$chave], $saida['escolas']));
                    }
                    unset($pendencia);
                } elseif ($campo !== 'cobertura_pct') {
                    $celula = $this->alfabetizacaoRedeCelula($celula,
                        array_map(fn (array $u): array => $u[$grupo][$campo], $saida['escolas']));
                }
            }
            unset($celula);
        }
        unset($campos);

        // As máscaras de bloco devem valer também após a comparação
        // célula a célula da rede, inclusive quando uma soma diverge.
        $this->coordenarEducacaoEspecial($rede);
        $rede['cadastro']['cobertura_pct'] = $this->alfabetizacaoPercentual(
            $rede['cadastro']['declarados'], $rede['universo']['elegiveis']);
        $saida['rede'] = $rede;

        return $saida;
    }

    private function projetarEducacaoEspecialUnidade(array $unidade): array
    {
        $bruto = [];
        $r = [];
        // Lista fechada inclusive para pendências ausentes. Não devolver
        // chaves desconhecidas, categorias de saúde ou texto do produtor.
        foreach (self::CAMPOS_EDUCACAO_ESPECIAL as $grupo => $campos) {
            foreach ($campos as $campo) {
                $n = $this->contagem($unidade[$grupo][$campo] ?? null);
                $bruto[$grupo][$campo] = $n;
                $r[$grupo][$campo] = $this->celula($n, $this->motivo($n));
            }
            foreach (self::PENDENCIAS_EDUCACAO_ESPECIAL[$grupo] as $campo) {
                $n = $this->contagem($unidade[$grupo]['pendencias'][$campo] ?? 0);
                $bruto[$grupo]['pendencias'][$campo] = $n;
                $r[$grupo]['pendencias'][$campo] = $this->celula($n, $this->motivo($n));
            }
        }

        $u = $bruto['universo'];
        $c = $bruto['cadastro'];
        $o = $bruto['oferta'];
        $t = $bruto['comparacao_curricular'];
        $e = $u['elegiveis'];
        $this->educacaoEspecialParticao($r['universo'], $u, ['curriculares', 'aee'], $e, $r['universo']['elegiveis']);
        $this->educacaoEspecialParticao($r['cadastro'], $c, self::CAMPOS_EDUCACAO_ESPECIAL['cadastro'], $e, $r['universo']['elegiveis']);
        $this->educacaoEspecialParticao($r['universo']['pendencias'], $u['pendencias'],
            self::PENDENCIAS_EDUCACAO_ESPECIAL['universo'], $u['indeterminados'], $r['universo']['indeterminados']);

        // As duas primeiras categorias de cada comparação podem ser
        // estruturalmente nulas (nenhuma declaração). O grupo fica
        // indisponível/protegido, sem converter ausência em zero.
        $curriculares = array_intersect_key($t, array_flip(array_slice(self::CAMPOS_EDUCACAO_ESPECIAL['comparacao_curricular'], 0, 4)));
        $participacao = array_intersect_key($t, array_flip(array_slice(self::CAMPOS_EDUCACAO_ESPECIAL['comparacao_curricular'], 4)));
        if (! $this->educacaoEspecialSoma($curriculares, $u['curriculares'])
            || in_array(null, $participacao, true) || array_sum($participacao) > $u['curriculares']
            || ($t['participacao_declarada_com_oferta_comprovada'] ?? 0) + ($t['oferta_comprovada_sem_participacao_declarada'] ?? 0)
                !== ($t['publico_declarado_com_oferta_comprovada'] ?? 0) + ($t['oferta_comprovada_sem_publico_declarado'] ?? 0)
            || ! $this->educacaoEspecialDuplicatas($t, [
                'oferta_aee_nao_comprovada_no_escopo' => 'publico_declarado_sem_oferta_comprovada',
                'aee_sem_publico_declarado' => 'oferta_comprovada_sem_publico_declarado',
                'participacao_sem_alocacao_tipo_5_no_escopo' => 'participacao_declarada_sem_oferta_comprovada',
                'situacao_aee_nao_confere_com_oferta' => 'oferta_comprovada_sem_participacao_declarada',
            ])) {
            $this->mascararEducacaoEspecialGrupo($r['comparacao_curricular'], in_array(null, $curriculares, true) || in_array(null, $participacao, true)
                ? 'supressao_complementar' : 'base_nao_comprovada');
        }
        if ($o['vinculos_tipo_5_comprovados'] !== $u['aee']
            || ! $this->educacaoEspecialSoma([$o['com_publico_declarado'], $o['sem_publico_declarado']], $u['aee'])
            || ! $this->educacaoEspecialDuplicatas($o, ['aee_sem_publico_declarado' => 'sem_publico_declarado'])) {
            $this->mascararEducacaoEspecialGrupo($r['oferta'], 'base_nao_comprovada');
        }

        // Um motivo pode ser contado por vínculo ao mesmo tempo que
        // outros motivos. Não são partições. Validar limites e duplicatas
        // exatas antes de permitir o bloco de pendências sobrepostas.
        foreach ([
            'cadastro' => $e, 'comparacao_curricular' => $u['curriculares'],
            'oferta' => $u['aee'], 'fontes_temporais' => $e, 'mapeamento' => $e,
        ] as $grupo => $limite) {
            foreach ($bruto[$grupo]['pendencias'] as $n) {
                if ($limite === null || $n === null || $n > $limite) {
                    $this->mascararEducacaoEspecialGrupo($r[$grupo]['pendencias'], 'base_nao_comprovada');
                    break;
                }
            }
        }
        $cp = $c['pendencias'];
        $fp = $bruto['fontes_temporais']['pendencias'];
        $mp = $bruto['mapeamento']['pendencias'];
        if (! $this->educacaoEspecialSoma([$cp['cadastro_ausente'], $cp['registro_vazio_sem_negativa_confirmada']], $c['sem_informacao'])
            || $cp['cadastro_ausente'] !== $mp['registro_30_17_29_desconhecidos']
            || $cp['lista_estruturada_invalida_ou_duplicada'] !== $mp['categoria_sem_mapeamento_estruturado_v6']
            || ! $this->educacaoEspecialSoma([$cp['cadastro_ausente'], $fp['cadastro_sem_vigencia_historica']], $e)) {
            foreach (['cadastro', 'fontes_temporais', 'mapeamento'] as $grupo) {
                $this->mascararEducacaoEspecialGrupo($r[$grupo]['pendencias'], 'base_nao_comprovada');
            }
        }

        $this->coordenarEducacaoEspecial($r);
        $r['cadastro']['cobertura_pct'] = $this->alfabetizacaoPercentual($r['cadastro']['declarados'], $r['universo']['elegiveis']);

        return $r;
    }

    private function educacaoEspecialSoma(array $valores, ?int $total): bool
    {
        return $total !== null && ! in_array(null, $valores, true) && array_sum($valores) === $total;
    }

    private function educacaoEspecialParticao(array &$saida, array $bruto, array $campos, ?int $total, array $pai): void
    {
        $valores = array_map(fn (string $campo): ?int => $bruto[$campo], $campos);
        if (! $this->educacaoEspecialSoma($valores, $total)) {
            $motivo = 'base_nao_comprovada';
        } elseif ($pai['valor'] === null || array_filter($valores, fn (int $n): bool => $this->motivo($n) !== null) !== []) {
            // Totais compartilhados com outras seções e motivos
            // sobrepostos: não anunciar qual das parcelas é pequena.
            $motivo = 'supressao_complementar';
        } else {
            return;
        }
        foreach ($campos as $campo) {
            $saida[$campo] = $this->celula(null, $motivo);
        }
    }

    private function educacaoEspecialDuplicatas(array $grupo, array $mapa): bool
    {
        foreach ($mapa as $pendencia => $campo) {
            if ($grupo[$campo] === null || $grupo['pendencias'][$pendencia] !== $grupo[$campo]) {
                return false;
            }
        }

        return true;
    }

    /** Cada célula é uma contagem ou um subgrupo de células. */
    private function educacaoEspecialGrupoPublico(array $grupo): bool
    {
        foreach ($grupo as $campo => $celula) {
            if ($campo === 'pendencias') {
                if (! $this->educacaoEspecialGrupoPublico($celula)) {
                    return false;
                }
            } elseif ($celula['valor'] === null) {
                return false;
            }
        }

        return true;
    }

    private function mascararEducacaoEspecialGrupo(array &$grupo, string $motivo = 'supressao_complementar'): void
    {
        foreach ($grupo as $campo => &$celula) {
            if ($campo === 'pendencias') {
                $this->mascararEducacaoEspecialGrupo($celula, $motivo);
            } else {
                // Não anunciar faixas primárias de uma máscara integral.
                // Indisponibilidade de uma base nula permanece distinta.
                $celula = $this->celula(null, $celula['motivo'] === 'base_nao_comprovada' ? 'base_nao_comprovada' : $motivo);
            }
        }
        unset($celula);
    }

    private function coordenarEducacaoEspecial(array &$r): void
    {
        $universo = array_intersect_key($r['universo'], array_flip(['elegiveis', 'curriculares', 'aee']));
        $cadastro = array_intersect_key($r['cadastro'], array_flip(self::CAMPOS_EDUCACAO_ESPECIAL['cadastro']));
        if (! $this->educacaoEspecialGrupoPublico($universo) || ! $this->educacaoEspecialGrupoPublico($cadastro)
            || ! $this->educacaoEspecialGrupoPublico($r['oferta'])) {
            // Tipo 5 é duplicata de AEE e as duas parcelas curriculares
            // completam E. Não deixar a mesma contagem voltar por outra
            // seção, nem a comparação curricular reconstruir C por soma.
            foreach (['curriculares', 'aee'] as $campo) {
                $r['universo'][$campo] = $this->celula(null, $r['universo'][$campo]['motivo'] === 'base_nao_comprovada'
                    ? 'base_nao_comprovada' : 'supressao_complementar');
            }
            $universo = array_intersect_key($r['universo'], array_flip(['elegiveis', 'curriculares', 'aee']));
        }
        // A mesma decisão é aplicada a toda a partição de cadastro na
        // rede: uma soma não confirmada não pode ser recuperada das demais.
        if (! $this->educacaoEspecialGrupoPublico($cadastro)) {
            foreach (self::CAMPOS_EDUCACAO_ESPECIAL['cadastro'] as $campo) {
                $r['cadastro'][$campo] = $this->celula(null, $r['cadastro'][$campo]['motivo'] === 'base_nao_comprovada'
                    ? 'base_nao_comprovada' : 'supressao_complementar');
            }
        }
        foreach (['comparacao_curricular', 'oferta'] as $grupo) {
            if (! $this->educacaoEspecialGrupoPublico($universo) || ! $this->educacaoEspecialGrupoPublico($cadastro)
                || ! $this->educacaoEspecialGrupoPublico($r[$grupo])) {
                $this->mascararEducacaoEspecialGrupo($r[$grupo]);
            }
        }
        // Motivos de cadastro/tempo/mapeamento compartilham denominador
        // e duplicatas. Só publicar o conjunto inteiro, quando todas as
        // bases e comparações relacionadas também estão públicas.
        $publicar = $this->educacaoEspecialGrupoPublico($universo) && $this->educacaoEspecialGrupoPublico($cadastro)
            && $this->educacaoEspecialGrupoPublico($r['comparacao_curricular']) && $this->educacaoEspecialGrupoPublico($r['oferta']);
        foreach (['cadastro', 'fontes_temporais', 'mapeamento'] as $grupo) {
            $publicar = $publicar && $this->educacaoEspecialGrupoPublico($r[$grupo]['pendencias']);
        }
        if (! $publicar) {
            foreach (['cadastro', 'fontes_temporais', 'mapeamento'] as $grupo) {
                $this->mascararEducacaoEspecialGrupo($r[$grupo]['pendencias']);
            }
        }
    }

    private const ETAPAS_ALFABETIZACAO = [14, 15];

    private const PENDENCIAS_UNIVERSO_ALFABETIZACAO = [
        'sem_etapa', 'etapa_divergente', 'alocacao_nao_comprovada',
        'tipo_curricular_nao_comprovado', 'conflito_de_vinculos',
    ];

    private const PENDENCIAS_SONDAGEM = [
        'avaliacao_sem_data', 'avaliacoes_concorrentes', 'avaliacao_de_outra_escola',
        'escopo_da_avaliacao_nao_comprovado', 'avaliacao_sem_data_de_lancamento',
        'avaliacao_revisada_apos_corte', 'lancamento_fora_da_vigencia',
        'alocacao_da_avaliacao_nao_comprovada', 'rubrica_invalida',
    ];

    /**
     * Coorte no corte, por etapa e termo. Não repassar os dados internos.
     * A rede só publica valores redundantes com as células escolares
     * divulgáveis, sem acrescentar equações de reconstrução.
     */
    public function paraAlfabetizacao(array $dados): array
    {
        if (($dados['uso_interno'] ?? false) !== true
            || ($dados['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($dados['projetada_para_divulgacao'] ?? false) === true
            || ($dados['estado_data_observada'] ?? null) !== 'desconhecido'
            || ! is_array($dados['escolas'] ?? null) || ! is_array($dados['periodos'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna de alfabetização inválida.');
        }
        $saida = [
            'uso_interno' => true,
            'exige_projecao_de_divulgacao' => true,
            'projetada_para_divulgacao' => true,
            'estado_data_observada' => 'desconhecido',
            'unidade' => 'pessoas_distintas',
            'rotulo' => 'Sondagem interna provisória: coorte no corte, bimestre declarado e data de lançamento, não data observada; não é ICA nem Saeb.',
            'rotulo_escrita_alfabetica' => 'Indicador local provisório de escrita alfabética entre avaliadas; não é ICA nem Saeb.',
            'disponivel' => ($dados['disponivel'] ?? false) === true,
            'periodos' => [], 'escolas' => [], 'rede' => null,
        ];
        if (is_int($dados['ano_letivo'] ?? null) && $dados['ano_letivo'] >= 1 && $dados['ano_letivo'] <= 9999) {
            $saida['ano_letivo'] = $dados['ano_letivo'];
        }
        foreach (['corte', 'atributos_na_emissao'] as $campo) {
            $saida[$campo] = $this->dataAlfabetizacao($dados[$campo] ?? null);
        }
        $referencia = $dados['referencia_ano'] ?? null;
        $saida['referencia_ano'] = in_array($referencia, ['vigente', 'anterior_nao_concluido', 'planejamento', 'historico_concluido', 'sem_ano'], true)
            ? $referencia : null;
        if (! $saida['disponivel'] || $dados['escolas'] === []) {
            return $saida;
        }

        foreach (range(1, 4) as $termo) {
            $p = $dados['periodos'][$termo] ?? [];
            $disponivel = ($p['disponivel'] ?? false) === true;
            $motivo = $disponivel ? null : (in_array($p['motivo'] ?? null, ['bimestre_nao_comprovado', 'bimestre_ainda_nao_iniciado'], true)
                ? $p['motivo'] : 'bimestre_nao_comprovado');
            $saida['periodos'][$termo] = [
                'disponivel' => $disponivel, 'motivo' => $motivo,
                'inicio' => $this->dataAlfabetizacao($p['inicio'] ?? null),
                'fim' => $this->dataAlfabetizacao($p['fim'] ?? null),
            ];
        }
        // Preservar a ordem de entrada, sem IDs e sem ordenar por resultado.
        foreach ($dados['escolas'] as $escola) {
            $saida['escolas'][] = $this->projetarAlfabetizacaoUnidade($escola, $saida['periodos']);
        }

        $rede = $this->projetarAlfabetizacaoUnidade($dados['rede'] ?? [], $saida['periodos']);
        foreach (self::ETAPAS_ALFABETIZACAO as $etapa) {
            foreach ($saida['periodos'] as $termo => $periodo) {
                if (! $periodo['disponivel']) {
                    continue;
                }
                $linha = &$rede['etapas'][$etapa]['bimestres'][$termo];
                $escolas = array_map(fn (array $u): array => $u['etapas'][$etapa]['bimestres'][$termo], $saida['escolas']);
                foreach (['elegiveis', 'avaliadas', 'nao_avaliadas'] as $campo) {
                    $linha[$campo] = $this->alfabetizacaoRedeCelula($linha[$campo], array_column($escolas, $campo));
                }
                foreach (['escrita', 'leitura', 'pendencias'] as $campo) {
                    foreach ($linha[$campo] as $chave => $celula) {
                        $linha[$campo][$chave] = $this->alfabetizacaoRedeCelula($celula,
                            array_map(fn (array $u): array => $u[$campo][$chave], $escolas));
                    }
                }
                // Percentuais nunca são repassados a partir do bruto.
                $linha['cobertura_pct'] = $this->alfabetizacaoPercentual($linha['avaliadas'], $linha['elegiveis']);
                $linha['escrita_alfabetica_pct'] = $this->alfabetizacaoPercentual($linha['escrita']['alphabetic'], $linha['avaliadas']);
                unset($linha);
            }
        }
        foreach ($rede['pendencias'] as $chave => $celula) {
            $rede['pendencias'][$chave] = $this->alfabetizacaoRedeCelula($celula,
                array_map(fn (array $u): array => $u['pendencias'][$chave], $saida['escolas']));
        }
        $saida['rede'] = $rede;

        return $saida;
    }

    /** Segunda leitura: não modificar a projeção legada nem publicar o bruto. */
    public function paraAlfabetizacaoVersionada(array $dados, array $legado): array
    {
        return (new ProjecaoVersionadaAlfabetizacao)->para($dados, $legado);
    }

    private function dataAlfabetizacao(mixed $valor): ?string
    {
        return is_string($valor) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $valor) === 1 ? $valor : null;
    }

    private function projetarAlfabetizacaoUnidade(array $unidade, array $periodos): array
    {
        $saida = ['etapas' => [], 'pendencias' => []];
        // Chaves fixas, inclusive quando ausentes, para não divulgar a
        // existência de uma pendência de uma única criança pela chave.
        foreach (self::PENDENCIAS_UNIVERSO_ALFABETIZACAO as $motivo) {
            $n = $this->contagem($unidade['pendencias'][$motivo] ?? 0);
            $saida['pendencias'][$motivo] = $this->celula($n, $this->motivo($n));
        }
        foreach (self::ETAPAS_ALFABETIZACAO as $etapa) {
            $saida['etapas'][$etapa] = ['bimestres' => []];
            $base = $unidade['etapas'][$etapa] ?? [];
            foreach ($periodos as $termo => $periodo) {
                $saida['etapas'][$etapa]['bimestres'][$termo] = $this->projetarAlfabetizacaoTermo(
                    $base['bimestres'][$termo] ?? [], $periodo, $this->contagem($base['elegiveis'] ?? null));
            }
        }

        return $saida;
    }

    private function projetarAlfabetizacaoTermo(array $bruto, array $periodo, ?int $base): array
    {
        $escrita = array_keys(LiteracyAssessment::WRITING);
        $leitura = array_keys(LiteracyAssessment::READING);
        $n = $this->contagem($bruto['elegiveis'] ?? null);
        $a = $this->contagem($bruto['avaliadas'] ?? null);
        $m = $this->contagem($bruto['nao_avaliadas'] ?? null);
        $motivo = match (true) {
            ! $periodo['disponivel'] => $periodo['motivo'],
            ($bruto['disponivel'] ?? false) !== true, $n === null, $a === null, $m === null,
            $base !== $n, $a > $n, $n - $a !== $m => 'base_nao_comprovada',
            default => null,
        };
        $vazia = $this->celula(null, $motivo ?? 'supressao_complementar');
        $r = [
            'disponivel' => $periodo['disponivel'] && $motivo === null,
            'motivo' => $motivo,
            'elegiveis' => $vazia, 'avaliadas' => $vazia, 'nao_avaliadas' => $vazia,
            'cobertura_pct' => $vazia, 'escrita_alfabetica_pct' => $vazia,
            'avaliadas_com_data_observada' => $this->celula(null, $motivo ?? 'data_observada_desconhecida'),
            'escrita' => array_fill_keys($escrita, $vazia),
            'leitura' => array_fill_keys($leitura, $vazia),
            'pendencias' => array_fill_keys(self::PENDENCIAS_SONDAGEM, $vazia),
        ];
        if ($motivo !== null) {
            return $r;
        }

        $r['elegiveis'] = $this->celula($n, $this->motivo($n));
        if ($a === 0) {
            // Ausência de registros admissíveis é indisponibilidade da
            // distribuição, não uma categoria pedagógica nem taxa zero.
            $sem = $this->celula(null, 'sem_avaliadas');
            $r['avaliadas'] = $sem;
            $r['nao_avaliadas'] = $this->celula($m, $this->motivo($m));
            $r['cobertura_pct'] = $sem;
            $r['escrita_alfabetica_pct'] = $sem;
            $r['escrita'] = array_fill_keys($escrita, $sem);
            $r['leitura'] = array_fill_keys($leitura, $sem);

            return $r;
        }

        if ($this->motivo($n) !== null || $this->motivo($a) !== null || $this->motivo($m) !== null) {
            // O mesmo N reaparece em todos os termos. Ocultar A e M juntos,
            // bem como ambas as distribuições. Não anunciar qual das duas
            // parcelas está abaixo do limiar: N e as faixas poderiam fixá-la.
            return $r;
        }

        $r['avaliadas'] = $this->celula($a, null);
        $r['nao_avaliadas'] = $this->celula($m, null);
        $r['cobertura_pct'] = $this->alfabetizacaoPercentual($r['avaliadas'], $r['elegiveis']);
        $r['escrita'] = $this->alfabetizacaoDistribuicao($bruto['escrita'] ?? [], $escrita, $a);
        $r['leitura'] = $this->alfabetizacaoDistribuicao($bruto['leitura'] ?? [], $leitura, $a);
        $r['escrita_alfabetica_pct'] = $this->alfabetizacaoPercentual($r['escrita']['alphabetic'], $r['avaliadas']);

        // A pendência de data é A + indeterminadas. Não a divulgar se a
        // diferença revelar parcela pequena de não avaliadas. Os motivos
        // restantes podem sobrepor-se; não divulgar um total deles.
        $i = $this->contagem($bruto['indeterminadas'] ?? null);
        $s = $this->contagem($bruto['sem_registro'] ?? null);
        $semData = $this->contagem($bruto['pendencias']['avaliacao_sem_data'] ?? 0);
        if ($i !== null && $s !== null && $i + $s === $m && $semData === $a + $i
            && $this->motivo($i) === null && $this->motivo($s) === null) {
            $r['pendencias']['avaliacao_sem_data'] = $this->celula($semData, null);
            foreach (self::PENDENCIAS_SONDAGEM as $chave) {
                if ($chave === 'avaliacao_sem_data') {
                    continue;
                }
                $v = $this->contagem($bruto['pendencias'][$chave] ?? 0);
                // Motivos sobrepostos não formam uma partição. A máscara
                // genérica evita revelar a faixa da parcela complementar.
                if ($v !== null && $v <= $i && $this->motivo($v) === null) {
                    $r['pendencias'][$chave] = $this->celula($v, null);
                }
            }
        }

        return $r;
    }

    private function alfabetizacaoDistribuicao(array $bruto, array $categorias, int $total): array
    {
        $valores = [];
        foreach ($categorias as $chave) {
            $valores[] = $this->contagem($bruto[$chave] ?? null);
        }
        if (in_array(null, $valores, true) || array_sum($valores) !== $total) {
            return array_fill_keys($categorias, $this->celula(null, 'base_nao_comprovada'));
        }
        $motivos = array_map(fn (int $n): ?string => $this->motivo($n), $valores);
        $ocultarTotal = false;
        $this->completar($valores, $motivos, $total, $ocultarTotal);
        if ($ocultarTotal) {
            // A é compartilhado pelos dois domínios. Se não há testemunha
            // mantendo A visível, não publicar nem as faixas das categorias.
            // Toda a distribuição fica complementarmente protegida.
            return array_fill_keys($categorias, $this->celula(null, 'supressao_complementar'));
        }

        $saida = [];
        foreach ($categorias as $i => $chave) {
            $saida[$chave] = $this->celula($valores[$i], $motivos[$i]);
        }

        return $saida;
    }

    private function alfabetizacaoRedeCelula(array $rede, array $escolas): array
    {
        // Indisponibilidade estrutural de um termo ou de uma distribuição
        // sem observações não é uma supressão de privacidade.
        if (in_array($rede['motivo'], ['sem_avaliadas', 'bimestre_nao_comprovado', 'bimestre_ainda_nao_iniciado'], true)) {
            return $rede;
        }
        if ($rede['motivo'] === 'base_nao_comprovada') {
            return $rede;
        }
        $valores = array_column($escolas, 'valor');
        if ($rede['valor'] === null || in_array(null, $valores, true) || $rede['valor'] !== array_sum($valores)) {
            return $this->celula(null, 'supressao_complementar');
        }

        return $rede;
    }

    private function alfabetizacaoPercentual(array $numerador, array $denominador): array
    {
        if ($numerador['valor'] === null || $denominador['valor'] === null) {
            $motivos = [$numerador['motivo'], $denominador['motivo']];
            foreach (['bimestre_nao_comprovado', 'bimestre_ainda_nao_iniciado', 'sem_avaliadas', 'base_nao_comprovada'] as $motivo) {
                if (in_array($motivo, $motivos, true)) {
                    return $this->celula(null, $motivo);
                }
            }

            return $this->celula(null, 'supressao_complementar');
        }
        if ($denominador['valor'] <= 0 || $numerador['valor'] > $denominador['valor']) {
            return $this->celula(null, 'base_nao_comprovada');
        }

        return ['valor' => round(100 * $numerador['valor'] / $denominador['valor'], 1), 'motivo' => null];
    }

    private function tipo(array $escola): string
    {
        return match (true) {
            isset($escola['total']['vinculos'], $escola['recortes']) => 'frequencia',
            isset($escola['total']['vigentes'], $escola['recortes']) => 'desempenho',
            isset($escola['vigentes'], $escola['recortes']) => 'universo',
            isset($escola['vigentes'], $escola['cobertura']) => 'cobertura',
            default => throw new InvalidArgumentException('Formato interno de equidade não reconhecido.'),
        };
    }

    private function contagem(mixed $valor): ?int
    {
        return is_int($valor) && $valor >= 0 ? $valor : null;
    }

    private function motivo(?int $quantidade): ?string
    {
        return match (true) {
            $quantidade === null => 'base_nao_comprovada',
            $quantidade < self::LIMITE => 'grupo_pequeno',
            default => null,
        };
    }

    private function celula(?int $quantidade, ?string $motivo): array
    {
        return ['valor' => $motivo === null ? $quantidade : null, 'motivo' => $motivo];
    }

    private function pessoas(mixed $grupo, string $tipo): ?int
    {
        if ($tipo === 'frequencia') {
            if (! is_array($grupo)) {
                return null;
            }
            $distintas = $this->contagem($grupo['pessoas_distintas'] ?? null);
            $vinculos = $this->contagem($grupo['vinculos'] ?? null);

            return $distintas !== null && $vinculos !== null && $distintas <= $vinculos ? $distintas : null;
        }

        return $this->contagem(is_array($grupo) ? ($grupo['vigentes'] ?? null) : $grupo);
    }

    private function unidade(array $escola, string $tipo): array
    {
        $total = $escola['total'] ?? $escola;
        $quantidade = $this->pessoas($total, $tipo);
        $motivo = $this->motivo($quantidade);
        $dimensoes = [];
        $origem = $tipo === 'cobertura' ? 'cobertura' : 'recortes';
        foreach (UniversoTemporalEquidade::RECORTES as $dimensao => $categorias) {
            $grupos = $escola[$origem][$dimensao] ?? null;
            if (! is_array($grupos)) {
                // Uma dimensão ausente não é uma partição vazia comprovada.
                continue;
            }
            $celulas = [];
            foreach ($tipo === 'cobertura' ? self::COBERTURA : $categorias as $categoria) {
                if (! array_key_exists($categoria, $grupos)) {
                    continue;
                }
                $grupo = $grupos[$categoria];
                $n = $this->pessoas($grupo, $tipo);
                $celulas[$categoria] = ['quantidade' => $n, 'motivo' => $this->motivo($n), 'metricas' => $this->metricas($grupo, $tipo)];
            }
            if ($celulas === []) {
                continue;
            }
            $valores = array_column($celulas, 'quantidade');
            $motivos = array_column($celulas, 'motivo');
            $ocultarTotal = in_array(null, $valores, true) || $quantidade !== array_sum($valores);
            $this->completar($valores, $motivos, $ocultarTotal ? null : $quantidade, $ocultarTotal);
            if ($ocultarTotal) {
                $motivo ??= 'supressao_complementar';
            }
            $i = 0;
            foreach ($celulas as &$celula) {
                $celula['motivo'] = $motivos[$i++];
            }
            unset($celula);
            $dimensoes[$dimensao] = $celulas;
        }

        $ppi = $escola['raca_agregada_ppi'] ?? $escola['recortes']['raca_agregada_ppi']['ppi'] ?? null;
        $agregado = null;
        if ($tipo !== 'cobertura' && $ppi !== null) {
            $n = $this->pessoas($ppi, $tipo);
            $agregado = ['quantidade' => $n, 'motivo' => $this->motivo($n), 'metricas' => $this->metricas($ppi, $tipo)];
            // PPI é sobreposto à dimensão raça, não é uma parcela adicional.
            foreach (self::PPI as $categoria) {
                if (! isset($dimensoes['raca'][$categoria]) || $dimensoes['raca'][$categoria]['motivo'] !== null) {
                    $agregado['motivo'] = 'supressao_complementar';
                }
            }
            if ($agregado['motivo'] === null && $n !== array_sum(array_map(fn (string $categoria) => $dimensoes['raca'][$categoria]['quantidade'], self::PPI))) {
                $agregado['motivo'] = 'base_nao_comprovada';
            }
        }

        return ['quantidade' => $quantidade, 'motivo' => $motivo, 'metricas' => $this->metricas($total, $tipo),
            'dimensoes' => $dimensoes, 'ppi' => $agregado, 'origem' => $origem];
    }

    /**
     * Completar uma partição sem ordenar as células. Se a soma exata e as
     * próprias faixas de supressão fixarem uma parcela, retirar outra parcela
     * ou o total. Zero também é pequeno nesta política (não na legada).
     */
    private function completar(array $valores, array &$motivos, ?int $total, bool &$ocultarTotal): void
    {
        while (true) {
            $ocultos = array_keys(array_filter($motivos, fn ($m) => $m !== null));
            if ($ocultos === []) {
                return;
            }
            $fixos = count($ocultos) === 1;
            if (! $ocultarTotal && $total !== null && ! $fixos) {
                foreach ($ocultos as $i) {
                    if (! $this->temAlternativa($i, $ocultos, $valores, $motivos)) {
                        $fixos = true;
                        break;
                    }
                }
            }
            if (! $fixos) {
                return;
            }
            $menor = null;
            foreach ($valores as $i => $n) {
                if ($motivos[$i] === null && ($menor === null || $n < $valores[$menor])) {
                    $menor = $i;
                }
            }
            if ($menor === null) {
                $ocultarTotal = true;

                return;
            }
            $motivos[$menor] = 'supressao_complementar';
        }
    }

    /** Duas parcelas ocultas podem trocar uma unidade sem mudar as faixas. */
    private function temAlternativa(int $i, array $ocultos, array $valores, array $motivos): bool
    {
        if ($valores[$i] === null) {
            return false;
        }
        // Complementar também pode ter sido ocultado em uma dimensão de
        // origem; não atribuir a ele uma faixa menor que a conhecida.
        $minimo = fn (int $j): int => $motivos[$j] === 'grupo_pequeno' ? 0 : self::LIMITE;
        // A escolha da menor parcela complementar também limita seu
        // valor. Não usar uma alternativa que a tornaria maior que uma
        // parcela visível, pois a própria escolha poderia revelar o dado.
        $aumenta = function (int $j) use ($motivos, $valores): bool {
            if ($motivos[$j] === 'grupo_pequeno') {
                return $valores[$j] < self::LIMITE - 1;
            }
            foreach ($valores as $k => $valor) {
                if ($motivos[$k] === null && ($valor < $valores[$j] + 1 || ($valor === $valores[$j] + 1 && $j > $k))) {
                    return false;
                }
            }

            return true;
        };
        foreach ($ocultos as $j) {
            if ($j === $i || $valores[$j] === null) {
                continue;
            }
            if (($aumenta($i) && $valores[$j] > $minimo($j)) || ($aumenta($j) && $valores[$i] > $minimo($i))) {
                return true;
            }
        }

        return false;
    }

    private function metrica(mixed $valor, mixed $numerador, mixed $denominador, ?int $pessoas, bool $pendencia, ?int $apoio = null): array
    {
        $motivo = $this->motivo($pessoas);
        if ($apoio !== null) {
            $motivo ??= $this->motivo($apoio);
        }
        if ($pendencia) {
            $motivo ??= 'pendencia';
        }
        if ((! is_int($valor) && ! is_float($valor)) || ! is_finite((float) $valor)
            || (! is_int($numerador) && ! is_float($numerador)) || ! is_finite((float) $numerador)
            || ! is_int($denominador) || $denominador <= 0 || $numerador < 0) {
            $motivo ??= 'base_nao_comprovada';
        }

        return ['valor' => $valor, 'numerador' => $numerador, 'denominador' => $denominador, 'motivo' => $motivo];
    }

    private function metricas(mixed $grupo, string $tipo): array
    {
        if (! is_array($grupo)) {
            return [];
        }
        if ($tipo === 'frequencia') {
            $presenca = $this->contagem($grupo['pessoas_com_presenca'] ?? null);
            $ausencia = $this->contagem($grupo['pessoas_com_ausencia'] ?? null);
            $pendente = ($grupo['vinculos_com_pendencia'] ?? null) !== 0 || ($grupo['vinculos_pendentes_ou_cobertura_incompleta'] ?? null) !== 0;
            $percentual = $this->metrica($grupo['percentual'] ?? null, $grupo['presencas'] ?? null, $grupo['dias_com_chamada'] ?? null,
                $this->contagem($grupo['pessoas_com_chamada'] ?? null), $pendente, $presenca);
            // Ausência comprovada de chamadas não é taxa zero, nem um
            // grupo pequeno de contribuintes. Nulo continua desconhecido.
            if ($this->contagem($grupo['dias_com_chamada'] ?? null) === 0
                || $this->contagem($grupo['pessoas_com_chamada'] ?? null) === 0) {
                $percentual['motivo'] = 'sem_chamadas';
            } elseif ($presenca === null || $ausencia === null || ! $this->frequenciaComprovada($grupo)) {
                $percentual['motivo'] ??= 'base_nao_comprovada';
            } elseif ($ausencia > 0 && $ausencia < self::LIMITE) {
                $percentual['motivo'] ??= 'grupo_pequeno';
            }

            return ['percentual' => $percentual];
        }
        if ($tipo !== 'desempenho') {
            return [];
        }
        $pendente = ($grupo['vinculos_com_pendencia'] ?? null) !== 0 || ($grupo['pendencias_universo'] ?? null) !== 0;
        $notas = $this->contagem($grupo['vinculos_com_nota'] ?? null);
        $vigentes = $this->contagem($grupo['vigentes'] ?? null);
        $notas = $notas !== null && $vigentes !== null && $notas <= $vigentes ? $notas : null;
        $media = $this->metrica($grupo['media_notas'] ?? null, $grupo['soma_medias'] ?? null, $notas, $notas,
            $pendente || ($grupo['pendencias_notas'] ?? null) !== 0);
        $resultadosPendentes = $pendente || ($grupo['resultados_em_revisao'] ?? null) !== 0 || ($grupo['sem_resultado_confirmado'] ?? null) !== 0;
        $aprovados = $this->contagem($grupo['aprovados'] ?? null);
        $retidos = $this->contagem($grupo['retidos'] ?? null);
        $outros = $this->contagem($grupo['outros'] ?? null);
        $aprovacao = $this->metrica($grupo['taxa_aprovacao'] ?? null, $aprovados, $vigentes, $vigentes, $resultadosPendentes, $aprovados);
        $retencao = $this->metrica($grupo['taxa_retencao'] ?? null, $retidos, $vigentes, $vigentes, $resultadosPendentes, $retidos);
        // As duas taxas e a terceira categoria compartilham o denominador.
        // Se um resultado positivo pequeno puder ser recuperado pela outra
        // taxa, proteger ambas; não publicar o terceiro resultado isolado.
        if ($outros === null || $aprovados === null || $retidos === null || $aprovados + $retidos + $outros !== $vigentes) {
            $aprovacao['motivo'] ??= 'base_nao_comprovada';
            $retencao['motivo'] ??= 'base_nao_comprovada';
        } elseif (array_filter([$aprovados, $retidos, $outros], fn (int $n) => $n > 0 && $n < self::LIMITE) !== []) {
            $aprovacao['motivo'] ??= 'grupo_pequeno';
            $retencao['motivo'] ??= 'grupo_pequeno';
        }

        return ['media_notas' => $media, 'taxa_aprovacao' => $aprovacao, 'taxa_retencao' => $retencao];
    }

    private function frequenciaComprovada(array $grupo): bool
    {
        $campos = ['pessoas_distintas', 'vinculos', 'pessoas_com_chamada', 'pessoas_com_presenca', 'pessoas_com_ausencia', 'dias_com_chamada', 'presencas'];
        foreach ($campos as $campo) {
            if ($this->contagem($grupo[$campo] ?? null) === null) {
                return false;
            }
        }

        return $grupo['pessoas_distintas'] <= $grupo['vinculos']
            && $grupo['pessoas_com_chamada'] <= $grupo['pessoas_distintas']
            && $grupo['pessoas_com_presenca'] <= $grupo['pessoas_com_chamada']
            && $grupo['pessoas_com_ausencia'] <= $grupo['pessoas_com_chamada']
            && $grupo['pessoas_com_chamada'] <= $grupo['dias_com_chamada']
            && $grupo['pessoas_com_presenca'] <= $grupo['presencas']
            && $grupo['presencas'] <= $grupo['dias_com_chamada'];
    }

    private function protegerMetrica(array $metrica, ?string $motivo): array
    {
        // A ausência de chamadas tem prioridade sobre o grupo pequeno
        // da métrica, sem liberar valor, numerador ou denominador. Uma
        // supressão complementar ou base não comprovada do grupo continua
        // prevalecendo, inclusive nas parcelas de escola protegida.
        if ($metrica['motivo'] === 'sem_chamadas' && $motivo === 'grupo_pequeno') {
            $motivo = 'sem_chamadas';
        }
        $motivo ??= $metrica['motivo'];
        if ($motivo === null) {
            return $metrica;
        }

        return ['valor' => null, 'numerador' => null, 'denominador' => null, 'motivo' => $motivo];
    }

    private function projetarUnidade(array $unidade, ?string $motivo): array
    {
        $total = $this->celula($unidade['quantidade'], $motivo);
        $dimensoes = $unidade['dimensoes'];
        $metricas = $unidade['metricas'];
        // Não publicar uma soma/média total quando houver parcela positiva
        // oculta em qualquer dimensão. Se o total estiver oculto, nenhuma
        // dimensão completa pode reconstruí-lo por soma dos denominadores
        // e numeradores. Motivos de grupo pequeno não são substituídos.
        foreach ($metricas as $campo => &$metrica) {
            foreach ($dimensoes as $celulas) {
                foreach ($celulas as $celula) {
                    $parcela = $celula['metricas'][$campo] ?? null;
                    if (($parcela === null || $parcela['denominador'] !== 0)
                        && ($celula['motivo'] !== null || $parcela === null || $parcela['motivo'] !== null)) {
                        $metrica['motivo'] ??= 'supressao_complementar';
                    }
                }
            }
            $metrica = $this->protegerMetrica($metrica, $motivo);
            if ($metrica['motivo'] === null) {
                continue;
            }
            foreach ($dimensoes as &$celulas) {
                $oculta = false;
                $menor = null;
                foreach ($celulas as $categoria => $celula) {
                    $parcela = $celula['metricas'][$campo] ?? null;
                    if ($parcela === null || $parcela['denominador'] === 0) {
                        continue;
                    }
                    if ($celula['motivo'] !== null || $parcela['motivo'] !== null) {
                        $oculta = true;
                    } elseif ($menor === null || $parcela['denominador'] < $celulas[$menor]['metricas'][$campo]['denominador']) {
                        $menor = $categoria;
                    }
                }
                if (! $oculta && $menor !== null) {
                    $celulas[$menor]['metricas'][$campo]['motivo'] = 'supressao_complementar';
                }
            }
            unset($celulas);
        }
        unset($metrica);
        if ($metricas !== []) {
            $total['metricas'] = $metricas;
        }
        $saida = ['total' => $total, $unidade['origem'] => []];
        foreach ($dimensoes as $dimensao => $celulas) {
            foreach ($celulas as $categoria => $celula) {
                $saida[$unidade['origem']][$dimensao][$categoria] = $this->projetarCelula($celula, $motivo);
            }
        }
        if ($unidade['ppi'] !== null) {
            $ppi = $unidade['ppi'];
            foreach (array_keys($ppi['metricas']) as $campo) {
                foreach (self::PPI as $categoria) {
                    $celula = $saida[$unidade['origem']]['raca'][$categoria] ?? null;
                    if (! isset($celula['metricas'][$campo]) || $celula['metricas'][$campo]['motivo'] !== null) {
                        $ppi['metricas'][$campo]['motivo'] ??= 'supressao_complementar';
                    }
                }
            }
            $saida['recortes']['raca_agregada_ppi']['ppi'] = $this->projetarCelula($ppi, $motivo);
        }

        return $saida;
    }

    private function projetarCelula(array $celula, ?string $motivoPai): array
    {
        // Não revelar faixas primárias de parcelas de uma escola inteira
        // protegida: elas também poderiam limitar o total escolar.
        $motivo = $motivoPai === null ? $celula['motivo'] : 'supressao_complementar';
        $saida = $this->celula($celula['quantidade'], $motivo);
        foreach ($celula['metricas'] as $campo => $metrica) {
            $saida['metricas'][$campo] = $this->protegerMetrica($metrica, $motivo);
        }

        return $saida;
    }

    /**
     * N04: somente células permitidas. Aplicar a partição curricular
     * completa antes de filtrar a etapa autorizada, inclusive quando
     * apenas uma etapa é solicitada. Não publicar soma entre escolas nem
     * somar AEE aos curriculares. Não devolver faixa de célula suprimida.
     */
    public function paraAlunosJornadaAlimentacao(array $dados): array
    {
        $r = [];
        foreach ($dados as $escola => $categorias) {
            $valores = [];
            foreach ([1, 2, 3, 4, 5] as $codigo) {
                $valores[$codigo] = $this->contagem($categorias[$codigo]['total'] ?? null);
            }
            $total = in_array(null, $valores, true) ? null : array_sum($valores);
            // A mesma categoria residual do diagnóstico de alimentação.
            $valores['sem_etapa'] = $total === null ? null : 0;
            $pais = $this->buscaAtivaParticao($valores, array_keys($valores), $total, $this->celula($total, $this->motivo($total)));
            $pais[6] = $this->celula($this->contagem($categorias[6]['total'] ?? null),
                $this->motivo($this->contagem($categorias[6]['total'] ?? null)));
            foreach ([1, 2, 3, 4, 5, 6] as $codigo) {
                $bruto = $categorias[$codigo] ?? [];
                $n = $this->contagem($bruto['total'] ?? null);
                $pai = $pais[$codigo];
                $jornada = $n !== null && $n > 0 && ($bruto['indeterminada'] ?? null) === $n
                    ? array_fill_keys(['parcial', 'integral', 'indeterminada'], $this->celula(null, 'base_nao_comprovada'))
                    : $this->buscaAtivaParticao($bruto, ['parcial', 'integral', 'indeterminada'], $n, $pai);
                $cobertura = $this->buscaAtivaParticao($bruto, ['com_marca', 'sem_marca'], $n, $pai);
                // Máscara uniforme: não distinguir uma célula primária da
                // complementar, nem deixar a categoria/total revelar a faixa.
                $celulas = ['total' => $pai, ...$jornada, ...$cobertura];
                foreach ($celulas as &$celula) {
                    if (in_array($celula['motivo'], ['grupo_pequeno', 'supressao_complementar'], true)) {
                        $celula = $this->celula(null, 'protegido');
                    }
                }
                unset($celula);
                $r[$escola][$codigo] = $celulas;
            }
        }

        return $r;
    }

    private const ALIMENTACAO_CAMPOS = [
        'calendario' => ['dias_letivos', 'dias_letivos_com_registro', 'dias_letivos_sem_registro', 'dias_nao_letivos_com_registro'],
        'sugestao' => [
            'dias_letivos_com_sugestao_parcial_ou_total', 'dias_letivos_sem_sugestao_comprovavel',
            'dias_nao_letivos_com_chamada', 'presencas_identificadas_pessoas_dia', 'slots_comparaveis', 'slots_sugestao_divergente',
        ],
        'porcoes' => [
            'slots_registrados', 'slots_validos', 'slots_invalidos', 'slots_zero_confirmado', 'quantidade_registrada',
            'quantidade_em_dia_letivo', 'quantidade_em_dia_nao_letivo', 'slots_validos_letivos', 'slots_validos_nao_letivos',
            'escola_dias_com_quantidade_positiva', 'slots_com_sugestao_atual', 'slots_quantidade_diferente_da_sugestao',
        ],
        'titularidade' => ['curriculares_elegiveis', 'aee', 'complementares', 'indeterminados'],
        'modalidades' => ['creche', 'pre_escola', 'fundamental_iniciais', 'fundamental_finais', 'eja', 'sem_etapa'],
        'jornada' => ['integral_comprovado', 'parcial_comprovado', 'inferido', 'desconhecido', 'divergente'],
        'cobertura_no_corte' => ['esperados', 'com_marca', 'sem_marca_comprovada', 'presentes_identificados'],
    ];

    private const ALIMENTACAO_PENDENCIAS = [
        'calendario' => ['calendario_sem_entradas_explicitas', 'dia_letivo_sem_registro', 'registro_em_dia_nao_letivo'],
        'sugestao' => [
            'dia_letivo_sem_chamada', 'etapa_legada_ambigua', 'chamada_sem_marca_compativel', 'etapas_sem_marca_compativel',
            'chamada_em_dia_nao_letivo', 'chamada_registrada_ou_corrigida_apos_corte', 'slot_sem_sugestao_armazenada_comprovavel',
            'slot_sem_sugestao_atual_comprovavel', 'sugestao_atual_diverge_da_armazenada',
        ],
        'porcoes' => ['quantidade_ou_confirmacao_invalida', 'registro_confirmado_ou_alterado_apos_corte'],
        'titularidade' => [
            'alocacao_nao_comprovada', 'participacao_adicional_sem_contrato_T04_S04', 'conflito_de_vinculos',
            'tipo_curricular_nao_comprovado', 'sem_etapa', 'etapa_divergente', 'etapa_fora_escopo', 'modalidade_sem_slot_legado',
        ],
        'jornada' => ['jornada_inferido', 'jornada_desconhecido', 'jornada_divergente'],
        'cobertura_no_corte' => ['turma_sem_chamada', 'marca_ausente_ou_concorrente'],
    ];

    // Motivos operacionais de dias/slots podem se sobrepor, mas não
    // são contagens de pessoas. Sua publicação é conjunta, sem limiar.
    private const ALIMENTACAO_PENDENCIAS_SUGESTAO_EM_BLOCO = [
        'dia_letivo_sem_chamada', 'etapa_legada_ambigua', 'chamada_sem_marca_compativel', 'etapas_sem_marca_compativel',
        'chamada_registrada_ou_corrigida_apos_corte', 'slot_sem_sugestao_armazenada_comprovavel',
        'slot_sem_sugestao_atual_comprovavel',
    ];

    private const ALIMENTACAO_INDISPONIVEL = [
        'base_nao_comprovada', 'sem_dias_letivos', 'sem_sugestao_comprovavel', 'sem_slots_comparaveis',
        'sem_slots_validos', 'sem_slots_validos_letivos', 'sem_slots_validos_nao_letivos', 'sem_sugestao_atual',
        'sem_base_de_cobertura_no_corte', 'sem_marcas_comprovadas',
    ];

    /** Fotografia interna: vínculos e pessoas-dia não são pessoas alimentadas. */
    public function paraAlimentacao(array $dados): array
    {
        if (($dados['uso_interno'] ?? false) !== true
            || ($dados['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($dados['projetada_para_divulgacao'] ?? false) === true
            || ($dados['estado_validacao_rt'] ?? null) !== 'provisorio_N02_N06'
            || ! is_array($dados['escolas'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna de alimentação inválida.');
        }
        $disponivel = ($dados['disponivel'] ?? false) === true;
        $r = [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'projetada_para_divulgacao' => true,
            'estado_validacao_rt' => 'provisorio_N02_N06',
            'rotulo' => 'Diagnóstico provisório: sugestão de presentes e quantidades registradas, não pessoas alimentadas, prescrição ou repasse.',
            'orientacao_alimentar' => ['quantidade_registros' => null, 'motivo' => 'fonte_estruturada_nao_disponivel'],
            'disponivel' => $disponivel, 'motivo' => $disponivel ? null : 'corte_indisponivel',
            'escolas' => [], 'rede' => null,
        ];
        if (is_int($dados['ano_letivo'] ?? null) && $dados['ano_letivo'] >= 1 && $dados['ano_letivo'] <= 9999) {
            $r['ano_letivo'] = $dados['ano_letivo'];
        }
        foreach (['corte', 'atributos_na_emissao'] as $campo) {
            $r[$campo] = $this->dataAlfabetizacao($dados[$campo] ?? null);
        }
        if (! $disponivel || $dados['escolas'] === []) {
            if ($disponivel) {
                $r['motivo'] = 'sem_escolas_no_escopo';
            }

            return $r;
        }

        foreach ($dados['escolas'] as $unidade) {
            $r['escolas'][] = $this->projetarAlimentacaoUnidade($unidade);
        }
        $rede = $this->projetarAlimentacaoUnidade($dados['rede'] ?? []);
        foreach ($rede as $grupo => &$campos) {
            foreach ($campos as $campo => &$celula) {
                if ($campo === 'pendencias') {
                    foreach ($celula as $chave => &$pendencia) {
                        $pendencia = $this->alimentacaoRedeCelula($pendencia,
                            array_map(fn (array $u): array => $u[$grupo]['pendencias'][$chave], $r['escolas']));
                    }
                    unset($pendencia);
                } elseif (! str_ends_with($campo, '_pct')) {
                    $celula = $this->alimentacaoRedeCelula($celula,
                        array_map(fn (array $u): array => $u[$grupo][$campo], $r['escolas']));
                }
            }
            unset($celula);
        }
        unset($campos);
        $this->alimentacaoCoordenar($rede);
        $this->alimentacaoPercentuais($rede);
        $r['rede'] = $rede;

        return $r;
    }

    private function projetarAlimentacaoUnidade(array $unidade): array
    {
        $bruto = $r = [];
        foreach (self::ALIMENTACAO_CAMPOS as $grupo => $campos) {
            $pessoal = in_array($grupo, ['titularidade', 'modalidades', 'jornada', 'cobertura_no_corte'], true);
            foreach ($campos as $campo) {
                $n = $this->contagem($unidade[$grupo][$campo] ?? null);
                $bruto[$grupo][$campo] = $n;
                $r[$grupo][$campo] = $this->celula($n, $pessoal || $campo === 'presencas_identificadas_pessoas_dia'
                    ? $this->motivo($n) : ($n === null ? 'base_nao_comprovada' : null));
            }
            if (isset(self::ALIMENTACAO_PENDENCIAS[$grupo])) {
                foreach (self::ALIMENTACAO_PENDENCIAS[$grupo] as $campo) {
                    $n = $this->contagem($unidade[$grupo]['pendencias'][$campo] ?? 0);
                    $bruto[$grupo]['pendencias'][$campo] = $n;
                    $r[$grupo]['pendencias'][$campo] = $this->celula($n, $pessoal ? $this->motivo($n) : ($n === null ? 'base_nao_comprovada' : null));
                }
            }
        }

        $t = $bruto['titularidade'];
        $c = $t['curriculares_elegiveis'];
        $r['modalidades'] = $this->buscaAtivaParticao($bruto['modalidades'], self::ALIMENTACAO_CAMPOS['modalidades'], $c, $r['titularidade']['curriculares_elegiveis']);
        $r['jornada'] = [...$this->buscaAtivaParticao($bruto['jornada'], self::ALIMENTACAO_CAMPOS['jornada'], $c, $r['titularidade']['curriculares_elegiveis']),
            'pendencias' => $r['jornada']['pendencias']];
        $r['titularidade']['pendencias'] = [
            ...$r['titularidade']['pendencias'],
            ...$this->buscaAtivaParticao($t['pendencias'], ['alocacao_nao_comprovada', 'conflito_de_vinculos', 'tipo_curricular_nao_comprovado'],
                $t['indeterminados'], $r['titularidade']['indeterminados']),
            ...$this->buscaAtivaParticao($t['pendencias'], ['sem_etapa', 'etapa_divergente', 'etapa_fora_escopo'],
                $bruto['modalidades']['sem_etapa'], $r['modalidades']['sem_etapa']),
        ];
        $r['titularidade']['pendencias']['participacao_adicional_sem_contrato_T04_S04'] = $this->alimentacaoDuplicata(
            $r['titularidade']['pendencias']['participacao_adicional_sem_contrato_T04_S04'],
            $r['titularidade']['aee'], $r['titularidade']['complementares']);
        $r['titularidade']['pendencias']['modalidade_sem_slot_legado'] = $this->alimentacaoDuplicata(
            $r['titularidade']['pendencias']['modalidade_sem_slot_legado'], $r['modalidades']['eja']);
        foreach (['inferido', 'desconhecido', 'divergente'] as $estado) {
            $r['jornada']['pendencias']['jornada_'.$estado] = $this->alimentacaoDuplicata(
                $r['jornada']['pendencias']['jornada_'.$estado], $r['jornada'][$estado]);
        }

        $this->alimentacaoCobertura($r, $bruto['cobertura_no_corte'], $c);
        $this->alimentacaoOperacional($r, $bruto);
        $this->alimentacaoCoordenar($r);
        $this->alimentacaoPercentuais($r);

        return $r;
    }

    private function alimentacaoCobertura(array &$r, array $v, ?int $curriculares): void
    {
        $e = $v['esperados'];
        $c = $v['com_marca'];
        $s = $v['sem_marca_comprovada'];
        $p = $v['presentes_identificados'];
        $grupo = &$r['cobertura_no_corte'];
        if ($e === null || $c === null || $s === null || $e !== $c + $s
            || ($e > 0 && $e !== $curriculares)
            || ($c === 0 ? $p !== null : ($p === null || $p > $c))) {
            $this->mascararEducacaoEspecialGrupo($grupo, 'base_nao_comprovada');

            return;
        }
        if ($e === 0) {
            // Sem universo esperado no corte: pode ser dia não letivo,
            // não prova inexistência de matrículas.
            $this->mascararEducacaoEspecialGrupo($grupo, 'sem_base_de_cobertura_no_corte');
            $grupo['presentes_identificados'] = $this->celula(null, 'sem_base_de_cobertura_no_corte');

            return;
        }
        $grupo['esperados'] = $r['titularidade']['curriculares_elegiveis'];
        if ($c === 0) {
            // Sem marcas admissíveis não há base para contar presentes.
            // Não anunciar zero nem faixa de proteção para essa fonte.
            $grupo['com_marca'] = $this->celula(null, 'sem_marcas_comprovadas');
            $grupo['presentes_identificados'] = $this->celula(null, 'sem_marcas_comprovadas');
            $grupo['sem_marca_comprovada'] = $grupo['esperados'];
        } elseif ($grupo['esperados']['valor'] === null || $c < self::LIMITE || $s < self::LIMITE) {
            foreach (['com_marca', 'sem_marca_comprovada', 'presentes_identificados'] as $campo) {
                $grupo[$campo] = $this->celula(null, 'supressao_complementar');
            }
        } elseif ($p < self::LIMITE || $c - $p < self::LIMITE) {
            // A diferença entre marcas e presentes é também uma
            // contagem de vínculos, embora não tenha célula própria.
            $grupo['presentes_identificados'] = $this->celula(null, 'supressao_complementar');
        }
        $grupo['pendencias'] = $this->buscaAtivaParticao($v['pendencias'], self::ALIMENTACAO_PENDENCIAS['cobertura_no_corte'],
            $s, $grupo['sem_marca_comprovada']);
    }

    private function alimentacaoOperacional(array &$r, array $bruto): void
    {
        $c = $bruto['calendario'];
        $s = $bruto['sugestao'];
        $p = $bruto['porcoes'];
        // As contagens de dias, serviços e porções não são contagens de
        // pessoas. Zero confirmado é legítimo quando a fonte existe.
        foreach ([
            ['calendario', 'dias_letivos', ['dias_letivos_com_registro', 'dias_letivos_sem_registro']],
            ['porcoes', 'slots_registrados', ['slots_validos', 'slots_invalidos']],
            ['porcoes', 'slots_validos', ['slots_validos_letivos', 'slots_validos_nao_letivos']],
        ] as [$grupo, $total, $partes]) {
            if (! $this->educacaoEspecialSoma(array_map(fn (string $k): ?int => $bruto[$grupo][$k], $partes), $bruto[$grupo][$total])) {
                foreach ([$total, ...$partes] as $campo) {
                    $r[$grupo][$campo] = $this->celula(null, 'base_nao_comprovada');
                }
            }
        }
        if (! $this->educacaoEspecialSoma([$s['dias_letivos_com_sugestao_parcial_ou_total'], $s['dias_letivos_sem_sugestao_comprovavel']], $c['dias_letivos'])) {
            foreach (['dias_letivos_com_sugestao_parcial_ou_total', 'dias_letivos_sem_sugestao_comprovavel', 'presencas_identificadas_pessoas_dia'] as $campo) {
                $r['sugestao'][$campo] = $this->celula(null, 'base_nao_comprovada');
            }
        } elseif ($s['dias_letivos_com_sugestao_parcial_ou_total'] === 0 && $s['presencas_identificadas_pessoas_dia'] === null) {
            $r['sugestao']['presencas_identificadas_pessoas_dia'] = $this->celula(null, 'sem_sugestao_comprovavel');
        }
        foreach ([
            'quantidade_registrada' => ['slots_validos', 'sem_slots_validos'],
            'quantidade_em_dia_letivo' => ['slots_validos_letivos', 'sem_slots_validos_letivos'],
            'quantidade_em_dia_nao_letivo' => ['slots_validos_nao_letivos', 'sem_slots_validos_nao_letivos'],
        ] as $campo => [$base, $motivo]) {
            if ($p[$base] === 0 && $p[$campo] === null) {
                $r['porcoes'][$campo] = $this->celula(null, $motivo);
            } elseif ($p[$base] === null || $p[$base] === 0 || $p[$campo] === null) {
                $r['porcoes'][$campo] = $this->celula(null, 'base_nao_comprovada');
            }
        }
        // Os três motivos de dia sem sugestão são exclusivos. Outros
        // motivos de dias se sobrepõem a eles. Slots válidos são
        // comparáveis ou não têm sugestão armazenada/atual comprovada.
        if (! $this->educacaoEspecialSoma([
            $s['pendencias']['dia_letivo_sem_chamada'], $s['pendencias']['etapa_legada_ambigua'],
            $s['pendencias']['chamada_sem_marca_compativel'],
        ], $s['dias_letivos_sem_sugestao_comprovavel'])
            || ! $this->educacaoEspecialSoma([
                $s['slots_comparaveis'], $s['pendencias']['slot_sem_sugestao_armazenada_comprovavel'],
                $s['pendencias']['slot_sem_sugestao_atual_comprovavel'],
            ], $p['slots_validos'])) {
            foreach (self::ALIMENTACAO_PENDENCIAS_SUGESTAO_EM_BLOCO as $motivo) {
                $r['sugestao']['pendencias'][$motivo] = $this->celula(null, 'base_nao_comprovada');
            }
        }
        // Resultados de igualdade/diferença por slot podem transformar
        // porções em contagem de presentes (inclusive um único slot).
        // A fotografia anual não prova que cada comparação tem base
        // divulgável. Mascarar o resultado, não os serviços ou porções.
        foreach ([
            ['sugestao', 'slots_sugestao_divergente', 'slots_comparaveis', 'sem_slots_comparaveis'],
            ['porcoes', 'slots_quantidade_diferente_da_sugestao', 'slots_com_sugestao_atual', 'sem_sugestao_atual'],
        ] as [$grupo, $campo, $base, $motivo]) {
            $n = $bruto[$grupo][$campo];
            $b = $bruto[$grupo][$base];
            $r[$grupo][$campo] = $this->celula(null, match (true) {
                $b === 0 && $n === null => $motivo,
                $b === null || $n === null || $n > $b || $b === 0 => 'base_nao_comprovada',
                default => 'supressao_complementar',
            });
        }
        $r['sugestao']['pendencias']['sugestao_atual_diverge_da_armazenada'] = $this->alimentacaoDuplicata(
            $r['sugestao']['pendencias']['sugestao_atual_diverge_da_armazenada'], $r['sugestao']['slots_sugestao_divergente']);

        // Pendências de calendário e de serviço são dias/slots, não
        // crianças. As duplicatas só repetem o total já divulgado.
        foreach ([
            ['calendario', 'dia_letivo_sem_registro', 'dias_letivos_sem_registro'],
            ['calendario', 'registro_em_dia_nao_letivo', 'dias_nao_letivos_com_registro'],
            ['sugestao', 'chamada_em_dia_nao_letivo', 'dias_nao_letivos_com_chamada'],
            ['porcoes', 'quantidade_ou_confirmacao_invalida', 'slots_invalidos'],
        ] as [$grupo, $motivo, $campo]) {
            $r[$grupo]['pendencias'][$motivo] = $this->alimentacaoDuplicata($r[$grupo]['pendencias'][$motivo], $r[$grupo][$campo]);
        }
    }

    /** Não liberar uma soma ou cópia de parcelas ocultas. */
    private function alimentacaoDuplicata(array $celula, array ...$bases): array
    {
        $valores = [];
        foreach ($bases as $base) {
            if ($base['valor'] === null) {
                return $this->celula(null, in_array($base['motivo'], self::ALIMENTACAO_INDISPONIVEL, true)
                    ? $base['motivo'] : 'supressao_complementar');
            }
            $valores[] = $base['valor'];
        }
        if ($celula['valor'] === null) {
            return $celula;
        }

        return $celula['valor'] === array_sum($valores) ? $celula : $this->celula(null, 'base_nao_comprovada');
    }

    private function alimentacaoOcultar(array $celula): array
    {
        return $this->celula(null, in_array($celula['motivo'], self::ALIMENTACAO_INDISPONIVEL, true)
            ? $celula['motivo'] : 'supressao_complementar');
    }

    private function alimentacaoCoordenar(array &$r): void
    {
        // Aplicar novamente depois da verificação da redundância da rede.
        $t = &$r['titularidade'];
        $v = &$r['cobertura_no_corte'];
        $j = &$r['jornada'];
        if ($t['curriculares_elegiveis']['valor'] === null) {
            foreach (self::ALIMENTACAO_CAMPOS['modalidades'] as $campo) {
                $r['modalidades'][$campo] = $this->alimentacaoOcultar($r['modalidades'][$campo]);
            }
            foreach (self::ALIMENTACAO_CAMPOS['jornada'] as $campo) {
                $j[$campo] = $this->alimentacaoOcultar($j[$campo]);
            }
            $v['esperados'] = $this->alimentacaoOcultar($v['esperados']);
        }
        foreach ([
            'indeterminados' => ['alocacao_nao_comprovada', 'conflito_de_vinculos', 'tipo_curricular_nao_comprovado'],
            'sem_etapa' => ['sem_etapa', 'etapa_divergente', 'etapa_fora_escopo'],
        ] as $pai => $motivos) {
            $base = $pai === 'indeterminados' ? $t[$pai] : $r['modalidades'][$pai];
            if ($base['valor'] === null) {
                foreach ($motivos as $motivo) {
                    $t['pendencias'][$motivo] = $this->alimentacaoOcultar($t['pendencias'][$motivo]);
                }
            }
        }
        $t['pendencias']['participacao_adicional_sem_contrato_T04_S04'] = $this->alimentacaoDuplicata(
            $t['pendencias']['participacao_adicional_sem_contrato_T04_S04'], $t['aee'], $t['complementares']);
        $t['pendencias']['modalidade_sem_slot_legado'] = $this->alimentacaoDuplicata(
            $t['pendencias']['modalidade_sem_slot_legado'], $r['modalidades']['eja']);
        foreach (['inferido', 'desconhecido', 'divergente'] as $estado) {
            $j['pendencias']['jornada_'.$estado] = $this->alimentacaoDuplicata($j['pendencias']['jornada_'.$estado], $j[$estado]);
        }
        // Esperados repete o curricular somente no corte com base.
        if ($v['esperados']['valor'] !== null) {
            $v['esperados'] = $this->alimentacaoDuplicata($v['esperados'], $t['curriculares_elegiveis']);
        }
        if ($v['esperados']['valor'] === null || ($v['com_marca']['motivo'] !== 'sem_marcas_comprovadas'
            && ($v['com_marca']['valor'] === null || $v['sem_marca_comprovada']['valor'] === null))) {
            foreach (['com_marca', 'sem_marca_comprovada', 'presentes_identificados'] as $campo) {
                $v[$campo] = $this->alimentacaoOcultar($v[$campo]);
            }
        }
        if ($v['sem_marca_comprovada']['valor'] === null) {
            foreach ($v['pendencias'] as &$celula) {
                $celula = $this->alimentacaoOcultar($celula);
            }
            unset($celula);
        }
        foreach ([
            ['calendario', 'dia_letivo_sem_registro', 'dias_letivos_sem_registro'],
            ['calendario', 'registro_em_dia_nao_letivo', 'dias_nao_letivos_com_registro'],
            ['sugestao', 'chamada_em_dia_nao_letivo', 'dias_nao_letivos_com_chamada'],
            ['sugestao', 'sugestao_atual_diverge_da_armazenada', 'slots_sugestao_divergente'],
            ['porcoes', 'quantidade_ou_confirmacao_invalida', 'slots_invalidos'],
        ] as [$grupo, $motivo, $campo]) {
            $r[$grupo]['pendencias'][$motivo] = $this->alimentacaoDuplicata($r[$grupo]['pendencias'][$motivo], $r[$grupo][$campo]);
        }
        // Nenhum subconjunto de motivos sobrepostos é divulgado se uma
        // de suas bases ou outra célula do bloco não for publicável.
        $publicar = $r['calendario']['dias_letivos']['valor'] !== null
            && $r['sugestao']['dias_letivos_sem_sugestao_comprovavel']['valor'] !== null
            && $r['sugestao']['dias_letivos_com_sugestao_parcial_ou_total']['valor'] !== null
            && $r['sugestao']['slots_comparaveis']['valor'] !== null
            && $r['porcoes']['slots_validos']['valor'] !== null;
        foreach (self::ALIMENTACAO_PENDENCIAS_SUGESTAO_EM_BLOCO as $motivo) {
            $publicar = $publicar && $r['sugestao']['pendencias'][$motivo]['valor'] !== null;
        }
        if (! $publicar) {
            foreach (self::ALIMENTACAO_PENDENCIAS_SUGESTAO_EM_BLOCO as $motivo) {
                $r['sugestao']['pendencias'][$motivo] = $this->alimentacaoOcultar($r['sugestao']['pendencias'][$motivo]);
            }
        }
    }

    private function alimentacaoRedeCelula(array $rede, array $escolas): array
    {
        if (in_array($rede['motivo'], self::ALIMENTACAO_INDISPONIVEL, true)) {
            return $rede;
        }
        $valores = array_column($escolas, 'valor');
        if ($rede['valor'] === null || in_array(null, $valores, true) || $rede['valor'] !== array_sum($valores)) {
            return $this->celula(null, 'supressao_complementar');
        }

        return $rede;
    }

    private function alimentacaoPercentuais(array &$r): void
    {
        foreach ([
            ['calendario', 'cobertura_registro_pct', 'dias_letivos_com_registro', 'calendario', 'dias_letivos', 'sem_dias_letivos'],
            ['sugestao', 'cobertura_sugestao_pct', 'dias_letivos_com_sugestao_parcial_ou_total', 'calendario', 'dias_letivos', 'sem_dias_letivos'],
            ['cobertura_no_corte', 'cobertura_pct', 'com_marca', 'cobertura_no_corte', 'esperados', 'sem_base_de_cobertura_no_corte'],
        ] as [$grupo, $campo, $numerador, $base, $denominador, $motivo]) {
            $n = $r[$grupo][$numerador];
            $d = $r[$base][$denominador];
            if ($d['valor'] === 0) {
                $r[$grupo][$campo] = $this->celula(null, $motivo);
            } elseif (in_array($d['motivo'], self::ALIMENTACAO_INDISPONIVEL, true) || in_array($n['motivo'], self::ALIMENTACAO_INDISPONIVEL, true)) {
                $r[$grupo][$campo] = $this->celula(null, in_array($d['motivo'], self::ALIMENTACAO_INDISPONIVEL, true) ? $d['motivo'] : $n['motivo']);
            } else {
                $r[$grupo][$campo] = $this->alfabetizacaoPercentual($n, $d);
            }
        }
    }

    private const TCE_MATRICULAS = [
        'registros_no_ano', 'candidatos_no_corte', 'comprovadas_no_corte', 'curriculares', 'adicionais', 'indeterminadas',
    ];

    private const TCE_CONSUMIDORES = [
        'painel_rede' => 'status_atual_nao_reconstitui_corte',
        'relatorio_mensal' => 'estoque_atual_nao_e_movimento_da_competencia',
        'conferencia_censo' => 'referencia_censitaria_distinta_do_corte',
        'equidade_universo_bruto' => 'ativos_e_concluidos_com_turma_atual_antes_da_protecao',
    ];

    private const TCE_MOTIVOS_INDISPONIVEIS = [
        'escola_fora_do_escopo_ativo_do_consumidor', 'exercicio_do_consumidor_distinto_ou_indisponivel',
        'base_de_comparacao_nao_comprovada',
    ];

    private const TCE_OPERACIONAIS = [
        'calendario' => ['dias_planejados_ano', 'dias_planejados_ate_corte', 'dias_abaixo_referencia'],
        'cobertura' => [
            'turmas_com_alocacao_no_periodo', 'turmas_sem_calendario_explicito', 'turmas_dia_esperadas',
            'turmas_dia_com_chamada', 'turmas_dia_sem_chamada', 'sessoes_sem_marca',
        ],
    ];

    private const TCE_PENDENCIAS = [
        'matriculas' => [
            'sem_registros_de_matricula_no_ano', 'alocacao_ou_janela_indeterminada', 'conflito_de_vinculos',
            'matricula_ativa_com_inicio_posterior_ao_corte', 'composicao_ativos_diverge_do_corte',
        ],
        'calendario' => [
            'calendario_anual_sem_registro_explicito', 'calendario_ate_corte_sem_registro_explicito',
            'aplicabilidade_minimo_nao_comprovada', 'planejamento_anual_abaixo_referencia_provisoria',
        ],
        'cobertura' => [
            'sem_turma_com_alocacao_curricular_comprovada_no_periodo', 'vigencia_do_horario_nao_comprovada',
            'turmas_sem_calendario_explicito', 'turmas_sem_horario_explicito',
            'turma_dia_letivo_sem_chamada', 'sessao_sem_marca',
        ],
    ];

    /** Inventário interno, sem responder quesitos nem identificar pessoas ou escolas. */
    public function paraTce(array $dados): array
    {
        if (($dados['uso_interno'] ?? false) !== true
            || ($dados['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($dados['projetada_para_divulgacao'] ?? false) === true
            || ($dados['estado_validacao'] ?? null) !== 'provisorio_C04'
            || ($dados['tipo_exercicio'] ?? null) !== 'ano_letivo'
            || ! is_array($dados['escolas'] ?? null)) {
            throw new InvalidArgumentException('Fonte interna TCE inválida.');
        }
        $disponivel = ($dados['disponivel'] ?? false) === true;
        $r = [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'projetada_para_divulgacao' => true,
            'tipo_exercicio' => 'ano_letivo', 'estado_validacao' => 'provisorio_C04',
            'rotulo' => 'Inventário interno de evidências; não resposta, nota, remessa ou conformidade TCE-SP.',
            'disponivel' => $disponivel, 'motivo' => $disponivel ? null : 'corte_indisponivel',
            'exercicio' => $this->tceExercicio($dados['exercicio'] ?? null),
            'corte' => $this->dataAlfabetizacao($dados['corte'] ?? null),
            'atributos_na_emissao' => $this->dataAlfabetizacao($dados['atributos_na_emissao'] ?? null),
            'recortes' => [], 'escolas' => [], 'rede' => null,
        ];
        if (! $disponivel || $dados['escolas'] === []) {
            if ($disponivel) {
                $r['motivo'] = 'sem_escolas_no_escopo';
            }

            return $r;
        }

        $r['recortes'] = $this->tceRecortes($dados['recortes'] ?? [], $r['exercicio'], $r['corte']);
        foreach ($dados['escolas'] as $escola) {
            $r['escolas'][] = $this->tceUnidade($escola);
        }
        $r['rede'] = $this->tceRede($dados['rede'] ?? [], $r['escolas']);

        return $r;
    }

    private function tceExercicio(mixed $ano): ?int
    {
        return is_int($ano) && $ano >= 1 && $ano <= 9999 ? $ano : null;
    }

    private function tceRecortes(array $dados, ?int $ano, ?string $corte): array
    {
        $censo = $dados['conferencia_censo'] ?? [];
        $motivosCenso = [
            'ano_configurado_sem_cadastro', 'exercicio_configurado_diverge_do_selecionado',
            'status_atual_e_referencia_censitaria_distintos_do_corte',
        ];

        return [
            'painel_rede' => ['exercicio' => $ano, 'referencia' => 'status_atual_na_emissao',
                'motivo' => 'status_atual_nao_reconstitui_corte'],
            'relatorio_mensal' => ['exercicio' => $ano, 'competencia' => $corte === null ? null : substr($corte, 0, 7),
                'referencia' => 'matriculas_ativas_na_emissao', 'motivo' => 'estoque_atual_distinto_de_movimentos_da_competencia'],
            'conferencia_censo' => ['exercicio' => $this->tceExercicio($censo['exercicio'] ?? null),
                'referencia_etaria' => $this->dataAlfabetizacao($censo['referencia_etaria'] ?? null),
                'referencia_censitaria' => $this->dataAlfabetizacao($censo['referencia_censitaria'] ?? null),
                'motivo' => in_array($censo['motivo'] ?? null, $motivosCenso, true) ? $censo['motivo'] : 'base_de_comparacao_nao_comprovada'],
            'equidade' => ['exercicio' => $ano, 'motivo' => 'ativos_e_concluidos_com_turma_atual_antes_da_protecao'],
            'hoje_na_escola' => ['motivo' => 'referencia_vigente_na_emissao_e_ultimo_dia_letivo_transcorrido'],
            'frequencia_mensal' => ['motivo' => 'competencia_e_turma_atual_com_fim_inclusivo_sem_cobertura_esperada'],
            'presenca' => ['motivo' => 'mes_do_exercicio_civil_com_alocacao_temporal_e_cobertura_propria'],
            'tempo_integral' => ['motivo' => 'subuniverso_jornada_pessoas_distintas_nao_comparavel_a_total_de_vinculos'],
            'alfabetizacao' => ['motivo' => 'subuniverso_serie_1_2_textual_nao_comparavel_a_total_de_vinculos'],
            'fila' => ['motivo' => 'pedido_ano_ingresso_nao_equivale_a_matricula'],
            'educacenso' => ['motivo' => 'referencia_oficial_e_universo_de_registros_distintos_do_corte'],
            'ano_civil' => ['motivo' => 'exercicio_civil_nao_equivale_ao_ano_letivo'],
        ];
    }

    private function tceUnidade(array $u, bool $rede = false): array
    {
        $r = ['matriculas' => [], 'consumidores' => [], 'calendario' => [], 'cobertura' => []];
        $m = $u['matriculas'] ?? [];
        $bruto = $this->buscaAtivaValores($m, self::TCE_MATRICULAS);
        foreach ($bruto as $campo => $n) {
            $motivo = $n === null && $bruto['registros_no_ano'] === null && ! $rede
                ? 'sem_registros_de_matricula_no_ano' : $this->motivo($n);
            $r['matriculas'][$campo] = $this->celula($n, $motivo);
        }
        $mat = &$r['matriculas'];
        $candidatos = $bruto['candidatos_no_corte'];
        $comprovadas = $bruto['comprovadas_no_corte'];
        $indeterminadas = $bruto['indeterminadas'];
        // Na escola o produtor deixa comprovadas/curriculares/adicionais
        // nulos se só há indeterminadas. Nunca converter isso em zero.
        if ($comprovadas === null && $bruto['registros_no_ano'] !== null) {
            foreach (['comprovadas_no_corte', 'curriculares', 'adicionais'] as $campo) {
                $mat[$campo] = $this->celula(null, 'base_de_corte_nao_comprovada');
            }
            if ($candidatos !== null && $indeterminadas === $candidatos && ! $rede) {
                // A igualdade entre candidatos e indeterminadas revelaria
                // uma base comprovada nula como se fosse zero observado.
                $mat['indeterminadas'] = $this->celula(null, 'supressao_complementar');
            }
        } elseif ($candidatos !== null && $comprovadas !== null && $indeterminadas !== null) {
            $this->tceParticao($mat, $bruto, 'candidatos_no_corte', ['comprovadas_no_corte', 'indeterminadas']);
            $this->tceParticao($mat, $bruto, 'comprovadas_no_corte', ['curriculares', 'adicionais']);
        }
        // Registros do ano contém os candidatos. Proteger a diferença
        // implícita sem retirar o total de candidatos que serve de pai.
        if ($bruto['registros_no_ano'] !== null && $candidatos !== null) {
            if ($bruto['registros_no_ano'] < $candidatos) {
                $mat['registros_no_ano'] = $this->celula(null, 'base_nao_comprovada');
            } elseif ($mat['candidatos_no_corte']['valor'] === null
                || $bruto['registros_no_ano'] - $candidatos < self::LIMITE) {
                $mat['registros_no_ano'] = $this->tceOcultar($mat['registros_no_ano']);
            }
        }
        foreach (self::TCE_PENDENCIAS['matriculas'] as $campo) {
            $n = $this->contagem($m['pendencias'][$campo] ?? 0);
            $flag = in_array($campo, ['sem_registros_de_matricula_no_ano', 'composicao_ativos_diverge_do_corte'], true);
            $mat['pendencias'][$campo] = $this->celula($n, $flag ? ($n === null ? 'base_nao_comprovada' : null) : $this->motivo($n));
        }
        $duplicata = $mat['pendencias']['alocacao_ou_janela_indeterminada'];
        $mat['pendencias']['alocacao_ou_janela_indeterminada'] = $mat['indeterminadas']['valor'] === null
            ? $mat['indeterminadas'] : ($duplicata['valor'] === $mat['indeterminadas']['valor']
                ? $duplicata : $this->celula(null, 'base_nao_comprovada'));
        $this->tcePendenciasMatriculas($mat);

        foreach (self::TCE_OPERACIONAIS as $grupo => $campos) {
            foreach ($campos as $campo) {
                $n = $this->contagem($u[$grupo][$campo] ?? null);
                $motivo = match ($campo) {
                    'dias_planejados_ano' => 'calendario_anual_sem_registro_explicito',
                    'dias_planejados_ate_corte' => 'calendario_ate_corte_sem_registro_explicito',
                    'dias_abaixo_referencia' => 'referencia_anual_nao_comprovada',
                    'turmas_com_alocacao_no_periodo', 'turmas_sem_calendario_explicito' => 'sem_turma_com_alocacao_curricular_comprovada_no_periodo',
                    default => 'base_de_cobertura_nao_comprovada',
                };
                $r[$grupo][$campo] = $this->celula($n, $n === null ? $motivo : null);
            }
            foreach (self::TCE_PENDENCIAS[$grupo] as $campo) {
                $n = $this->contagem($u[$grupo]['pendencias'][$campo] ?? 0);
                $r[$grupo]['pendencias'][$campo] = $this->celula($n, $n === null ? 'base_nao_comprovada' : null);
            }
        }
        $minimo = $rede ? 'minimo_anual_provisorio_por_escola' : 'minimo_anual_provisorio';
        $n = $u['calendario'][$minimo] ?? null;
        $r['calendario'][$minimo] = $this->celula($n === 200 ? 200 : null, $n === 200 ? null : 'aplicabilidade_minimo_nao_comprovada');
        if ($rede) {
            $r['calendario']['unidade'] = 'escola_dias';
        }
        $this->tceOperacionais($r);

        if (! $rede) {
            foreach (self::TCE_CONSUMIDORES as $nome => $recorte) {
                $r['consumidores'][$nome] = $this->tceConsumidor($u['consumidores'][$nome] ?? [], $recorte, $comprovadas, $mat['comprovadas_no_corte']);
            }
            $this->tceCoordenarConsumidores($r);
        }

        return $r;
    }

    private function tceParticao(array &$m, array $bruto, string $pai, array $filhos): void
    {
        $total = $bruto[$pai];
        $parcelas = array_map(fn (string $k): ?int => $bruto[$k], $filhos);
        if ($total === null || in_array(null, $parcelas, true) || array_sum($parcelas) !== $total) {
            foreach ($filhos as $campo) {
                $m[$campo] = $this->celula(null, 'base_nao_comprovada');
            }

            return;
        }
        // Duas parcelas, pai e várias comparações redundantes: ocultar
        // as duas juntas, sem anunciar qual foi a pequena.
        if ($m[$pai]['valor'] === null || array_filter($parcelas, fn (int $n): bool => $n < self::LIMITE) !== []) {
            foreach ($filhos as $campo) {
                $m[$campo] = $this->celula(null, 'supressao_complementar');
            }
        }
    }

    private function tcePendenciasMatriculas(array &$mat): void
    {
        $registros = $mat['registros_no_ano']['valor'];
        $candidatos = $mat['candidatos_no_corte']['valor'];
        $indeterminadas = $mat['indeterminadas']['valor'];
        $conflitos = $mat['pendencias']['conflito_de_vinculos']['valor'];
        $posteriores = $mat['pendencias']['matricula_ativa_com_inicio_posterior_ao_corte']['valor'];
        // Conflitos são subconjunto das indeterminadas; inícios
        // posteriores são subconjunto dos registros fora do corte.
        $this->tceBloco($mat['pendencias'], $registros !== null && $candidatos !== null
            && $indeterminadas !== null && $mat['comprovadas_no_corte']['valor'] !== null
            && $conflitos !== null && $posteriores !== null
            && $indeterminadas - $conflitos >= self::LIMITE
            && $registros - $candidatos - $posteriores >= self::LIMITE);
    }

    private function tceConsumidor(array $c, string $recorte, ?int $base, array $basePublica): array
    {
        $n = $this->contagem($c['contagem_na_emissao'] ?? null);
        $d = $c['diferenca_para_corte'] ?? null;
        $motivo = $c['motivo'] ?? null;
        $estrutural = in_array($motivo, self::TCE_MOTIVOS_INDISPONIVEIS, true);
        $r = [
            'contagem_na_emissao' => $this->celula($n, $n === null && $estrutural ? $motivo : $this->motivo($n)),
            'diferenca_para_corte' => $this->celula(null, 'base_de_comparacao_nao_comprovada'),
            'motivo' => 'base_de_comparacao_nao_comprovada', 'regra_de_recorte' => $recorte,
        ];
        if ($d === null && $estrutural) {
            $r['diferenca_para_corte'] = $this->celula(null, $motivo);
            $r['motivo'] = $motivo;
            // A contagem de outro exercício tem unidade temporal
            // distinta. Não a confundir com uma diferença no corte.
            if ($basePublica['valor'] === null && $motivo !== 'exercicio_do_consumidor_distinto_ou_indisponivel') {
                $r['contagem_na_emissao'] = $this->tceOcultar($r['contagem_na_emissao']);
            }

            return $r;
        }
        if (! is_int($d) || $base === null || $n === null || $d !== $n - $base
            || $motivo !== ($d === 0 ? $recorte : 'divergencia_de_contagem')) {
            $r['contagem_na_emissao'] = $this->celula(null, 'base_nao_comprovada');

            return $r;
        }
        if ($basePublica['valor'] === null || $r['contagem_na_emissao']['valor'] === null || abs($d) < self::LIMITE) {
            // Ocultar a contagem também: se base e contagem fossem
            // públicas, mascarar só a diferença seria inútil. O motivo
            // de divergência/igualdade não pode denunciar o resultado.
            $r['contagem_na_emissao'] = $this->tceOcultar($r['contagem_na_emissao']);
            $r['diferenca_para_corte'] = $this->celula(null, 'supressao_complementar');
            $r['motivo'] = 'comparacao_protegida';
        } else {
            $r['diferenca_para_corte'] = $this->celula($d, null);
            $r['motivo'] = 'divergencia_de_contagem';
        }

        return $r;
    }

    private function tceCoordenarConsumidores(array &$r): void
    {
        $mat = &$r['matriculas'];
        $cons = &$r['consumidores'];
        $base = $mat['comprovadas_no_corte']['valor'];
        // Painel da rede e relatório mensal são a mesma contagem.
        // Uma máscara de uma cópia deve valer também na outra.
        $p = $cons['painel_rede']['contagem_na_emissao']['valor'];
        $m = $cons['relatorio_mensal']['contagem_na_emissao']['valor'];
        $ocultar = [];
        if ($p === null || $m === null || $p !== $m) {
            $ocultar = ['painel_rede' => true, 'relatorio_mensal' => true];
        }
        // Outros consumidores com bases distintas podem ter contagens
        // próximas. Não publicar duas contagens cuja diferença positiva
        // em módulo esteja abaixo do limiar. Igualdade entre cópias
        // públicas não acrescenta uma nova contagem.
        foreach ($cons as $nome => $c) {
            $n = $c['contagem_na_emissao']['valor'];
            if ($n === null) {
                // Nem uma diferença redundante pode reintroduzir uma
                // contagem cujo valor foi recusado pela rede.
                if ($c['diferenca_para_corte']['valor'] !== null) {
                    $ocultar[$nome] = true;
                }

                continue;
            }
            if ($base === null && $c['motivo'] !== 'exercicio_do_consumidor_distinto_ou_indisponivel') {
                $ocultar[$nome] = true;
            }
            foreach (self::TCE_MATRICULAS as $campo) {
                $v = $mat[$campo]['valor'];
                if ($v !== null && $n !== $v && abs($n - $v) < self::LIMITE) {
                    $ocultar[$nome] = true;
                }
            }
            foreach ($cons as $outro => $c2) {
                $v = $c2['contagem_na_emissao']['valor'];
                if ($v !== null && $v !== $n && abs($n - $v) < self::LIMITE) {
                    $ocultar[$nome] = $ocultar[$outro] = true;
                }
            }
        }
        if (isset($ocultar['painel_rede']) || isset($ocultar['relatorio_mensal'])) {
            $ocultar['painel_rede'] = $ocultar['relatorio_mensal'] = true;
        }
        foreach ($ocultar as $nome => $ignorado) {
            $cons[$nome]['contagem_na_emissao'] = $this->tceOcultar($cons[$nome]['contagem_na_emissao']);
            $cons[$nome]['diferenca_para_corte'] = $this->tceOcultar($cons[$nome]['diferenca_para_corte']);
            if (! in_array($cons[$nome]['motivo'], self::TCE_MOTIVOS_INDISPONIVEIS, true)) {
                $cons[$nome]['motivo'] = 'comparacao_protegida';
            }
        }
        // O indicador binário de composição dos ativos não é uma
        // contagem de pessoas, mas pode revelar uma divergência ocultada.
        if ($cons['painel_rede']['diferenca_para_corte']['valor'] === null) {
            $this->tceBloco($mat['pendencias'], false);
        }
    }

    private function tceOperacionais(array &$r): void
    {
        $c = &$r['cobertura'];
        $e = $c['turmas_dia_esperadas']['valor'];
        $com = $c['turmas_dia_com_chamada']['valor'];
        $sem = $c['turmas_dia_sem_chamada']['valor'];
        $vazias = $c['sessoes_sem_marca']['valor'];
        if ($e !== null && ($com === null || $sem === null || $e !== $com + $sem || $vazias === null || $vazias > $com)) {
            foreach (['turmas_dia_esperadas', 'turmas_dia_com_chamada', 'turmas_dia_sem_chamada', 'sessoes_sem_marca'] as $campo) {
                $c[$campo] = $this->celula(null, 'base_nao_comprovada');
            }
        }
        foreach ([
            'vigencia_do_horario_nao_comprovada' => 'turmas_com_alocacao_no_periodo',
            'turmas_sem_calendario_explicito' => 'turmas_sem_calendario_explicito',
            'turma_dia_letivo_sem_chamada' => 'turmas_dia_sem_chamada',
            'sessao_sem_marca' => 'sessoes_sem_marca',
        ] as $motivo => $campo) {
            $duplicata = $c['pendencias'][$motivo];
            $base = $c[$campo];
            $c['pendencias'][$motivo] = $duplicata['valor'] === null ? $duplicata
                : ($base['valor'] === null ? $this->tceOcultar($base)
                    : ($duplicata['valor'] === $base['valor'] ? $duplicata : $this->celula(null, 'base_nao_comprovada')));
        }
        // Operacionais: nenhum limiar; motivos sobrepostos em bloco.
        $this->tceBloco($c['pendencias'], true);
        $this->tceBloco($r['calendario']['pendencias'], true);
    }

    private function tceOcultar(array $celula): array
    {
        if ($celula['valor'] === null) {
            return $celula;
        }

        return $this->celula(null, 'supressao_complementar');
    }

    private function tceBloco(array &$celulas, bool $basePublica): void
    {
        if (! $basePublica || in_array(null, array_column($celulas, 'valor'), true)) {
            foreach ($celulas as &$celula) {
                // Razões primárias dentro do bloco não devem anunciar
                // quais parcelas determinaram a máscara complementar.
                $celula = $celula['valor'] !== null || $celula['motivo'] === 'grupo_pequeno'
                    ? $this->celula(null, 'supressao_complementar') : $celula;
            }
            unset($celula);
        }
    }

    private function tceRedeCelula(array $celula, array $escolas): array
    {
        // Indisponibilidade do produtor é estrutural; proteção de uma
        // escola jamais vira zero nem é imputada pela soma das demais.
        if ($celula['valor'] === null && ! in_array($celula['motivo'], ['grupo_pequeno', 'supressao_complementar'], true)) {
            return $celula;
        }
        $valores = array_column($escolas, 'valor');
        if ($celula['valor'] === null || in_array(null, $valores, true) || $celula['valor'] !== array_sum($valores)) {
            return $this->celula(null, 'supressao_complementar');
        }

        return $celula;
    }

    private function tceRede(array $u, array $escolas): array
    {
        $r = $this->tceUnidade($u, rede: true);
        foreach (['matriculas', 'calendario', 'cobertura'] as $grupo) {
            foreach ($r[$grupo] as $campo => &$celula) {
                if ($campo === 'pendencias') {
                    foreach ($celula as $motivo => &$pendencia) {
                        $pendencia = $this->tceRedeCelula($pendencia,
                            array_map(fn (array $e): array => $e[$grupo]['pendencias'][$motivo], $escolas));
                    }
                    unset($pendencia);
                    $this->tceBloco($celula, true);
                } elseif (! in_array($campo, ['unidade', 'minimo_anual_provisorio_por_escola'], true)) {
                    $celula = $this->tceRedeCelula($celula, array_map(fn (array $e): array => $e[$grupo][$campo], $escolas));
                }
            }
            unset($celula);
        }
        // Não usar uma parcela pública da rede para recompor a outra.
        $mat = &$r['matriculas'];
        foreach ([
            'candidatos_no_corte' => ['comprovadas_no_corte', 'indeterminadas'],
            'comprovadas_no_corte' => ['curriculares', 'adicionais'],
        ] as $pai => $filhos) {
            if ($mat[$pai]['valor'] === null || $mat[$filhos[0]]['valor'] === null || $mat[$filhos[1]]['valor'] === null) {
                foreach ($filhos as $campo) {
                    $mat[$campo] = $this->tceOcultar($mat[$campo]);
                }
            }
        }
        if ($mat['candidatos_no_corte']['valor'] === null) {
            $mat['registros_no_ano'] = $this->tceOcultar($mat['registros_no_ano']);
        }
        $this->tcePendenciasMatriculas($mat);
        $this->tceOperacionais($r);

        foreach (self::TCE_CONSUMIDORES as $nome => $recorte) {
            $c = $u['consumidores'][$nome] ?? [];
            $parcelas = array_map(fn (array $e): array => $e['consumidores'][$nome], $escolas);
            $n = $this->contagem($c['contagem_na_emissao'] ?? null);
            $d = $c['diferenca_para_corte'] ?? null;
            $r['consumidores'][$nome] = [
                'contagem_na_emissao' => $this->tceRedeCelula($this->celula($n, $this->motivo($n)), array_column($parcelas, 'contagem_na_emissao')),
                'diferenca_para_corte' => $this->tceRedeCelula($this->celula(is_int($d) ? $d : null,
                    ! is_int($d) ? 'base_de_comparacao_nao_comprovada' : (abs($d) < self::LIMITE ? 'grupo_pequeno' : null)), array_column($parcelas, 'diferenca_para_corte')),
                'regra_de_recorte' => $recorte, 'motivo' => 'comparacao_protegida',
            ];
            if ($r['consumidores'][$nome]['diferenca_para_corte']['valor'] === null && is_int($d)) {
                $r['consumidores'][$nome]['contagem_na_emissao'] = $this->tceOcultar($r['consumidores'][$nome]['contagem_na_emissao']);
            }
            $publica = true;
            $contagens = array_fill_keys([...self::TCE_MOTIVOS_INDISPONIVEIS, $recorte, 'divergencia_de_contagem'], 0);
            foreach ($parcelas as $parcela) {
                if (! array_key_exists($parcela['motivo'], $contagens)) {
                    $publica = false;
                } else {
                    $contagens[$parcela['motivo']]++;
                }
            }
            $semComparacao = array_sum(array_intersect_key($contagens, array_flip(self::TCE_MOTIVOS_INDISPONIVEIS)));
            $divergencia = $contagens['divergencia_de_contagem'];
            $publica = $publica && ($c['escolas_sem_comparacao'] ?? null) === $semComparacao
                && ($c['escolas_com_divergencia'] ?? null) === $divergencia;
            foreach ($contagens as $motivo => $quantidade) {
                $publica = $publica && ($c['pendencias'][$motivo] ?? 0) === $quantidade;
            }
            $destino = &$r['consumidores'][$nome];
            $destino['escolas_com_divergencia'] = $this->celula($divergencia, $publica ? null : 'supressao_complementar');
            $destino['escolas_sem_comparacao'] = $this->celula($semComparacao, $publica ? null : 'supressao_complementar');
            $destino['pendencias'] = [];
            foreach ($contagens as $motivo => $quantidade) {
                $destino['pendencias'][$motivo] = $this->celula($quantidade, $publica ? null : 'supressao_complementar');
            }
            if ($publica && $semComparacao > 0) {
                $motivoEstrutural = 'base_de_comparacao_nao_comprovada';
                foreach (self::TCE_MOTIVOS_INDISPONIVEIS as $motivo) {
                    if ($contagens[$motivo] === count($escolas)) {
                        $motivoEstrutural = $motivo;
                    }
                }
                $destino['motivo'] = $motivoEstrutural;
                if ($d === null) {
                    $destino['diferenca_para_corte'] = $this->celula(null, $motivoEstrutural);
                }
            } elseif ($publica && $destino['diferenca_para_corte']['valor'] !== null) {
                $destino['motivo'] = 'divergencia_de_contagem';
            }
            unset($destino);
        }
        $this->tceCoordenarConsumidores($r);

        return $r;
    }
}
