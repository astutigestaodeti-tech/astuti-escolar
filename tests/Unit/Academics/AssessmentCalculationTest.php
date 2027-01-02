<?php

namespace Tests\Unit\Academics;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Models\Tenant\StudentEnrollment;
use Tests\TestCase;

class AssessmentCalculationTest extends TestCase
{
    public function test_compatibilidade_gabarito_e_ausencia_distinta_de_zero(): void
    {
        $service = new AssessmentCalculation;
        $policy = AssessmentCalculation::compatible('early');
        foreach ([[1 => 0, 2 => 8, 3 => null, 4 => null], [1 => 6.0, 2 => 6.1], [1 => 10.0], [1 => null]] as $marks) {
            $values = array_filter($marks, fn ($value): bool => $value !== null);
            $before = $values === [] ? null : round(array_sum($values) / count($values), 1);
            $this->assertSame($before, $service->mean($marks, $policy, false));
            $this->assertSame($before, $service->mean($marks, $policy, true));
        }
        $this->assertSame(4.0, $service->mean([1 => 0, 2 => 8, 3 => null], $policy, false));
    }

    public function test_arredondamento_so_na_media_final_e_pesos_dos_periodos_lancados(): void
    {
        $service = new AssessmentCalculation;
        $policy = [...AssessmentCalculation::compatible('early'), 'compatible' => false, 'rounding' => 'tenth'];
        $this->assertSame(6.05, $service->mean([1 => 6.04, 2 => 6.06], $policy, false));
        $this->assertSame(6.1, $service->mean([1 => 6.04, 2 => 6.06], $policy, true));
        $this->assertSame(6.0, $service->mean([1 => 6.04, 2 => 6.04], $policy, true));
        $policy = [...$policy, 'rounding' => 'half'];
        $this->assertSame(6.5, $service->mean([1 => 6.25], $policy, true));
        $this->assertSame(6.0, $service->mean([1 => 6.24], $policy, true));
        $policy = [...$policy, 'rounding' => 'none', 'formula' => 'weighted', 'weights' => [1, 3, 8]];
        $this->assertSame(6.0, $service->mean([1 => 0, 2 => 8, 3 => null], $policy, true));
        $this->assertNull($service->mean([1 => null, 2 => null], $policy, true));
        $this->assertSame(0.0, $service->mean([1 => 0, 2 => null], $policy, true));
    }

    public function test_recuperacao_preserva_ausencia_e_zero_e_aplica_as_duas_regras(): void
    {
        $service = new AssessmentCalculation;
        $this->assertNull($service->substitute(null, 10.0, 'highest'));
        $this->assertSame(0.0, $service->substitute(0.0, null, 'highest'));
        $this->assertSame(7.0, $service->substitute(7.0, 3.0, 'highest'));
        $this->assertSame(9.0, $service->substitute(7.0, 9.0, 'highest'));
        $this->assertSame(5.0, $service->substitute(7.0, 3.0, 'average'));
        $this->assertSame(8.0, $service->substitute(7.0, 9.0, 'average'));
        $this->assertSame(4.0, $service->substitute(8.0, 0.0, 'average'));
    }

    public function test_falta_justificada_na_frequencia_segue_a_politica(): void
    {
        $totals = (object) ['total' => 20, 'present' => 15, 'justified' => 2];
        $this->assertSame(75.0, AssessmentCalculation::attendance($totals, AssessmentCalculation::compatible()));
        $this->assertSame(85.0, AssessmentCalculation::attendance($totals, ['justified_absences' => 'presence']));
        $this->assertSame(83.3, AssessmentCalculation::attendance($totals, ['justified_absences' => 'excluded']));
        // Só faltas justificadas fora da conta: não há frequência, e não é zero.
        $this->assertNull(AssessmentCalculation::attendance((object) ['total' => 2, 'present' => 0, 'justified' => 2], ['justified_absences' => 'excluded']));
        $this->assertNull(AssessmentCalculation::attendance(null, AssessmentCalculation::compatible()));
        $this->assertSame('15 presenças em 20 registros; 2 faltas justificadas contadas como falta', AssessmentCalculation::attendanceNote(15, 2, 20, 'absence'));
        $this->assertSame('15 presenças em 18 registros; 2 faltas justificadas fora da conta', AssessmentCalculation::attendanceNote(15, 2, 20, 'excluded'));
        $this->assertSame('1 presença e 1 falta justificada contada como presença, em 3 registros', AssessmentCalculation::attendanceNote(1, 1, 3, 'presence'));
        $this->assertSame('1 presença em 1 registro', AssessmentCalculation::attendanceNote(1, 0, 1, 'presence'));
    }

    public function test_grupo_usa_apenas_codigos_inep_e_valida_nota_por_forma(): void
    {
        $entry = new StudentEnrollment(['inep_stage_code' => 19]);
        foreach ([1 => 'infant', 2 => 'infant', 3 => 'infant', 14 => 'early', 18 => 'early', 19 => 'late', 41 => 'late', 69 => 'eja', 72 => 'eja', 25 => null] as $code => $expected) {
            $this->assertSame($expected, AssessmentStage::group($code));
        }
        $this->assertSame('early', AssessmentStage::forEnrollment(16, $entry));
        $this->assertSame('late', AssessmentStage::forEnrollment(22, $entry));
        $this->assertSame('late', AssessmentStage::forEnrollment(56, $entry));
        $this->assertSame('late', AssessmentStage::forEnrollment(null, $entry));
        $this->assertNull(AssessmentStage::forEnrollment(22, new StudentEnrollment));
        $service = new AssessmentCalculation;
        $policy = [...AssessmentCalculation::compatible(), 'maximum' => 100, 'decimals' => 2, 'compatible' => false];
        $this->assertTrue($service->validGrade('100,00', $policy));
        $this->assertTrue($service->validGrade('0,00', $policy));
        $this->assertFalse($service->validGrade('100,01', $policy));
        $this->assertFalse($service->validGrade('9,999', $policy));
        $this->assertFalse($service->validGrade('A', $policy));
        $this->assertFalse($service->validGrade('8,0', [...$policy, 'decimals' => 0]));
        $this->assertFalse($service->validGrade('8', [...$policy, 'form' => 'concept']));
        $this->assertFalse($service->validGrade('8', [...$policy, 'form' => 'opinion']));
        $this->assertTrue($service->validGrade(null, [...$policy, 'form' => 'opinion']));
    }
}
