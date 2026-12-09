<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class BaseConfirmacaoAlimentarSchemaTest extends TwoMunicipalityTestCase
{
    public function test_base_somente_na_confirmacao_e_preservada_apos_encerramento(): void
    {
        $this->tenant(function (Connection $db): void {
            $row = $this->fixture($db);
            $evidence = ['confirmation_basis' => 1, 'confirmation_document_date' => '2000-01-01'];
            $this->denied($db, fn () => $db->table('student_meal_orientations')->insert([...$row, ...$evidence]));
            $db->table('student_meal_orientations')->insert($row);
            $update = fn (array $values) => $db->table('student_meal_orientations')->where('id', $row['id'])->update($values);
            $confirmation = [
                'status' => 'confirmed', 'confirmed_by' => $this->auditFixtureUser->id,
                'confirmed_at' => $db->raw('clock_timestamp()'),
            ];
            $this->denied($db, fn () => $update($evidence));
            $this->denied($db, fn () => $update([...$confirmation, ...$evidence]));
            $this->item($db, $row);
            foreach ([
                $confirmation,
                [...$confirmation, 'confirmation_basis' => 1],
                [...$confirmation, 'confirmation_document_date' => '2000-01-01'],
                [...$confirmation, ...$evidence, 'confirmation_basis' => 0],
                [...$confirmation, ...$evidence, 'confirmation_basis' => 4],
                // Documento com data futura em relação à confirmação.
                [...$confirmation, ...$evidence, 'confirmation_document_date' => '2999-01-01'],
            ] as $invalid) {
                $this->denied($db, fn () => $update($invalid));
            }
            $this->assertSame(1, $update([...$confirmation, ...$evidence]));
            $this->denied($db, fn () => $update(['confirmation_basis' => 2]));
            $closed = ['status' => 'closed', 'valid_until' => '2027-05-01'];
            $this->denied($db, fn () => $update([...$closed, 'confirmation_basis' => null]));
            $this->denied($db, fn () => $update([...$closed, 'confirmation_document_date' => '2000-02-01']));
            $this->assertSame(1, $update($closed));
            $stored = $db->table('student_meal_orientations')->where('id', $row['id'])->sole();
            $this->assertSame(1, (int) $stored->confirmation_basis);
            $this->assertSame('2000-01-01', $stored->confirmation_document_date);
            $this->denied($db, fn () => $update(['confirmation_basis' => 3]));
            $this->denied($db, fn () => $update(['status' => 'confirmed', 'valid_until' => null]));
            $migration = require database_path('migrations/tenant/2026_12_09_000085_create_pnae_nutritionist_assignments.php');
            $this->denied($db, fn () => $migration->down());
            $this->assertSame('2000-01-01', $db->table('student_meal_orientations')->where('id', $row['id'])->value('confirmation_document_date'));

            $pending = [...$row, 'id' => (string) Str::uuid(), 'valid_from' => '2027-05-01'];
            $db->table('student_meal_orientations')->insert($pending);
            $pendingUpdate = fn (array $values) => $db->table('student_meal_orientations')->where('id', $pending['id'])->update($values);
            $this->denied($db, fn () => $pendingUpdate([...$closed, ...$evidence]));
            $this->assertSame(1, $pendingUpdate($closed));
            $this->assertNull($db->table('student_meal_orientations')->where('id', $pending['id'])->value('confirmation_basis'));

            foreach ([2, 3] as $basis) {
                $next = [...$row, 'id' => (string) Str::uuid(), 'valid_from' => '2027-05-01'];
                $db->table('student_meal_orientations')->insert($next);
                $this->item($db, $next);
                $this->assertSame(1, $db->table('student_meal_orientations')->where('id', $next['id'])->update([
                    ...$confirmation, ...$evidence, 'confirmation_basis' => $basis,
                ]));
                $this->assertSame($basis, (int) $db->table('student_meal_orientations')->where('id', $next['id'])->value('confirmation_basis'));
                $this->assertSame(1, $db->table('student_meal_orientations')->where('id', $next['id'])->update($closed));
            }
        });
    }

    public function test_reversao_restaura_trigger_anterior_e_migracao_recusa_confirmacao_sem_base(): void
    {
        $this->tenant(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_09_000085_create_pnae_nutritionist_assignments.php');
            $row = $this->fixture($db);
            $db->table('student_meal_orientations')->insert($row);
            $this->item($db, $row);
            // Dados pendentes da 000083 não impedem reversão da 000085.
            $migration->down();
            $this->assertFalse($db->getSchemaBuilder()->hasColumn('student_meal_orientations', 'confirmation_basis'));
            $this->assertSame(1, $db->table('student_meal_orientations')->where('id', $row['id'])->update([
                'status' => 'confirmed', 'confirmed_by' => $this->auditFixtureUser->id,
                'confirmed_at' => $db->raw('clock_timestamp()'),
            ]));
            $this->denied($db, fn () => $migration->up());
            $this->assertFalse($db->getSchemaBuilder()->hasTable('pnae_nutritionist_assignments'));
            $this->assertFalse($db->getSchemaBuilder()->hasColumn('student_meal_orientations', 'confirmation_basis'));
            $this->assertSame('confirmed', $db->table('student_meal_orientations')->where('id', $row['id'])->value('status'));
        });
    }

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício']);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-01',
        ]);
        $db->table('meal_orientation_catalog_versions')->insert([
            'catalog_version' => 1, 'created_by' => $this->auditFixtureUser->id,
        ]);
        $db->table('meal_orientation_catalog')->insert([
            'catalog_version' => 1, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A',
        ]);
        $db->table('meal_orientation_catalog_versions')->where('catalog_version', 1)
            ->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);

        return [
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry,
            'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'valid_from' => '2027-04-01', 'recorded_by' => $this->auditFixtureUser->id, 'reason_code' => 1,
        ];
    }

    private function item(Connection $db, array $row): void
    {
        $db->table('student_meal_orientation_items')->insert([
            'orientation_id' => $row['id'], 'enrollment_id' => $row['enrollment_id'],
            'school_id' => $row['school_id'], 'school_year_id' => $row['school_year_id'],
            'catalog_version' => 1, 'code' => 900001,
        ]);
    }

    private function tenant(callable $callback): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($callback): void {
            $db = DB::connection('tenant');
            $db->beginTransaction();
            try {
                $callback($db);
            } finally {
                $db->rollBack();
            }
        });
    }

    private function denied(Connection $db, callable $operation): void
    {
        try {
            $db->transaction($operation);
            $this->fail('Operação indevida aceita.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->getCode());
        }
    }
}
