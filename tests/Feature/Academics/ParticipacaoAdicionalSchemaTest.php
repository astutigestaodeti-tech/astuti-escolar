<?php

namespace Tests\Feature\Academics;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class ParticipacaoAdicionalSchemaTest extends TwoMunicipalityTestCase
{
    private const TABLE = 'enrollment_additional_participations';

    public function test_escopo_composto_tipos_e_oferta_em_outra_escola_municipal(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$row, $otherClass, $otherYearClass] = $this->fixture($db);
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertTrue($db->table(self::TABLE)->insert($row));
            $this->assertTrue($db->table(self::TABLE)->insert($this->newRow($row, [
                'school_class_id' => $otherClass,
                'offering_school_id' => self::ESCOLA_A1,
                'class_type' => 4,
            ])));
            $this->assertSame(2, $db->table(self::TABLE)->where('enrollment_id', $row['enrollment_id'])->count());

            foreach ([
                ['school_id' => self::ESCOLA_A2],
                ['offering_school_id' => self::ESCOLA_A1],
                ['offering_school_id' => (string) Str::uuid()],
                ['enrollment_id' => (string) Str::uuid()],
                ['school_class_id' => (string) Str::uuid()],
                ['school_class_id' => $otherYearClass],
                ['school_year_id' => (string) Str::uuid()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                    ...$change, 'valid_from' => '2027-08-01', 'valid_until' => null,
                ])), '23503');
            }

            foreach ([0, 6, 9] as $type) {
                $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                    'class_type' => $type, 'valid_from' => '2027-08-01', 'valid_until' => null,
                ])), '23514');
            }
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'recorded_by' => null, 'valid_from' => '2027-08-01', 'valid_until' => null,
            ])), '23502');
            $this->denied($db, fn () => $db->table('school_classes')->where('id', $row['school_class_id'])->delete(), '23503');
            $this->denied($db, fn () => $db->table('student_enrollments')->where('id', $row['enrollment_id'])->delete(), '23503');
        });
    }

    public function test_vigencias_semiabertas_duplicidade_e_imutabilidade(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$row] = $this->fixture($db);
            $db->table(self::TABLE)->insert($row);
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'valid_from' => '2027-04-15', 'valid_until' => '2027-06-01',
            ])), '23P01');
            // Mudar o tipo não permite duplicar a mesma turma e vínculo.
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'class_type' => 4,
            ])), '23P01');
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'valid_from' => '2027-08-01', 'valid_until' => '2027-07-01',
            ])), '23514');

            $next = $this->newRow($row, ['valid_from' => '2027-05-01', 'valid_until' => null]);
            $db->table(self::TABLE)->insert($next);
            $atDate = fn (string $date) => $db->table(self::TABLE)->where('enrollment_id', $row['enrollment_id'])
                ->where('valid_from', '<=', $date)
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $date))
                ->pluck('id')->all();
            $this->assertSame([], $atDate('2027-03-31'));
            $this->assertSame([$row['id']], $atDate('2027-04-01'));
            $this->assertSame([$row['id']], $atDate('2027-04-30'));
            $this->assertSame([$next['id']], $atDate('2027-05-01'));
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($next, [
                'valid_from' => '2027-06-01',
            ])), ['23505', '23P01']);
            $this->denied($db, fn () => $db->table(self::TABLE)->where('id', $next['id'])->update([
                'class_type' => 4, 'valid_until' => '2027-06-01',
            ]), '23514');
            $this->denied($db, fn () => $db->table(self::TABLE)->where('id', $next['id'])->update([
                'valid_until' => '2027-04-30',
            ]), '23514');
            $this->assertSame(1, $db->table(self::TABLE)->where('id', $next['id'])->update([
                'valid_until' => '2027-06-01',
            ]));
            $this->assertSame([], $atDate('2027-06-01'));
            foreach ([null, '2027-07-01'] as $end) {
                $this->denied($db, fn () => $db->table(self::TABLE)->where('id', $next['id'])->update([
                    'valid_until' => $end,
                ]), '23514');
            }
            // Como no #407, encerramento no dia do início é intervalo vazio.
            $empty = $this->newRow($row, ['valid_from' => '2027-06-01', 'valid_until' => null]);
            $db->table(self::TABLE)->insert($empty);
            $db->table(self::TABLE)->where('id', $empty['id'])->update(['valid_until' => '2027-06-01']);
            $this->assertSame([], $atDate('2027-06-01'));
            $replacement = $this->newRow($empty, ['valid_until' => null]);
            $db->table(self::TABLE)->insert($replacement);
            $this->assertSame([$replacement['id']], $atDate('2027-06-01'));
        });
    }

    public function test_reversao_vazia_preserva_407_e_reversao_com_dados_e_bloqueada(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_08_000081_create_enrollment_additional_participations.php');
            $schema = $db->getSchemaBuilder();
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $migration->down();
            $this->assertFalse($schema->hasTable(self::TABLE));
            $this->assertTrue($schema->hasTable('enrollment_class_allocations'));
            // Reaplicar prova que os índices compostos dos pais sobreviveram.
            $migration->up();
            $this->assertTrue($schema->hasTable(self::TABLE));

            [$row] = $this->fixture($db);
            $db->table(self::TABLE)->insert($row);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertTrue($schema->hasTable(self::TABLE));
            $this->assertSame(1, $db->table(self::TABLE)->where('id', $row['id'])->count());
            $this->assertTrue($schema->hasTable('enrollment_class_allocations'));
        });
    }

    private function tenantTransaction(callable $callback): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($callback): void {
            $db = DB::connection('tenant');
            // Fixtures e ensaios DDL permanecem dentro da transação externa:
            // não deixam filhos RESTRICT para os próximos testes.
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
        $offeringClass = (string) Str::uuid();
        $otherClass = (string) Str::uuid();
        $otherYearClass = (string) Str::uuid();
        $db->table('school_years')->insert([
            ['id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'planned'],
            ['id' => $otherYear, 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-17', 'status' => 'planned'],
        ]);
        foreach ([
            [$offeringClass, self::ESCOLA_A2, $year],
            [$otherClass, self::ESCOLA_A1, $year],
            [$otherYearClass, self::ESCOLA_A2, $otherYear],
        ] as [$id, $school, $classYear]) {
            $db->table('school_classes')->insert([
                'id' => $id, 'school_id' => $school, 'school_year_id' => $classYear,
                'name' => 'Turma fictícia '.Str::random(8), 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
        }
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício participação']);
        $db->table('student_enrollments')->insert([
            'id' => $enrollment, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-01',
        ]);

        return [[
            'id' => (string) Str::uuid(), 'enrollment_id' => $enrollment,
            'school_id' => self::ESCOLA_A1, 'offering_school_id' => self::ESCOLA_A2,
            'school_year_id' => $year, 'school_class_id' => $offeringClass, 'class_type' => 5,
            'valid_from' => '2027-04-01', 'valid_until' => '2027-05-01',
            'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ], $otherClass, $otherYearClass];
    }

    private function newRow(array $row, array $changes): array
    {
        return [...$row, 'id' => (string) Str::uuid(), ...$changes];
    }

    private function denied(Connection $db, callable $operation, string|array $states): void
    {
        try {
            // Savepoint: uma violação esperada não aborta a transação externa.
            $db->transaction($operation);
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->getCode(), (array) $states);
        }
    }
}
