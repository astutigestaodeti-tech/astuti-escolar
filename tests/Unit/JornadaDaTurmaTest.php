<?php

namespace Tests\Unit;

use App\TempoIntegral\JornadaDaTurma;
use PHPUnit\Framework\TestCase;

final class JornadaDaTurmaTest extends TestCase
{
    public function test_limites_exatos_de_419_e_420_minutos(): void
    {
        $servico = new JornadaDaTurma;
        foreach ([419 => '14:59', 420 => '15:00'] as $minutos => $fim) {
            $r = $servico->avaliar(['monday' => ['08:00-'.$fim]], mediacao: 1);
            self::assertSame('comprovado', $r['estado']);
            self::assertSame($minutos, $r['minutos_por_dia']['monday']);
            self::assertSame($minutos, $r['minutos_semana']);
            self::assertSame($minutos === 420, $r['integral_comprovado']);
            self::assertNull($r['minutos_por_dia']['tuesday']);
        }
    }

    public function test_dias_variaveis_e_criterio_diario_nao_confundido_com_35_horas(): void
    {
        $r = (new JornadaDaTurma)->avaliar([
            'monday' => ['08:00-14:00'], 'tuesday' => ['08:00-16:00'],
            'wednesday' => ['08:00-15:00'], 'thursday' => ['08:00-15:00'],
            'friday' => ['08:00-15:00'],
        ], mediacao: 1);
        self::assertSame(2100, $r['minutos_semana']);
        self::assertSame(360, $r['minutos_por_dia']['monday']);
        self::assertSame(480, $r['minutos_por_dia']['tuesday']);
        self::assertFalse($r['integral_comprovado']);
        self::assertSame('comprovado', $r['estado']);
        self::assertNull($r['minutos_por_dia']['saturday']);
    }

    public function test_turma_noturna_e_dias_de_fim_de_semana(): void
    {
        $r = (new JornadaDaTurma)->avaliar([
            'friday' => ['18:00-22:30'], 'saturday' => ['18:00-22:00'],
        ], turno: 'Noturno', mediacao: 1);
        self::assertSame(270, $r['minutos_por_dia']['friday']);
        self::assertSame(510, $r['minutos_semana']);
        self::assertSame(['friday', 'saturday'], $r['dias_informados']);
        self::assertSame('comprovado', $r['estado']);
        self::assertFalse($r['integral_comprovado']);
    }

    public function test_intervalos_cruzando_meia_noite_invertidos_e_invalidos_nao_sao_somados(): void
    {
        $servico = new JornadaDaTurma;
        foreach (['22:00-02:00', '09:00-08:00', '08:00-08:00', '08:00-24:00'] as $intervalo) {
            $r = $servico->avaliar(['monday' => [$intervalo]], mediacao: 1);
            self::assertSame('divergente', $r['estado']);
            self::assertNull($r['minutos_por_dia']['monday']);
            self::assertNull($r['minutos_semana']);
            self::assertNull($r['integral_comprovado']);
            self::assertNotEmpty($r['divergencias']);
        }
    }

    public function test_intervalos_contiguos_descontinuos_e_sobrepostos(): void
    {
        $servico = new JornadaDaTurma;
        $r = $servico->avaliar(['monday' => ['14:00-17:00', '08:00-12:00']], mediacao: 1);
        self::assertSame(420, $r['minutos_semana']);
        self::assertTrue($r['integral_comprovado']);
        $r = $servico->avaliar(['monday' => ['08:00-12:00', '12:00-15:00']], mediacao: 1);
        self::assertSame(420, $r['minutos_semana']);
        self::assertTrue($r['integral_comprovado']);
        $r = $servico->avaliar(['monday' => ['08:00-12:00', '11:00-15:00']], mediacao: 1);
        self::assertSame('divergente', $r['estado']);
        self::assertSame([['codigo' => 'intervalos_sobrepostos', 'dia' => 'monday']], $r['divergencias']);
        self::assertNull($r['minutos_semana']);
    }

    public function test_grade_nao_e_somada_e_dia_sem_horario_impede_confirmacao(): void
    {
        $servico = new JornadaDaTurma;
        $grade = ['lesson_minutes' => 45, 'weekly_counts' => ['componente-ficticio' => [8, 8, 0, 0, 0, 0, 0]]];
        $r = $servico->avaliar(['monday' => ['08:00-15:00'], 'tuesday' => ['08:00-15:00']], $grade, mediacao: 1);
        self::assertSame(720, $r['minutos_grade_semana']);
        self::assertSame(840, $r['minutos_semana']);
        self::assertTrue($r['integral_comprovado']);
        $r = $servico->avaliar(['monday' => ['08:00-15:00']], $grade, mediacao: 1);
        self::assertSame('desconhecido', $r['estado']);
        self::assertSame(420, $r['minutos_dias_informados']);
        self::assertNull($r['minutos_semana']);
        self::assertNull($r['integral_comprovado']);
        self::assertContains(['codigo' => 'dia_com_aulas_sem_horario', 'dia' => 'tuesday'], $r['pendencias']);
        $r = $servico->avaliar(['monday' => ['08:00-12:00']], $grade, mediacao: 1);
        self::assertSame('divergente', $r['estado']);
        self::assertContains(['codigo' => 'grade_excede_horario', 'dia' => 'monday'], $r['divergencias']);
    }

    public function test_indicacao_legada_diverge_e_nao_comprova_integral_sozinha(): void
    {
        $servico = new JornadaDaTurma;
        $r = $servico->avaliar(['monday' => ['08:00-14:55']], horasDeclaradas: '7.0', turno: 'Integral', mediacao: 1);
        self::assertSame('divergente', $r['estado']);
        self::assertSame(415, $r['minutos_semana']);
        self::assertContains(['codigo' => 'indicacao_legada_diverge_dos_horarios', 'dia' => null], $r['divergencias']);
        self::assertNull($r['integral_comprovado']);
        $r = $servico->avaliar([], horasDeclaradas: '7.0', turno: 'Integral');
        self::assertSame('inferido', $r['estado']);
        self::assertTrue($r['integral_indicado_legado']);
        self::assertNull($r['integral_comprovado']);
        self::assertNull($r['minutos_semana']);
        $r = $servico->avaliar([], horasDeclaradas: '6.9', turno: 'Integral');
        self::assertSame('divergente', $r['estado']);
        self::assertSame(414, $r['minutos_declarados_legado']);
        self::assertNull($r['integral_comprovado']);
    }

    public function test_sem_evidencia_mediacao_e_alternancia_nao_viram_parcial_comprovado(): void
    {
        $servico = new JornadaDaTurma;
        self::assertSame('desconhecido', $servico->avaliar([])['estado']);
        $grade = ['lesson_minutes' => 60, 'weekly_counts' => ['componente' => [7, 0, 0, 0, 0, 0, 0]]];
        $r = $servico->avaliar([], $grade);
        self::assertSame('inferido', $r['estado']);
        self::assertNull($r['integral_comprovado']);
        self::assertNull($r['minutos_semana']);
        $horarios = ['monday' => ['08:00-15:00']];
        self::assertSame('desconhecido', $servico->avaliar($horarios)['estado']);
        self::assertSame('divergente', $servico->avaliar($horarios, mediacao: 2)['estado']);
        $r = $servico->avaliar($horarios, mediacao: 1, alternancia: true);
        self::assertSame('desconhecido', $r['estado']);
        self::assertNull($r['integral_comprovado']);
        self::assertNull($r['minutos_semana']);
    }
}
