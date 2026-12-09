<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class OrientacaoAlimentarSchemaTest extends TwoMunicipalityTestCase
{
    private const CATALOG = 'meal_orientation_catalog';

    private const ORIENTATIONS = 'student_meal_orientations';

    private const ITEMS = 'student_meal_orientation_items';

    public function test_catalogo_vazio_escopo_composto_e_codigos_fechados(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            foreach ([self::CATALOG, self::ORIENTATIONS, self::ITEMS] as $table) {
                $this->assertSame(0, $db->table($table)->count());
            }
            [$row, $otherYear] = $this->fixture($db);
            foreach ([
                ['school_id' => self::ESCOLA_A2],
                ['school_year_id' => $otherYear],
                ['enrollment_id' => (string) Str::uuid()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::ORIENTATIONS)->insert($this->newRow($row, $change)), '23503');
            }
            foreach ([
                ['reason_code' => 0],
                ['status' => 'unknown'],
                ['status' => 'closed', 'valid_until' => '2027-05-01'],
                ['status' => 'confirmed', 'confirmed_by' => (string) Str::uuid(), 'confirmed_at' => now()],
                ['confirmed_by' => (string) Str::uuid()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::ORIENTATIONS)->insert($this->newRow($row, $change)), '23514');
            }
            $this->denied($db, fn () => $db->table(self::ORIENTATIONS)->insert($this->newRow($row, ['recorded_by' => null])), '23502');

            $db->table('meal_orientation_catalog_versions')->insert([
                'catalog_version' => 1, 'created_by' => $this->auditFixtureUser->id,
            ]);
            foreach ([
                ['catalog_version' => 0],
                ['code' => 0],
                ['action_kind' => 5],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::CATALOG)->insert([
                    'catalog_version' => 1, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A', ...$change,
                ]), '23514');
            }
            // Códigos exclusivamente sintéticos, sem significado alimentar.
            $this->catalogFixture($db);
            $this->denied($db, fn () => $db->table(self::CATALOG)->where('code', 900001)->update(['action_kind' => 2]), '23514');
            $db->table(self::ORIENTATIONS)->insert([
                ...$row, 'creation_xact' => '1', 'creation_transaction_at' => '2000-01-01 00:00:00+00',
                'recorded_at' => '2000-01-01 00:00:00+00',
            ]);
            $this->assertSame(1, (int) $db->selectOne(<<<'SQL'
                SELECT CAST(creation_xact = pg_current_xact_id()
                    AND creation_transaction_at = transaction_timestamp()
                    AND recorded_at >= transaction_timestamp() AS integer) AS own_transaction
                FROM student_meal_orientations WHERE id = ?
                SQL, [$row['id']])->own_transaction);

            $item = $this->item($row);
            foreach ([
                ['school_id' => self::ESCOLA_A2],
                ['school_year_id' => $otherYear],
                ['enrollment_id' => (string) Str::uuid()],
                ['orientation_id' => (string) Str::uuid()],
                ['code' => 999999],
                ['catalog_version' => 999999],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$item, ...$change]), '23503');
            }
            $this->assertTrue($db->table(self::ITEMS)->insert($item));
            $db->transaction(fn () => $db->table(self::ITEMS)->insert([...$item, 'code' => 900002]));
            $this->assertSame(2, $db->table(self::ITEMS)->count());
            $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$item, 'catalog_version' => 2]), '23505');
            $this->denied($db, fn () => $db->table(self::ITEMS)->where('orientation_id', $row['id'])->update(['catalog_version' => 2]), '23514');
            $this->denied($db, fn () => $db->table(self::CATALOG)->where('catalog_version', 1)->where('code', 900001)->delete(), '23503');
            $this->denied($db, fn () => $db->table(self::ORIENTATIONS)->where('id', $row['id'])->delete(), '23503');
            $this->denied($db, fn () => $db->table('student_enrollments')->where('id', $row['enrollment_id'])->delete(), '23503');
        });
    }

    public function test_transicoes_confirmacao_sem_retroagir_e_vigencias_semiabertas(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$row] = $this->fixture($db);
            $this->catalogFixture($db);
            $db->table(self::ORIENTATIONS)->insert($row);
            $update = fn (array $change) => $db->table(self::ORIENTATIONS)->where('id', $row['id'])->update($change);
            $confirm = ['status' => 'confirmed', 'confirmed_by' => (string) Str::uuid(), 'confirmed_at' => $db->raw('clock_timestamp()'), 'confirmation_basis' => 1, 'confirmation_document_date' => '2000-01-01'];
            $this->denied($db, fn () => $update($confirm), '23514');
            $db->table(self::ITEMS)->insert($this->item($row));
            foreach ([
                ['confirmed_at' => '2000-01-01 00:00:00+00'],
                ['confirmed_at' => $db->raw("clock_timestamp() + interval '1 day'")],
                ['confirmed_at' => null],
                ['confirmed_by' => null],
                ['reason_code' => 2],
                ['creation_xact' => '1'],
                ['valid_until' => '2027-05-01'],
            ] as $change) {
                $this->denied($db, fn () => $update([...$confirm, ...$change]), '23514');
            }
            $this->denied($db, fn () => $update(['status' => 'pending', 'valid_until' => '2027-05-01']), '23514');
            $this->denied($db, fn () => $update(['status' => 'closed', 'valid_until' => '2027-03-31']), '23514');
            $this->assertSame(1, $update($confirm));
            $stored = $db->table(self::ORIENTATIONS)->where('id', $row['id'])->first();
            $this->assertSame('confirmed', $stored->status);
            $this->assertSame($confirm['confirmed_by'], $stored->confirmed_by);
            $this->assertNotNull($stored->confirmed_at);
            $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$this->item($row), 'code' => 900002]), '23514');
            $this->denied($db, fn () => $update(['status' => 'pending', 'confirmed_by' => null, 'confirmed_at' => null]), '23514');
            $this->denied($db, fn () => $update(['status' => 'closed', 'valid_until' => '2027-05-01', 'confirmed_by' => null, 'confirmed_at' => null]), '23514');
            $this->denied($db, fn () => $db->table(self::ORIENTATIONS)->insert($this->newRow($row, ['valid_from' => '2027-05-01'])), ['23505', '23P01']);
            $this->assertSame(1, $update(['status' => 'closed', 'valid_until' => '2027-05-01']));
            $this->assertSame($stored->confirmed_at, $db->table(self::ORIENTATIONS)->where('id', $row['id'])->value('confirmed_at'));
            $this->denied($db, fn () => $update(['status' => 'confirmed', 'valid_until' => null]), '23514');
            $this->denied($db, fn () => $update(['valid_until' => '2027-06-01']), '23514');
            $this->denied($db, fn () => $db->table(self::ORIENTATIONS)->insert($this->newRow($row, ['valid_from' => '2027-04-30'])), '23P01');

            $next = $this->newRow($row, ['valid_from' => '2027-05-01', 'reason_code' => 2]);
            $db->table(self::ORIENTATIONS)->insert($next);
            $atDate = fn (string $date) => $db->table(self::ORIENTATIONS)->where('enrollment_id', $row['enrollment_id'])
                ->where('valid_from', '<=', $date)
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $date))
                ->pluck('id')->all();
            $this->assertSame([], $atDate('2027-03-31'));
            $this->assertSame([$row['id']], $atDate('2027-04-01'));
            $this->assertSame([$row['id']], $atDate('2027-04-30'));
            $this->assertSame([$next['id']], $atDate('2027-05-01'));
            $this->assertSame(1, $db->table(self::ORIENTATIONS)->where('id', $next['id'])->update([
                'status' => 'closed', 'valid_until' => '2027-05-01',
            ]));
            $this->assertNull($db->table(self::ORIENTATIONS)->where('id', $next['id'])->value('confirmed_by'));
            $this->assertSame([], $atDate('2027-05-01'));
            $this->denied($db, fn () => $db->table(self::ITEMS)->insert($this->item($next)), '23514');
        });
    }

    public function test_itens_nao_podem_ser_acrescentados_em_transacao_posterior(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            try {
                $row = $db->transaction(function () use ($db): array {
                    [$row] = $this->fixture($db);
                    $this->catalogFixture($db);
                    $db->table(self::ORIENTATIONS)->insert($row);
                    $db->table(self::ITEMS)->insert($this->item($row));

                    return $row;
                });
                $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $row['id'])->value('status'));
                $this->denied($db, fn () => $db->table(self::ITEMS)->insert([...$this->item($row), 'code' => 900002]), '23514');
                $this->assertSame(1, $db->table(self::ITEMS)->where('orientation_id', $row['id'])->count());
                $this->assertSame(1, $db->table(self::ORIENTATIONS)->where('id', $row['id'])->update([
                    'status' => 'confirmed', 'confirmed_by' => $this->auditFixtureUser->id,
                    'confirmed_at' => $db->raw('clock_timestamp()'),
                    'confirmation_basis' => 1, 'confirmation_document_date' => '2000-01-01',
                ]));
            } finally {
                // Apenas dados sintéticos da base descartável já validada.
                $db->table(self::ITEMS)->delete();
                $db->table(self::ORIENTATIONS)->delete();
                $db->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions');
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    public function test_reversao_vazia_e_bloqueio_com_catalogo_ou_orientacao(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_08_000083_create_meal_orientations.php');
            $schema = $db->getSchemaBuilder();
            $nutricionista = require database_path('migrations/tenant/2026_12_09_000085_create_pnae_nutritionist_assignments.php');
            $catalogo = require database_path('migrations/tenant/2026_12_09_000086_version_meal_orientation_catalog.php');
            $catalogo->down();
            $nutricionista->down();
            $migration->down();
            foreach ([self::ITEMS, self::ORIENTATIONS, self::CATALOG] as $table) {
                $this->assertFalse($schema->hasTable($table));
            }
            foreach (['enrollment_class_allocations', 'enrollment_additional_participations', 'school_class_schedule_versions'] as $table) {
                $this->assertTrue($schema->hasTable($table));
            }
            $migration->up();
            $nutricionista->up();
            $catalogo->up();
            foreach ([self::ITEMS, self::ORIENTATIONS, self::CATALOG] as $table) {
                $this->assertTrue($schema->hasTable($table));
            }
            [$row] = $this->fixture($db);
            $db->table(self::ORIENTATIONS)->insert($row);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::ORIENTATIONS)->count());
            $db->table(self::ORIENTATIONS)->delete();
            $this->catalogFixture($db);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(3, $db->table(self::CATALOG)->count());
            $db->table(self::ORIENTATIONS)->insert($row);
            $db->table(self::ITEMS)->insert($this->item($row));
            $db->table(self::ORIENTATIONS)->where('id', $row['id'])->update([
                'status' => 'closed', 'valid_until' => '2027-05-01',
            ]);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertSame(1, $db->table(self::ITEMS)->count());
        });
    }

    private function tenantTransaction(callable $callback): void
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

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $otherYear = (string) Str::uuid();
        $student = (string) Str::uuid();
        $enrollment = (string) Str::uuid();
        $db->table('school_years')->insert([
            ['id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'planned'],
            ['id' => $otherYear, 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-17', 'status' => 'planned'],
        ]);
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício orientação']);
        $db->table('student_enrollments')->insert([
            'id' => $enrollment, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-01',
        ]);

        return [[
            'id' => (string) Str::uuid(), 'enrollment_id' => $enrollment,
            'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'status' => 'pending', 'valid_from' => '2027-04-01', 'valid_until' => null,
            'recorded_by' => $this->auditFixtureUser->id, 'reason_code' => 1,
        ], $otherYear];
    }

    private function catalogFixture(Connection $db): void
    {
        foreach ([1, 2] as $version) {
            if (! $db->table('meal_orientation_catalog_versions')->where('catalog_version', $version)->exists()) {
                $db->table('meal_orientation_catalog_versions')->insert([
                    'catalog_version' => $version, 'created_by' => $this->auditFixtureUser->id,
                ]);
            }
        }
        $db->table(self::CATALOG)->insert([
            ['catalog_version' => 1, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A'],
            ['catalog_version' => 1, 'code' => 900002, 'action_kind' => 2, 'operational_label' => 'Item fictício B'],
            ['catalog_version' => 2, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício C'],
        ]);
        $db->table('meal_orientation_catalog_versions')->whereIn('catalog_version', [1, 2])
            ->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);
    }

    private function item(array $row): array
    {
        return [
            'orientation_id' => $row['id'], 'enrollment_id' => $row['enrollment_id'],
            'school_id' => $row['school_id'], 'school_year_id' => $row['school_year_id'],
            'catalog_version' => 1, 'code' => 900001,
        ];
    }

    private function newRow(array $row, array $changes): array
    {
        return [...$row, 'id' => (string) Str::uuid(), ...$changes];
    }

    private function denied(Connection $db, callable $operation, string|array $states): void
    {
        try {
            $db->transaction($operation);
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->getCode(), (array) $states);
        }
    }
}
