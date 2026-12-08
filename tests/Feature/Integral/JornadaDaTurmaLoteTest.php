<?php

namespace Tests\Feature\Integral;

use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\TempoIntegral\JornadaDaTurma;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\TwoMunicipalityTestCase;

final class JornadaDaTurmaLoteTest extends TwoMunicipalityTestCase
{
    private function turma(SchoolYear $ano): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $ano->id,
            'name' => 'Turma fictícia '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Integral', 'daily_hours' => '7.0', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'inep_stage_code' => 19, 'class_type' => 6,
            'mediation' => 1, 'schedule_monday' => '08:00-15:00', 'schedule_tuesday' => '08:00-15:00',
        ]);

        return $turma;
    }

    private function ano(int $ano): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => $ano, 'start_date' => $ano.'-02-01',
            'end_date' => $ano.'-12-15', 'status' => 'active',
        ]);
    }

    public function test_lote_tem_consultas_fixas_e_grade_vigente_sem_consultar_alunos(): void
    {
        $this->travelTo(Carbon::parse('2027-06-15 10:00:00'));
        try {
            app(TenantContext::class)->runFor($this->municipioA, function (): void {
                $ano = $this->ano(2027);
                $primeira = $this->turma($ano);
                $componente = CurricularComponent::query()->where('code', 'matematica')->sole();
                $matriz = CurriculumMatrix::query()->create([
                    'id' => (string) Str::uuid(), 'school_year_id' => $ano->id, 'inep_stage_code' => 19,
                    'version' => 1, 'components' => [['component_id' => $componente->id, 'name' => $componente->name, 'hours' => 20]],
                    'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
                ]);
                WeeklyLessonSchedule::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $primeira->id, 'curriculum_matrix_id' => $matriz->id,
                    'version' => 1, 'starts_on' => '2027-02-01', 'ends_on' => '2027-12-15',
                    'lesson_minutes' => 45, 'weekly_counts' => [$componente->id => [8, 8, 0, 0, 0, 0, 0]],
                    'created_by' => $this->auditFixtureUser->id, 'created_at' => now(), 'reason' => 'Grade fictícia inicial.',
                ]);
                $ids = [$primeira->id];
                for ($i = 0; $i < 49; $i++) {
                    $ids[] = $this->turma($ano)->id;
                }
                $db = DB::connection('tenant');
                $servico = new JornadaDaTurma;
                $db->enableQueryLog();
                try {
                    $db->flushQueryLog();
                    $um = $servico->para($ano, [$primeira->id], '2027-06-15');
                    $consultasUm = $db->getQueryLog();
                    $db->flushQueryLog();
                    $lote = $servico->para($ano, $ids, '2027-06-15');
                    $consultasLote = $db->getQueryLog();
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
                self::assertCount(50, $lote);
                self::assertSame($um[$primeira->id], $lote[$primeira->id]);
                self::assertSame(840, $um[$primeira->id]['minutos_semana']);
                self::assertSame(720, $um[$primeira->id]['minutos_grade_semana']);
                self::assertSame(1, $um[$primeira->id]['versao_grade']);
                self::assertTrue($um[$primeira->id]['integral_comprovado']);
                self::assertCount(count($consultasUm), $consultasLote);
                self::assertCount(5, $consultasLote);
                self::assertStringContainsString('REPEATABLE READ READ ONLY', $consultasLote[0]['query']);
                foreach ($consultasLote as $consulta) {
                    self::assertStringNotContainsString('student', strtolower($consulta['query']));
                }
                self::assertStringNotContainsString('Turma fictícia', json_encode($lote, JSON_THROW_ON_ERROR));
                self::assertSame(0, $db->transactionLevel());

                $passado = $servico->para($ano, [$primeira->id], '2027-05-26')[$primeira->id];
                self::assertSame('desconhecido', $passado['estado']);
                self::assertNull($passado['minutos_semana']);
                self::assertNull($passado['integral_comprovado']);
                self::assertSame(720, $passado['minutos_grade_semana']);
                self::assertContains(['codigo' => 'jornada_sem_vigencia_no_corte', 'dia' => null], $passado['pendencias']);
            });
        } finally {
            $this->travelBack();
        }
    }

    public function test_turma_de_outro_ano_nao_e_aceita_no_lote(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $ano = $this->ano(2027);
            $turma = $this->turma($this->ano(2026));
            $this->expectException(InvalidArgumentException::class);
            (new JornadaDaTurma)->para($ano, [$turma->id], '2027-06-15');
        });
    }
}
