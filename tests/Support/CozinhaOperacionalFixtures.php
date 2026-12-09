<?php

namespace Tests\Support;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Dados exclusivamente fictícios nos bancos de integração. */
trait CozinhaOperacionalFixtures
{
    protected function prepararCozinha(): array
    {
        return app(TenantContext::class)->runFor($this->municipioA, function (): array {
            $db = DB::connection('tenant');

            return $db->transaction(function () use ($db): array {
                $day = today('America/Sao_Paulo');
                $date = $day->toDateString();
                $start = $day->copy()->startOfYear()->toDateString();
                $end = $day->copy()->endOfYear()->toDateString();
                $actor = $this->auditFixtureUser->id;
                $year = (string) Str::uuid();
                $previousYear = (string) Str::uuid();
                $class = (string) Str::uuid();
                $otherClass = (string) Str::uuid();
                $db->table('school_years')->insert([
                    ['id' => $year, 'year' => $day->year, 'start_date' => $start, 'end_date' => $end, 'status' => 'active'],
                    ['id' => $previousYear, 'year' => $day->year - 1,
                        'start_date' => $day->copy()->subYear()->startOfYear()->toDateString(),
                        'end_date' => $day->copy()->subYear()->endOfYear()->toDateString(), 'status' => 'completed'],
                ]);
                foreach ([$class => 'Turma fictícia A', $otherClass => 'Turma fictícia B'] as $id => $name) {
                    $db->table('school_classes')->insert([
                        'id' => $id, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
                        'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                        'shift' => 'Manhã', 'status' => 'active',
                    ]);
                }
                foreach ([1 => 'Item operacional antigo', 2 => 'Item operacional novo'] as $version => $label) {
                    $db->table('meal_orientation_catalog_versions')->insert(['catalog_version' => $version, 'created_by' => $actor]);
                    $db->table('meal_orientation_catalog')->insert([
                        'catalog_version' => $version, 'code' => 900001, 'action_kind' => 1, 'operational_label' => $label,
                    ]);
                    $db->table('meal_orientation_catalog_versions')->where('catalog_version', $version)
                        ->update(['status' => 'published', 'published_by' => $actor]);
                }

                $ids = [];
                $add = function (string $name, string $school, string $schoolYear, ?string $classId,
                    string $status = 'confirmed', ?string $from = null, string $enrollmentStatus = 'active',
                    bool $deleted = false) use ($db, $actor, $date, $start, &$ids): void {
                    $student = (string) Str::uuid();
                    $entry = (string) Str::uuid();
                    $orientation = (string) Str::uuid();
                    $db->table('students')->insert(['id' => $student, 'full_name' => $name, 'deleted_at' => $deleted ? now() : null]);
                    $db->table('student_enrollments')->insert([
                        'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $schoolYear,
                        'school_class_id' => $classId, 'status' => $enrollmentStatus, 'started_at' => $start,
                        'ended_at' => $enrollmentStatus === 'active' ? null : $date,
                    ]);
                    if ($classId !== null) {
                        $db->table('enrollment_class_allocations')->insert([
                            'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => $school,
                            'school_year_id' => $schoolYear, 'school_class_id' => $classId, 'class_type' => 6,
                            'inep_stage_code' => 14, 'class_inep_stage_code' => 14, 'valid_from' => $start,
                            'recorded_at' => now(), 'recorded_by' => $actor, 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                        ]);
                    }
                    $ids[$name] = ['student' => $student, 'entry' => $entry, 'orientation' => $orientation];
                    if ($status === 'none') {
                        return;
                    }
                    $db->table('student_meal_orientations')->insert([
                        'id' => $orientation, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $schoolYear,
                        'valid_from' => $from ?? $date, 'recorded_by' => $actor, 'reason_code' => 1,
                    ]);
                    $db->table('student_meal_orientation_items')->insert([
                        'orientation_id' => $orientation, 'enrollment_id' => $entry, 'school_id' => $school,
                        'school_year_id' => $schoolYear, 'catalog_version' => 1, 'code' => 900001,
                    ]);
                    if ($status !== 'pending') {
                        $db->table('student_meal_orientations')->where('id', $orientation)->update([
                            'status' => 'confirmed', 'confirmed_by' => $actor, 'confirmed_at' => $db->raw('clock_timestamp()'),
                            'confirmation_basis' => 1, 'confirmation_document_date' => $date,
                        ]);
                        if ($status === 'closed') {
                            $db->table('student_meal_orientations')->where('id', $orientation)
                                ->update(['status' => 'closed', 'valid_until' => $date]);
                        }
                    }
                };
                $add('Ana Intermediária Silva', self::ESCOLA_A1, $year, $class);
                $add('Ana Outra Santos', self::ESCOLA_A1, $year, $class, 'none');
                $add('Ana Diferente Sousa', self::ESCOLA_A1, $year, $otherClass);
                $add('Pedro Nome Oliveira', self::ESCOLA_A1, $year, $class);
                $add('Luz', self::ESCOLA_A1, $year, null);
                $add('Pendente Oculto', self::ESCOLA_A1, $year, $class, 'pending');
                $add('Encerrado Oculto', self::ESCOLA_A1, $year, $class, 'closed');
                $add('Futuro Oculto', self::ESCOLA_A1, $year, $class, 'confirmed', $day->copy()->addDay()->toDateString());
                $add('Transferido Oculto', self::ESCOLA_A1, $year, null, 'confirmed', null, 'transferred');
                $add('Excluido Oculto', self::ESCOLA_A1, $year, null, 'confirmed', null, 'active', true);
                $add('Anterior Oculto', self::ESCOLA_A1, $previousYear, null);
                $add('Externo Oculto', self::ESCOLA_A2, $year, null);

                return $ids;
            });
        });
    }

    protected function limparCozinha(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            // A base descartável é validada pelo setUp do caso de teste.
            $db = DB::connection('tenant');
            $db->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions');
            $db->table('student_meal_orientations')->delete();
            $this->limparBaseTenantDescartavel();
        });
    }
}
