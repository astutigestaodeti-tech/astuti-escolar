<?php

namespace Tests\Feature\Fundeb;

use App\Equity\ProtecaoDeDivulgacao;
use App\Fundeb\FontesOficiais;
use App\Fundeb\MatriculasPonderadas;
use Tests\TestCase;

final class ProtecaoFundebSegmentosTest extends TestCase
{
    private const A = '11111111-1111-4111-8111-111111111111';

    private const B = '22222222-2222-4222-8222-222222222222';

    private function escola(array $bases, int $aee = 0, ?string $territorio = null, array $pendencias = []): array
    {
        $segmentos = [];
        foreach ($bases as $id => $n) {
            $segmentos[$id] = ['tipo' => 'base', 'matriculas' => $n, 'alunos_distintos' => $n];
        }
        $base = array_sum($bases);
        if ($aee > 0) {
            $segmentos['aee'] = ['tipo' => 'adicional', 'matriculas' => $aee, 'alunos_distintos' => $aee];
        }
        if ($territorio !== null) {
            $segmentos[$territorio] = ['tipo' => 'multiplicador', 'matriculas' => $base, 'alunos_distintos' => $base];
        }

        return [
            'candidatos' => $base + $aee + array_sum($pendencias),
            'matriculas' => $base + $aee,
            'matriculas_base' => $base, 'matriculas_adicionais' => $aee,
            'pendentes' => array_sum($pendencias), 'pendencias' => $pendencias,
            'alunos_distintos' => $base, 'segmentos' => $segmentos,
        ];
    }

    private function universo(array $escolas): array
    {
        $rede = $this->escola([]);
        foreach ($escolas as $escola) {
            foreach (['candidatos', 'matriculas', 'matriculas_base', 'matriculas_adicionais', 'pendentes', 'alunos_distintos'] as $campo) {
                $rede[$campo] += $escola[$campo];
            }
            foreach ($escola['pendencias'] as $id => $n) {
                $rede['pendencias'][$id] = ($rede['pendencias'][$id] ?? 0) + $n;
            }
            foreach ($escola['segmentos'] as $id => $segmento) {
                $rede['segmentos'][$id] ??= ['tipo' => $segmento['tipo'], 'matriculas' => 0, 'alunos_distintos' => 0];
                $rede['segmentos'][$id]['matriculas'] += $segmento['matriculas'];
                $rede['segmentos'][$id]['alunos_distintos'] += $segmento['alunos_distintos'];
            }
        }

        return [
            'ano_letivo' => 2026, 'exercicio_fontes' => 2026, 'revisao_fontes' => 1,
            'referencia' => '2026-05-27', 'atributos_na_emissao' => '2026-06-10',
            'disponivel' => true, 'uso_interno' => true, 'exige_projecao_de_divulgacao' => true,
            'escolas' => $escolas, 'rede' => $rede,
        ];
    }

    private function projetar(array $escolas): array
    {
        $universo = $this->universo($escolas);
        $ponderadas = app(MatriculasPonderadas::class)->para($universo);

        return app(ProtecaoDeDivulgacao::class)->paraFundeb($ponderadas, $universo);
    }

    private function segmentos(array $unidade): array
    {
        return array_column($unidade['segmentos'], null, 'segmento');
    }

    private function protegida(array $celula, string $motivo = 'supressao_complementar'): void
    {
        self::assertSame(['valor' => null, 'motivo' => $motivo], $celula);
    }

    private function liberada(int|string $valor, array $celula): void
    {
        self::assertSame(['valor' => $valor, 'motivo' => null], $celula);
    }

    private function linhaProtegida(array $linha, string $motivo): void
    {
        foreach (['matriculas', 'vaaf', 'vaat'] as $campo) {
            $this->protegida($linha[$campo], $motivo);
        }
    }

    public function test_segmento_pequeno_e_testemunha_com_fatores_iguais_preservam_outros_segmentos_e_total(): void
    {
        $r = $this->projetar([self::A => $this->escola([
            'creche_integral_publica' => 10, 'eja' => 2, 'fundamental_parcial_anos_iniciais' => 6,
        ], territorio: 'educacao_campo')]);
        $p = $r['escolas'][0];
        $l = $this->segmentos($p);
        $this->linhaProtegida($l['eja'], 'grupo_pequeno');
        $this->linhaProtegida($l['fundamental_parcial_anos_iniciais'], 'supressao_complementar');
        $this->liberada(10, $l['creche_integral_publica']['matriculas']);
        $this->liberada('17.825000', $l['creche_integral_publica']['vaaf']);
        $this->liberada('21.850000', $l['creche_integral_publica']['vaat']);
        $this->liberada('27.025000', $p['vaaf']);
        $this->liberada('31.050000', $p['vaat']);
        // Dois cenários inteiros positivos com as mesmas três somas e
        // faixas: 2+6 e 3+5, mesmo par de fatores com multiplicador 1,15.
        self::assertSame((2 + 6) * 1150000, (3 + 5) * 1150000);
        $this->liberada('27.025000', $r['rede']['vaaf']);
        $this->liberada('31.050000', $r['rede']['vaat']);
        $this->protegida($this->segmentos($r['rede'])['eja']['matriculas']);
        $this->protegida($this->segmentos($r['rede'])['fundamental_parcial_anos_iniciais']['vaaf']);
        self::assertSame(array_keys($l), array_column($p['segmentos'], 'segmento'));
    }

    public function test_fatores_diferentes_nao_publicam_equacoes_que_resolvem_as_duas_parcelas(): void
    {
        $r = $this->projetar([self::A => $this->escola([
            'creche_integral_publica' => 10, 'fundamental_parcial_anos_iniciais' => 6, 'fundamental_parcial_anos_finais' => 2,
        ])]);
        $p = $r['escolas'][0];
        $l = $this->segmentos($p);
        $this->linhaProtegida($l['fundamental_parcial_anos_finais'], 'grupo_pequeno');
        $this->linhaProtegida($l['fundamental_parcial_anos_iniciais'], 'supressao_complementar');
        $this->liberada(10, $l['creche_integral_publica']['matriculas']);
        $this->protegida($p['vaaf']);
        $this->protegida($p['vaat']);
        $this->protegida($r['rede']['vaaf']);
        $this->protegida($r['rede']['vaat']);
    }

    public function test_testemunha_nao_pode_depender_de_segmento_que_desapareceria_com_zero(): void
    {
        $r = $this->projetar([self::A => $this->escola([
            'creche_integral_publica' => 10, 'eja' => 1, 'fundamental_parcial_anos_iniciais' => 5,
        ])]);
        $p = $r['escolas'][0];
        $l = $this->segmentos($p);
        $this->linhaProtegida($l['eja'], 'grupo_pequeno');
        $this->linhaProtegida($l['fundamental_parcial_anos_iniciais'], 'supressao_complementar');
        $this->liberada(10, $l['creche_integral_publica']['matriculas']);
        // Mesmo com fatores iguais, 1+5 só admitiria 0+6, mas zero
        // não teria uma linha de segmento no produtor.
        $this->protegida($p['vaaf']);
        $this->protegida($p['vaat']);
    }

    public function test_segmentos_sensiveis_protegidos_em_conjunto_com_os_demais_independentes(): void
    {
        foreach ([
            [['educacao_especial' => 6, 'fundamental_parcial_anos_iniciais' => 12], 2, 'aee', 'educacao_especial'],
            [['educacao_especial' => 2, 'fundamental_parcial_anos_iniciais' => 12], 6, 'educacao_especial', 'aee'],
        ] as [$bases, $aee, $pequeno, $par]) {
            $r = $this->projetar([self::A => $this->escola($bases, $aee)]);
            $p = $r['escolas'][0];
            $l = $this->segmentos($p);
            $this->linhaProtegida($l[$pequeno], 'grupo_pequeno');
            $this->linhaProtegida($l[$par], 'supressao_complementar');
            $this->liberada(12, $l['fundamental_parcial_anos_iniciais']['matriculas']);
            $this->protegida($p['vaaf']);
            $this->protegida($p['vaat']);
            $this->linhaProtegida($this->segmentos($r['rede'])[$pequeno], 'supressao_complementar');
            $this->linhaProtegida($this->segmentos($r['rede'])[$par], 'supressao_complementar');
        }
    }

    public function test_total_escolar_pequeno_e_rede_nao_reconstituem_parcelas(): void
    {
        $r = $this->projetar([
            self::A => $this->escola(['fundamental_parcial_anos_iniciais' => 4], 4, pendencias: ['sem_jornada' => 1]),
            self::B => $this->escola(['fundamental_parcial_anos_iniciais' => 10, 'creche_integral_publica' => 6],
                5, pendencias: ['sem_jornada' => 5]),
        ]);
        $pequena = $r['escolas'][0];
        $grande = $r['escolas'][1];
        $this->protegida($pequena['vaaf']);
        $this->protegida($pequena['vaat']);
        foreach ($pequena['segmentos'] as $linha) {
            $this->linhaProtegida($linha, 'grupo_pequeno');
        }
        $this->liberada(10, $this->segmentos($grande)['fundamental_parcial_anos_iniciais']['matriculas']);
        $this->liberada('26.300000', $grande['vaaf']);
        $this->protegida($r['rede']['vaaf']);
        $this->protegida($r['rede']['vaat']);
        $l = $this->segmentos($r['rede']);
        $this->linhaProtegida($l['fundamental_parcial_anos_iniciais'], 'supressao_complementar');
        $this->linhaProtegida($l['aee'], 'supressao_complementar');
        $this->liberada(6, $l['creche_integral_publica']['matriculas']);
        $this->protegida($r['rede']['pendencias']['sem_jornada']);
        self::assertTrue(array_is_list($r['escolas']));
        self::assertTrue($r['projetada_para_divulgacao']);
        self::assertStringNotContainsString(self::A, json_encode($r, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(self::B, json_encode($r, JSON_THROW_ON_ERROR));
    }

    public function test_limiar_de_alunos_distintos_e_nao_apenas_matriculas(): void
    {
        $u = $this->escola(['fundamental_parcial_anos_iniciais' => 8, 'creche_integral_publica' => 6,
            'fundamental_parcial_anos_finais' => 12]);
        $u['segmentos']['creche_integral_publica']['alunos_distintos'] = 4;
        $r = $this->projetar([self::A => $u]);
        $l = $this->segmentos($r['escolas'][0]);
        $this->linhaProtegida($l['creche_integral_publica'], 'grupo_pequeno');
        $this->linhaProtegida($l['fundamental_parcial_anos_iniciais'], 'supressao_complementar');
        $this->liberada(12, $l['fundamental_parcial_anos_finais']['matriculas']);
        $this->protegida($r['escolas'][0]['vaaf']);
    }

    public function test_ausencia_de_ponderacao_e_soma_rede_inconsistente(): void
    {
        $universo = $this->universo([self::A => $this->escola(['fundamental_parcial_anos_iniciais' => 6])]);
        $ponderadas = app(MatriculasPonderadas::class)->para($universo);
        $ponderadas['rede']['vaaf'] = '6.000001';
        $r = app(ProtecaoDeDivulgacao::class)->paraFundeb($ponderadas, $universo);
        $this->liberada('6.000000', $r['escolas'][0]['vaaf']);
        $this->protegida($r['rede']['vaaf']);
        $this->liberada('6.000000', $r['rede']['vaat']);

        $universo['disponivel'] = false;
        $ponderadas = app(MatriculasPonderadas::class)->para($universo);
        $r = app(ProtecaoDeDivulgacao::class)->paraFundeb($ponderadas, $universo);
        foreach ([$r['rede'], $r['escolas'][0]] as $p) {
            $this->protegida($p['vaaf'], 'indisponivel');
            $this->protegida($p['vaat'], 'indisponivel');
            self::assertSame([], $p['segmentos']);
        }
    }
}
