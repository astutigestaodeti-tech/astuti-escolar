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
     * Ponderações não são partições de pessoas: AEE sobrepõe a escolarização
     * e VAAF/VAAT permitem inferência por subtração ou equações. Se houver
     * uma parcela pequena, proteger toda a partição ponderada da unidade.
     * A rede só é exibível se todas as parcelas escolares forem divulgáveis.
     * A saída usa unicamente células projetadas e não repassa os UUIDs.
     */
    public function paraFundeb(array $ponderadas, array $universo): array
    {
        if (($ponderadas['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($universo['exige_projecao_de_divulgacao'] ?? false) !== true
            || array_keys($ponderadas['escolas']) !== array_keys($universo['escolas'])) {
            throw new InvalidArgumentException('Fonte interna Fundeb inválida.');
        }
        $escolas = [];
        $ocultarRede = $this->motivo($this->contagem($universo['rede']['alunos_distintos'] ?? null)) !== null;
        $pendenciasRede = [];
        foreach ($ponderadas['escolas'] as $id => $escola) {
            $quantidade = $this->contagem($universo['escolas'][$id]['alunos_distintos'] ?? null);
            $ocultar = $this->motivo($quantidade) !== null;
            foreach ($escola['segmentos'] as $linha) {
                $grupo = $universo['escolas'][$id]['segmentos'][$linha['segmento']] ?? [];
                if ($this->motivo($this->contagem($grupo['alunos_distintos'] ?? null)) !== null
                    || $this->motivo($this->contagem($linha['matriculas'] ?? null)) !== null) {
                    $ocultar = true;
                }
            }
            $ocultarRede = $ocultarRede || $ocultar;
            foreach ($ponderadas['rede']['pendencias'] as $motivo => $n) {
                // Não permitir recuperar a parcela escolar pequena pela
                // diferença entre a rede e as outras escolas.
                if ($this->motivo($this->contagem($escola['pendencias'][$motivo] ?? 0)) !== null) {
                    $pendenciasRede[$motivo] = true;
                }
            }
            $escolas[] = $this->projetarFundebUnidade($escola, $ocultar, []);
        }

        return [
            'projetada_para_divulgacao' => true,
            'rede' => $this->projetarFundebUnidade($ponderadas['rede'], $ocultarRede, $pendenciasRede),
            'escolas' => $escolas,
        ];
    }

    private function projetarFundebUnidade(array $unidade, bool $ocultar, array $pendenciasOcultas): array
    {
        $proteger = function (?string $decimal) use ($ocultar): array {
            if ($decimal === null) {
                return ['valor' => null, 'motivo' => 'indisponivel'];
            }

            return $ocultar
                ? ['valor' => null, 'motivo' => 'supressao_complementar']
                : ['valor' => $decimal, 'motivo' => null];
        };
        $saida = [
            'estado' => $unidade['estado'],
            'motivo' => $unidade['motivo'],
            'vaaf' => $proteger($unidade['vaaf']),
            'vaat' => $proteger($unidade['vaat']),
            'segmentos' => [],
            'pendencias' => [],
        ];
        foreach ($unidade['segmentos'] as $linha) {
            $n = $this->contagem($linha['matriculas']);
            $saida['segmentos'][] = [
                'segmento' => $linha['segmento'],
                'multiplicador' => $linha['multiplicador'],
                'matriculas' => $this->celula($n, $this->motivo($n) ?? ($ocultar ? 'supressao_complementar' : null)),
                'vaaf' => $proteger($linha['vaaf']),
                'vaat' => $proteger($linha['vaat']),
            ];
        }
        foreach ($unidade['pendencias'] as $motivo => $n) {
            $n = $this->contagem($n);
            $saida['pendencias'][$motivo] = $this->celula($n, $this->motivo($n)
                ?? (isset($pendenciasOcultas[$motivo]) ? 'supressao_complementar' : null));
        }

        return $saida;
    }

    public const ETAPAS_TEMPO_INTEGRAL = [
        'creche' => 'Creche', 'pre_escola' => 'Pré-escola', 'fundamental_iniciais' => 'Fundamental - anos iniciais',
        'fundamental_finais' => 'Fundamental - anos finais', 'eja' => 'EJA', 'sem_etapa' => 'Etapa não comprovada',
    ];

    public const ESTADOS_TEMPO_INTEGRAL = [
        'integral_comprovado' => 'Integral comprovado', 'parcial_comprovado' => 'Parcial comprovado',
        'inferido' => 'Inferido', 'desconhecido' => 'Desconhecido', 'divergente' => 'Divergente',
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
}
