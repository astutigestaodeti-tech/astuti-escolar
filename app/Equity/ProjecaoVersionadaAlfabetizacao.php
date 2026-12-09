<?php

namespace App\Equity;

use App\Academics\SmallCellSuppression;
use InvalidArgumentException;

/**
 * Partições relacionadas de uma mesma coorte. Máscaras de bloco, sem
 * anunciar quais parcelas são pequenas: mais conservadoras que máscaras
 * independentes de distribuições que compartilham marginais.
 */
final class ProjecaoVersionadaAlfabetizacao
{
    private const LIMITE = SmallCellSuppression::LIMITE_PUBLICACAO;

    private const DOMINIOS = ['somente_escrita', 'somente_leitura', 'ambos', 'nenhum'];

    private const CONTAGENS = ['registradas', 'nao_registradas', 'sem_registro', 'indeterminadas', 'escrita_observada', 'leitura_observada'];

    private const PENDENCIAS = [
        'observacoes_concorrentes', 'escopo_da_observacao_nao_comprovado', 'data_fora_da_vigencia',
        'rubrica_nao_comprovada', 'alocacao_da_observacao_nao_comprovada',
    ];

    public function para(array $dados, array $legado): array
    {
        $fonte = $dados['versionadas'] ?? null;
        if (! is_array($fonte) || ($fonte['uso_interno'] ?? false) !== true
            || ($fonte['exige_projecao_de_divulgacao'] ?? false) !== true
            || ($fonte['projetada_para_divulgacao'] ?? false) === true
            || ($fonte['estado_data_observada'] ?? null) !== 'comprovada'
            || ! is_array($fonte['escolas'] ?? null) || ! is_array($fonte['rubricas'] ?? null)
            || array_keys($fonte['escolas']) !== array_keys($dados['escolas'])) {
            throw new InvalidArgumentException('Fonte versionada ou escopo de alfabetização inválido.');
        }
        $saida = [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'projetada_para_divulgacao' => true,
            'estado_data_observada' => 'comprovada', 'unidade' => 'pessoas_distintas',
            'rotulo' => 'Rubrica pedagógica interna provisória da rede municipal. Não equivale ao ICA nem ao Saeb.',
            'disponivel' => ($fonte['disponivel'] ?? false) === true && $legado['disponivel'],
            'rubricas' => [], 'escolas' => [], 'rede' => null,
        ];
        if (! $saida['disponivel']) {
            if ($fonte['escolas'] !== []) {
                throw new InvalidArgumentException('Fonte indisponível com escolas versionadas.');
            }

            return $saida;
        }

        $rubricas = $this->catalogo($fonte['rubricas']);
        $saida['rubricas'] = $rubricas;
        foreach (array_values($fonte['escolas']) as $i => $escola) {
            $saida['escolas'][] = $this->unidade($escola, $legado['escolas'][$i], $legado['periodos'], $rubricas);
        }
        $rede = $this->unidade($fonte['rede'] ?? [], $legado['rede'] ?? [], $legado['periodos'], $rubricas);
        foreach ([14, 15] as $etapa) {
            foreach ($legado['periodos'] as $termo => $periodo) {
                if (! $periodo['disponivel']) {
                    continue;
                }
                $linha = &$rede['etapas'][$etapa]['bimestres'][$termo];
                $escolas = array_map(fn (array $u): array => $u['etapas'][$etapa]['bimestres'][$termo], $saida['escolas']);
                $linha = $this->rede($linha, $escolas, $rubricas);
                unset($linha);
            }
        }
        $saida['rede'] = $rede;

        return $saida;
    }

    private function catalogo(array $bruto): array
    {
        $catalogo = [];
        foreach ($bruto as $numero => $rubrica) {
            if (! is_int($numero) || $numero < 1 || ! is_array($rubrica) || ($rubrica['versao'] ?? null) !== $numero) {
                throw new InvalidArgumentException('Número de versão inválido.');
            }
            $catalogo[$numero] = ['versao' => $numero];
            foreach (['escrita', 'leitura'] as $campo) {
                $niveis = $rubrica[$campo] ?? null;
                if (! is_array($niveis) || count($niveis) < 2 || ($niveis[0] ?? null) !== 'Não observado') {
                    throw new InvalidArgumentException('Catálogo de níveis inválido.');
                }
                foreach ($niveis as $codigo => $rotulo) {
                    if (! is_int($codigo) || $codigo < 0 || $codigo > 32767 || ! is_string($rotulo)
                        || mb_strlen($rotulo) < 3 || mb_strlen($rotulo) > 80 || preg_match('/[\x00-\x1f\x7f]/u', $rotulo) !== 0) {
                        throw new InvalidArgumentException('Nível da rubrica inválido.');
                    }
                    $catalogo[$numero][$campo][$codigo] = $rotulo;
                }
                ksort($catalogo[$numero][$campo]);
            }
        }
        ksort($catalogo);

        return $catalogo;
    }

    private function unidade(array $bruto, array $legado, array $periodos, array $rubricas): array
    {
        $saida = ['etapas' => []];
        foreach ([14, 15] as $etapa) {
            $saida['etapas'][$etapa] = ['bimestres' => []];
            foreach ($periodos as $termo => $periodo) {
                $base = $bruto['etapas'][$etapa] ?? [];
                $saida['etapas'][$etapa]['bimestres'][$termo] = $this->termo(
                    $base['bimestres'][$termo] ?? [], $base['elegiveis'] ?? null,
                    $legado['etapas'][$etapa]['bimestres'][$termo]['elegiveis'] ?? $this->oculta('base_nao_comprovada'),
                    $periodo, $rubricas,
                );
            }
        }

        return $saida;
    }

    private function termo(array $bruto, mixed $base, array $elegiveis, array $periodo, array $rubricas): array
    {
        $motivo = ! $periodo['disponivel'] ? $periodo['motivo'] : null;
        $r = $this->vazio($rubricas, $motivo);
        if ($motivo !== null) {
            return $r;
        }
        $n = $this->contagem($bruto['elegiveis'] ?? null);
        $a = $this->contagem($bruto['registradas'] ?? null);
        $m = $this->contagem($bruto['nao_registradas'] ?? null);
        $s = $this->contagem($bruto['sem_registro'] ?? null);
        $i = $this->contagem($bruto['indeterminadas'] ?? null);
        if (($bruto['disponivel'] ?? false) !== true || in_array(null, [$n, $a, $m, $s, $i], true)
            || $base !== $n || $a + $m !== $n || $s + $i !== $m
            || ! is_array($bruto['rubricas'] ?? null)
            || array_diff_key($bruto['rubricas'], $rubricas) !== [] || array_diff_key($rubricas, $bruto['rubricas']) !== []) {
            return $this->vazio($rubricas, 'base_nao_comprovada');
        }
        // O denominador já aparece no legado e em outros bimestres. Não
        // pode servir de desculpa para revelar as parcelas que o completam.
        $r['elegiveis'] = $elegiveis['valor'] === $n && $n >= self::LIMITE
            ? $this->visivel($n) : $this->oculta($n < self::LIMITE ? 'grupo_pequeno' : 'supressao_complementar');
        if ($r['elegiveis']['valor'] === null || ! $this->todosGrandes([$a, $m])) {
            return $r;
        }
        $contagens = [];
        foreach ($rubricas as $versao => $rubrica) {
            $contagens[$versao] = $this->contagem($bruto['rubricas'][$versao]['registradas'] ?? null);
        }
        if (in_array(null, $contagens, true) || array_sum($contagens) !== $a) {
            return $this->vazio($rubricas, 'base_nao_comprovada');
        }
        $r['registradas'] = $this->visivel($a);
        $r['nao_registradas'] = $this->visivel($m);
        if ($this->todosGrandes([$s, $i])) {
            $r['sem_registro'] = $this->visivel($s);
            $r['indeterminadas'] = $this->visivel($i);
        }
        // Não indicar qual versão tem 0..4: se qualquer parcela for
        // pequena, todas as versões e seus descendentes ficam protegidos.
        // Com o total A visível e >=5, nenhuma parcela pequena fica fixada
        // por subtração (há pelo menos duas versões nessa situação).
        if (! $this->todosGrandes($contagens)) {
            return $r;
        }
        foreach ($rubricas as $versao => $rubrica) {
            $r['rubricas'][$versao] = $this->rubrica($bruto['rubricas'][$versao], $rubrica, $contagens[$versao]);
        }
        // As quatro parcelas conjuntas de cobertura são sobrepostas às
        // marginais escrita/leitura. Só mostrar o bloco comum se TODAS as
        // versões liberaram esse bloco e as somas reconciliam.
        $dominios = $this->particao($bruto['dominios'] ?? null, self::DOMINIOS, $a);
        if ($dominios !== null) {
            foreach ($dominios as $chave => $valor) {
                $parcelas = array_map(fn (array $v): array => $v['dominios'][$chave], $r['rubricas']);
                if (! $this->reconciliam($valor, $parcelas)) {
                    return $r;
                }
            }
            $this->dominios($r, $dominios, $n);
        }

        return $r;
    }

    private function rubrica(array $bruto, array $rubrica, int $n): array
    {
        $r = $this->rubricaVazia($rubrica, $this->oculta());
        $r['registradas'] = $this->visivel($n);
        $dominios = $this->particao($bruto['dominios'] ?? null, self::DOMINIOS, $n);
        if ($dominios === null || ! $this->todosGrandes($dominios)) {
            // Ocultar conjuntamente a partição e as duas marginais:
            // uma escrita/leitura ou um percentual poderia fixar a outra.
            return $r;
        }
        $escrita = $this->particao($bruto['escrita'] ?? null, array_keys($rubrica['escrita']), $n);
        $leitura = $this->particao($bruto['leitura'] ?? null, array_keys($rubrica['leitura']), $n);
        if ($escrita === null || $leitura === null
            || $escrita[0] !== $dominios['somente_leitura'] + $dominios['nenhum']
            || $leitura[0] !== $dominios['somente_escrita'] + $dominios['nenhum']) {
            return $r;
        }
        $this->dominios($r, $dominios, $n);
        foreach (['escrita' => $escrita, 'leitura' => $leitura] as $campo => $distribuicao) {
            // Zero categórico é o complemento da cobertura já publicada,
            // e aqui é comprovadamente >=5. Os níveis positivos formam
            // outra partição; esconder TODOS se qualquer um for pequeno.
            $r[$campo][0] = $this->visivel($distribuicao[0]);
            unset($distribuicao[0]);
            if ($this->todosGrandes($distribuicao)) {
                foreach ($distribuicao as $codigo => $valor) {
                    $r[$campo][$codigo] = $this->visivel($valor);
                }
            }
        }

        return $r;
    }

    private function dominios(array &$r, array $dominios, int $denominador): void
    {
        $r['dominios'] = array_map(fn (int $n): array => $this->visivel($n), $dominios);
        $r['escrita_observada'] = $this->visivel($dominios['somente_escrita'] + $dominios['ambos']);
        $r['leitura_observada'] = $this->visivel($dominios['somente_leitura'] + $dominios['ambos']);
        $this->percentuais($r, $this->visivel($denominador));
    }

    private function rede(array $r, array $escolas, array $rubricas): array
    {
        // Somente somas de parcelas já liberadas em TODAS as escolas.
        // Não usar a máscara primária da rede se uma parcela escolar está
        // protegida. Operar por blocos evita caminhos alternativos de dedução.
        $vazia = $this->vazio($rubricas, $r['motivo']);
        if ($r['motivo'] !== null || $escolas === [] || ! $this->reconciliam($r['elegiveis']['valor'], array_column($escolas, 'elegiveis'))) {
            return $vazia;
        }
        $vazia['elegiveis'] = $r['elegiveis'];
        if (! $this->blocoRede($r, $escolas, ['registradas', 'nao_registradas'])) {
            return $vazia;
        }
        foreach (['registradas', 'nao_registradas'] as $campo) {
            $vazia[$campo] = $r[$campo];
        }
        if ($this->blocoRede($r, $escolas, ['sem_registro', 'indeterminadas'])) {
            foreach (['sem_registro', 'indeterminadas'] as $campo) {
                $vazia[$campo] = $r[$campo];
            }
        }
        foreach ($rubricas as $numero => $rubrica) {
            if (! $this->reconciliam($r['rubricas'][$numero]['registradas']['valor'],
                array_map(fn (array $u): array => $u['rubricas'][$numero]['registradas'], $escolas))) {
                return $vazia;
            }
        }
        foreach ($rubricas as $numero => $rubrica) {
            $grupo = $r['rubricas'][$numero];
            $parcelas = array_map(fn (array $u): array => $u['rubricas'][$numero], $escolas);
            $destino = &$vazia['rubricas'][$numero];
            $destino['registradas'] = $grupo['registradas'];
            if ($this->blocoRede($grupo['dominios'], array_column($parcelas, 'dominios'), self::DOMINIOS)) {
                $this->dominios($destino, array_map(fn (array $c): int => $c['valor'], $grupo['dominios']), $grupo['registradas']['valor']);
                foreach (['escrita', 'leitura'] as $campo) {
                    $destino[$campo][0] = $grupo[$campo][0];
                    $positivos = array_values(array_diff(array_keys($rubrica[$campo]), [0]));
                    if ($this->blocoRede($grupo[$campo], array_column($parcelas, $campo), $positivos)) {
                        foreach ($positivos as $codigo) {
                            $destino[$campo][$codigo] = $grupo[$campo][$codigo];
                        }
                    }
                }
            }
            unset($destino);
        }
        // Se alguma versão não tem marginais liberadas na rede, o total
        // comum poderia revelar a versão oculta por diferença.
        foreach ($vazia['rubricas'] as $versao) {
            if ($versao['escrita_observada']['valor'] === null || $versao['leitura_observada']['valor'] === null) {
                return $vazia;
            }
        }
        if ($this->blocoRede($r['dominios'], array_column($escolas, 'dominios'), self::DOMINIOS)) {
            $this->dominios($vazia, array_map(fn (array $c): int => $c['valor'], $r['dominios']), $r['elegiveis']['valor']);
        }

        return $vazia;
    }

    private function blocoRede(array $r, array $escolas, array $campos): bool
    {
        foreach ($campos as $campo) {
            if (! $this->reconciliam($r[$campo]['valor'], array_column($escolas, $campo))) {
                return false;
            }
        }

        return true;
    }

    private function reconciliam(?int $valor, array $parcelas): bool
    {
        $valores = array_column($parcelas, 'valor');

        return $valor !== null && $valor >= self::LIMITE && count($valores) === count($parcelas)
            && $this->todosGrandes($valores) && $valor === array_sum($valores);
    }

    private function percentual(array $numerador, array $denominador): array
    {
        $n = $numerador['valor'];
        $d = $denominador['valor'];

        return $n !== null && $d !== null && $d >= self::LIMITE && $n <= $d
            ? $this->visivel(round(100 * $n / $d, 1)) : $this->oculta();
    }

    private function percentuais(array &$r, array $denominador): void
    {
        $r['cobertura_escrita_pct'] = $this->percentual($r['escrita_observada'], $denominador);
        $r['cobertura_leitura_pct'] = $this->percentual($r['leitura_observada'], $denominador);
    }

    private function vazio(array $rubricas, ?string $motivo): array
    {
        $celula = $this->oculta($motivo ?? 'supressao_complementar');
        $r = ['disponivel' => $motivo === null, 'motivo' => $motivo, 'elegiveis' => $celula,
            ...array_fill_keys(self::CONTAGENS, $celula), 'dominios' => array_fill_keys(self::DOMINIOS, $celula),
            'cobertura_escrita_pct' => $celula, 'cobertura_leitura_pct' => $celula,
            // Motivos podem se sobrepor. Sem prova conjunta, não divulgar
            // contagens nem presença/ausência de uma pendência individual.
            'pendencias' => array_fill_keys(self::PENDENCIAS, $celula), 'rubricas' => [],
        ];
        foreach ($rubricas as $numero => $rubrica) {
            $r['rubricas'][$numero] = $this->rubricaVazia($rubrica, $celula);
        }

        return $r;
    }

    private function rubricaVazia(array $rubrica, array $celula): array
    {
        return ['registradas' => $celula, 'dominios' => array_fill_keys(self::DOMINIOS, $celula),
            'escrita_observada' => $celula, 'leitura_observada' => $celula,
            'cobertura_escrita_pct' => $celula, 'cobertura_leitura_pct' => $celula,
            'escrita' => array_fill_keys(array_keys($rubrica['escrita']), $celula),
            'leitura' => array_fill_keys(array_keys($rubrica['leitura']), $celula),
        ];
    }

    private function contagem(mixed $n): ?int
    {
        return is_int($n) && $n >= 0 ? $n : null;
    }

    private function particao(mixed $bruto, array $chaves, int $total): ?array
    {
        if (! is_array($bruto)) {
            return null;
        }
        $valores = [];
        foreach ($chaves as $chave) {
            $valores[$chave] = $this->contagem($bruto[$chave] ?? null);
        }

        return ! in_array(null, $valores, true) && array_sum($valores) === $total ? $valores : null;
    }

    private function todosGrandes(array $valores): bool
    {
        return $valores !== [] && array_filter($valores, fn ($n): bool => ! is_int($n) || $n < self::LIMITE) === [];
    }

    private function visivel(int|float $n): array
    {
        return ['valor' => $n, 'motivo' => null];
    }

    private function oculta(string $motivo = 'supressao_complementar'): array
    {
        return ['valor' => null, 'motivo' => $motivo];
    }
}
