<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\LeituraProtegidaAlfabetizacao;
use App\Equity\ProtecaoDeDivulgacao;
use App\Models\Tenant\LiteracyAssessment;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class LeituraProtegidaAlfabetizacaoVersionadaTest extends TestCase
{
    private const A = '11111111-1111-4111-8111-111111111111';

    private const B = '22222222-2222-4222-8222-222222222222';

    private const DOMINIOS = ['somente_escrita', 'somente_leitura', 'ambos', 'nenhum'];

    private function catalogo(): array
    {
        $r = [];
        foreach ([1, 2] as $versao) {
            $r[$versao] = ['versao' => $versao, 'escrita' => [0 => 'Não observado', 1 => 'Escrita '.$versao.' A', 2 => 'Escrita '.$versao.' B'],
                'leitura' => [0 => 'Não observado', 1 => 'Leitura '.$versao.' A', 2 => 'Leitura '.$versao.' B']];
        }

        return $r;
    }

    private function grupo(array $dominios, array $escrita, array $leitura): array
    {
        return ['registradas' => array_sum($dominios), 'dominios' => array_combine(self::DOMINIOS, $dominios),
            'escrita' => $escrita, 'leitura' => $leitura, 'cobertura_escrita_pct' => 999, 'cobertura_leitura_pct' => 999];
    }

    private function regular(int $fator): array
    {
        return $this->grupo(array_fill(0, 4, 5 * $fator), [10 * $fator, 5 * $fator, 5 * $fator], [10 * $fator, 5 * $fator, 5 * $fator]);
    }

    private function termo(array $rubricas, int $sem, int $indeterminadas): array
    {
        $registradas = array_sum(array_column($rubricas, 'registradas'));
        $dominios = array_fill_keys(self::DOMINIOS, 0);
        foreach ($rubricas as $rubrica) {
            foreach ($dominios as $chave => $n) {
                $dominios[$chave] += $rubrica['dominios'][$chave];
            }
        }

        return [
            'disponivel' => true, 'elegiveis' => $registradas + $sem + $indeterminadas,
            'registradas' => $registradas, 'sem_registro' => $sem, 'indeterminadas' => $indeterminadas,
            'nao_registradas' => $sem + $indeterminadas, 'dominios' => $dominios, 'rubricas' => $rubricas,
            'pendencias' => ['observacoes_concorrentes' => 1, 'chave-sigilosa' => 999],
            'escrita_observada' => 999, 'leitura_observada' => 999, 'cobertura_escrita_pct' => 999, 'cobertura_leitura_pct' => 999,
            'student_id' => 'pessoa-ficticia-sigilosa',
        ];
    }

    private function unidade(array $b, bool $legado): array
    {
        $r = ['etapas' => []];
        foreach ([14, 15] as $etapa) {
            $n = $etapa === 14 ? $b['elegiveis'] : 0;
            $r['etapas'][$etapa] = ['elegiveis' => $n, 'bimestres' => []];
            foreach (range(1, 4) as $termo) {
                $v = $legado ? [
                    'disponivel' => true, 'elegiveis' => $n, 'avaliadas' => 0, 'nao_avaliadas' => $n,
                    'sem_registro' => $n, 'indeterminadas' => 0,
                    'escrita' => array_fill_keys(array_keys(LiteracyAssessment::WRITING), null),
                    'leitura' => array_fill_keys(array_keys(LiteracyAssessment::READING), null), 'pendencias' => [],
                ] : ($etapa === 14 && $termo === 1 ? $b : $this->termo([1 => $this->regular(0), 2 => $this->regular(0)], $n, 0));
                if ($termo === 4) {
                    $v['disponivel'] = false;
                    $v['elegiveis'] = null;
                }
                $r['etapas'][$etapa]['bimestres'][$termo] = $v;
            }
        }

        return $r;
    }

    private function fonte(array $escolas, array $rede): array
    {
        $periodos = [];
        foreach (range(1, 4) as $termo) {
            $periodos[$termo] = ['disponivel' => $termo !== 4, 'motivo' => $termo === 4 ? 'bimestre_ainda_nao_iniciado' : null,
                'inicio' => '2027-02-01', 'fim' => '2027-12-20'];
        }

        return [
            'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'estado_data_observada' => 'desconhecido',
            'disponivel' => true, 'ano_letivo' => 2027, 'corte' => '2027-08-10', 'atributos_na_emissao' => '2027-08-10',
            'referencia_ano' => 'vigente', 'periodos' => $periodos,
            'escolas' => array_map(fn (array $b): array => $this->unidade($b, true), $escolas),
            'rede' => $this->unidade($rede, true),
            'versionadas' => [
                'uso_interno' => true, 'exige_projecao_de_divulgacao' => true, 'estado_data_observada' => 'comprovada',
                'disponivel' => true, 'rubricas' => $this->catalogo(),
                'escolas' => array_map(fn (array $b): array => $this->unidade($b, false), $escolas),
                'rede' => $this->unidade($rede, false),
            ],
        ];
    }

    private function projetar(array $fonte): array
    {
        return (new LeituraProtegidaAlfabetizacao(new ProtecaoDeDivulgacao))->para($fonte);
    }

    private function bimestre(array $u): array
    {
        return $u['etapas'][14]['bimestres'][1];
    }

    private function oculto(array $celula): void
    {
        self::assertSame(['valor' => null, 'motivo' => 'supressao_complementar'], $celula);
    }

    public function test_particoes_reconciliadas_divulgam_versoes_separadas_sem_mudar_legado(): void
    {
        $a = $this->termo([1 => $this->regular(1), 2 => $this->regular(2)], 10, 5);
        $b = $this->termo([1 => $this->regular(2), 2 => $this->regular(1)], 5, 10);
        $rede = $this->termo([1 => $this->regular(3), 2 => $this->regular(3)], 15, 15);
        $fonte = $this->fonte([self::B => $b, self::A => $a], $rede);
        $r = $this->projetar($fonte);
        $v = $r['versionadas'];
        unset($r['versionadas'], $fonte['versionadas']);
        self::assertSame($this->projetar($fonte), $r);
        self::assertSame([0, 1], array_keys($v['escolas']));
        $escola = $this->bimestre($v['escolas'][1]);
        self::assertSame(75, $escola['elegiveis']['valor']);
        self::assertSame(60, $escola['registradas']['valor']);
        self::assertSame(20, $escola['rubricas'][1]['registradas']['valor']);
        self::assertSame(40, $escola['rubricas'][2]['registradas']['valor']);
        self::assertSame(10, $escola['rubricas'][1]['escrita'][0]['valor']);
        self::assertSame(5, $escola['rubricas'][1]['escrita'][1]['valor']);
        self::assertSame(10, $escola['rubricas'][2]['escrita'][1]['valor']);
        self::assertSame(50.0, $escola['rubricas'][1]['cobertura_escrita_pct']['valor']);
        self::assertSame(40.0, $escola['cobertura_escrita_pct']['valor']);
        $total = $this->bimestre($v['rede']);
        self::assertSame(150, $total['elegiveis']['valor']);
        self::assertSame(60, $total['rubricas'][1]['registradas']['valor']);
        self::assertSame(15, $total['rubricas'][1]['escrita'][2]['valor']);
        self::assertSame(40.0, $total['cobertura_leitura_pct']['valor']);
        self::assertArrayNotHasKey('escrita', $total);
        self::assertArrayNotHasKey('escrita_alfabetica_pct', $total);
        $this->oculto($escola['pendencias']['observacoes_concorrentes']);
        self::assertSame('bimestre_ainda_nao_iniciado', $v['rede']['etapas'][14]['bimestres'][4]['rubricas'][1]['escrita'][0]['motivo']);
        $json = json_encode($v, JSON_THROW_ON_ERROR);
        foreach ([self::A, self::B, 'student_id', 'pessoa-ficticia-sigilosa', 'chave-sigilosa', '999'] as $proibido) {
            self::assertStringNotContainsString($proibido, $json);
        }
    }

    public function test_versao_pequena_ou_sem_uso_oculta_todas_as_versoes_e_derivadas(): void
    {
        foreach ([0, 4] as $pequeno) {
            $u = $this->termo([1 => $this->regular(2), 2 => $this->grupo([$pequeno, 0, 0, 0], [0, $pequeno, 0], [$pequeno, 0, 0])], 10, 5);
            $v = $this->projetar($this->fonte([self::A => $u], $u))['versionadas'];
            foreach ([$v['escolas'][0], $v['rede']] as $unidade) {
                $b = $this->bimestre($unidade);
                self::assertSame(40 + $pequeno, $b['registradas']['valor']);
                foreach ([1, 2] as $numero) {
                    $this->oculto($b['rubricas'][$numero]['registradas']);
                    $this->oculto($b['rubricas'][$numero]['escrita'][1]);
                    $this->oculto($b['rubricas'][$numero]['cobertura_leitura_pct']);
                }
                $this->oculto($b['dominios']['ambos']);
                $this->oculto($b['escrita_observada']);
                $this->oculto($b['cobertura_leitura_pct']);
            }
        }
    }

    public function test_marginais_sobrepostas_e_niveis_positivos_protegidos_em_bloco(): void
    {
        // Versão 1: 1 só escrita; as marginais e a partição conjunta
        // seriam suficientes para descobrir essa parcela. Nada derivado sai.
        $v1 = $this->grupo([1, 5, 10, 5], [10, 5, 6], [6, 5, 10]);
        // Versão 2: domínio seguro, mas um nível positivo pequeno.
        $v2 = $this->grupo([5, 5, 5, 5], [10, 1, 9], [10, 5, 5]);
        $u = $this->termo([1 => $v1, 2 => $v2], 10, 0);
        $r = $this->projetar($this->fonte([self::A => $u], $u))['versionadas'];
        foreach ([$r['escolas'][0], $r['rede']] as $unidade) {
            $b = $this->bimestre($unidade);
            self::assertSame(21, $b['rubricas'][1]['registradas']['valor']);
            self::assertSame(20, $b['rubricas'][2]['registradas']['valor']);
            foreach (['somente_escrita', 'somente_leitura', 'ambos', 'nenhum'] as $chave) {
                $this->oculto($b['rubricas'][1]['dominios'][$chave]);
                $this->oculto($b['dominios'][$chave]);
            }
            $this->oculto($b['rubricas'][1]['escrita'][0]);
            $this->oculto($b['rubricas'][1]['leitura'][0]);
            $this->oculto($b['rubricas'][1]['cobertura_escrita_pct']);
            $this->oculto($b['cobertura_escrita_pct']);
            $this->oculto($b['sem_registro']);
            $this->oculto($b['indeterminadas']);
            self::assertSame(10, $b['rubricas'][2]['escrita'][0]['valor']);
            $this->oculto($b['rubricas'][2]['escrita'][1]);
            $this->oculto($b['rubricas'][2]['escrita'][2]);
            self::assertSame(5, $b['rubricas'][2]['leitura'][1]['valor']);
        }
    }

    public function test_rede_nao_permite_deducao_de_escola_ou_versao_suprimida(): void
    {
        $a = $this->termo([1 => $this->regular(1), 2 => $this->regular(1)], 10, 5);
        $b = $this->termo([1 => $this->grupo([1, 0, 0, 0], [0, 1, 0], [1, 0, 0]), 2 => $this->regular(0)], 2, 0);
        $rede = $this->termo([1 => $this->grupo([6, 5, 5, 5], [10, 6, 5], [11, 5, 5]), 2 => $this->regular(1)], 12, 5);
        $v = $this->projetar($this->fonte([self::A => $a, self::B => $b], $rede))['versionadas'];
        self::assertSame(20, $this->bimestre($v['escolas'][0])['rubricas'][1]['registradas']['valor']);
        self::assertSame('grupo_pequeno', $this->bimestre($v['escolas'][1])['elegiveis']['motivo']);
        $total = $this->bimestre($v['rede']);
        $this->oculto($total['elegiveis']);
        $this->oculto($total['registradas']);
        $this->oculto($total['rubricas'][1]['registradas']);
        $this->oculto($total['rubricas'][2]['leitura'][2]);
        $this->oculto($total['cobertura_leitura_pct']);

        // Mesmo com ambas as coortes liberadas, uma versão pequena na
        // segunda escola não pode aparecer pela diferença rede - escola.
        $b = $this->termo([1 => $this->regular(1), 2 => $this->grupo([1, 0, 0, 0], [0, 1, 0], [1, 0, 0])], 10, 5);
        $rede = $this->termo([1 => $this->regular(2), 2 => $this->grupo([6, 5, 5, 5], [10, 6, 5], [11, 5, 5])], 20, 10);
        $v = $this->projetar($this->fonte([self::A => $a, self::B => $b], $rede))['versionadas'];
        $total = $this->bimestre($v['rede']);
        self::assertSame(61, $total['registradas']['valor']);
        $this->oculto($total['rubricas'][1]['registradas']);
        $this->oculto($total['rubricas'][2]['registradas']);
        $this->oculto($total['dominios']['nenhum']);
    }

    public function test_base_inconsistente_falha_fechada_e_escopo_divergente_e_recusado(): void
    {
        $u = $this->termo([1 => $this->regular(1), 2 => $this->regular(1)], 10, 5);
        $fonte = $this->fonte([self::A => $u], $u);
        $fonte['versionadas']['escolas'][self::A]['etapas'][14]['bimestres'][1]['registradas'] = 41;
        $b = $this->bimestre($this->projetar($fonte)['versionadas']['escolas'][0]);
        self::assertSame('base_nao_comprovada', $b['registradas']['motivo']);
        self::assertNull($b['rubricas'][1]['registradas']['valor']);
        $fonte['versionadas']['escolas'][self::B] = $fonte['versionadas']['escolas'][self::A];
        $this->expectException(InvalidArgumentException::class);
        $this->projetar($fonte);
    }
}
