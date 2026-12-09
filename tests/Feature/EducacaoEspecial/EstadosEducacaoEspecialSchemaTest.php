<?php

namespace Tests\Feature\EducacaoEspecial;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EstadosEducacaoEspecialSchemaTest extends TwoMunicipalityTestCase
{
    private const TABLE = 'student_special_education_state_versions';

    public function test_escopo_composto_sem_copiar_ou_retroalimentar_cadastro_atual(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$row, $otherYear, $student] = $this->fixture($db);
            $db->table('student_special_education')->insert(['student_id' => $student]);
            $before = $db->table('student_special_education')->where('student_id', $student)->first();
            $this->assertSame(0, $db->table(self::TABLE)->count());

            foreach ([
                ['school_id' => self::ESCOLA_A2],
                ['school_year_id' => $otherYear],
                ['enrollment_id' => (string) Str::uuid()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, $change)), '23503');
            }
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, ['recorded_by' => null])), '23502');
            $this->assertTrue($db->table(self::TABLE)->insert([
                ...$row, 'recorded_at' => '2000-01-01 00:00:00+00',
            ]));
            $this->assertSame(1, (int) $db->selectOne(<<<'SQL'
                SELECT CAST(recorded_at >= transaction_timestamp() AS integer) AS registered_now
                FROM student_special_education_state_versions WHERE id = ?
                SQL, [$row['id']])->registered_now);
            $this->assertEquals($before, $db->table('student_special_education')->where('student_id', $student)->first());
            $this->denied($db, fn () => $db->table('student_enrollments')->where('id', $row['enrollment_id'])->delete(), '23503');

            // Somente escopo e metadados fechados; não há listas, valores,
            // colunas clínicas ou identificadores de documentos.
            $columns = $db->getSchemaBuilder()->getColumnListing(self::TABLE);
            sort($columns);
            $this->assertSame([
                'domain_code', 'enrollment_id', 'id', 'recorded_at', 'recorded_by',
                'school_id', 'school_year_id', 'source_code', 'state_code', 'valid_from', 'valid_until',
            ], $columns);
        });
    }

    public function test_matriz_fechada_de_dominios_estados_e_fontes(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$row] = $this->fixture($db);
            foreach ([
                ['domain_code' => 0],
                ['domain_code' => 7],
                ['state_code' => 0],
                ['state_code' => 8],
                ['source_code' => 0],
                ['source_code' => 5],
                ['domain_code' => null],
                ['state_code' => null],
                ['source_code' => null],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, $change)),
                    in_array(null, $change, true) ? '23502' : '23514');
            }

            $allowed = [
                1 => [1],
                2 => [1, 2, 3, 4],
                3 => [2, 3],
                4 => [2, 3],
                5 => [4],
                6 => [4],
                7 => [2],
            ];
            // Prova todas as combinações para cada um dos seis domínios.
            // Cada tentativa válida ocupa intervalo vazio após encerramento,
            // portanto não entra em conflito com a próxima.
            foreach (range(1, 6) as $domain) {
                foreach ($allowed as $state => $sources) {
                    foreach (range(1, 4) as $source) {
                        $candidate = $this->newRow($row, [
                            'domain_code' => $domain, 'state_code' => $state, 'source_code' => $source,
                        ]);
                        if (in_array($source, $sources, true)) {
                            $this->assertTrue($db->table(self::TABLE)->insert($candidate));
                            $this->assertSame(1, $db->table(self::TABLE)->where('id', $candidate['id'])->update([
                                'valid_until' => $candidate['valid_from'],
                            ]));
                        } else {
                            $this->denied($db, fn () => $db->table(self::TABLE)->insert($candidate), '23514');
                        }
                    }
                }
            }
            $this->assertSame(72, $db->table(self::TABLE)->count());
        });
    }

    public function test_vigencias_por_vinculo_e_dominio_e_revisao_imutavel(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            [$row, , $student] = $this->fixture($db);
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'valid_until' => '2027-05-01',
            ])), '23514');
            $db->table(self::TABLE)->insert($row);

            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'valid_from' => '2027-05-01', 'state_code' => 5, 'source_code' => 4,
            ])), ['23505', '23P01']);
            $otherDomain = $this->newRow($row, ['domain_code' => 2]);
            $db->table(self::TABLE)->insert($otherDomain);

            // Outra matrícula, ainda que da mesma pessoa, tem sua vigência.
            $otherEnrollment = (string) Str::uuid();
            $db->table('student_enrollments')->insert([
                'id' => $otherEnrollment, 'student_id' => $student, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $row['school_year_id'], 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            $db->table(self::TABLE)->insert($this->newRow($row, [
                'enrollment_id' => $otherEnrollment, 'school_id' => self::ESCOLA_A2,
            ]));

            $update = fn (array $changes) => $db->table(self::TABLE)->where('id', $row['id'])->update($changes);
            foreach ([
                ['state_code' => 5, 'source_code' => 4],
                ['domain_code' => 3],
                ['valid_from' => '2027-03-01'],
                ['recorded_by' => (string) Str::uuid()],
                ['recorded_at' => '2000-01-01 00:00:00+00'],
                ['school_id' => self::ESCOLA_A2],
            ] as $change) {
                $this->denied($db, fn () => $update(['valid_until' => '2027-05-01', ...$change]), '23514');
            }
            $this->denied($db, fn () => $update(['valid_until' => '2027-03-31']), '23514');
            $this->assertSame(1, $update(['valid_until' => '2027-05-01']));
            $this->denied($db, fn () => $update(['valid_until' => null]), '23514');
            $this->denied($db, fn () => $update(['valid_until' => '2027-06-01']), '23514');
            $this->denied($db, fn () => $db->table(self::TABLE)->insert($this->newRow($row, [
                'valid_from' => '2027-04-30',
            ])), '23P01');

            $next = $this->newRow($row, ['valid_from' => '2027-05-01', 'state_code' => 5, 'source_code' => 4]);
            $db->table(self::TABLE)->insert($next);
            $atDate = fn (string $date) => $db->table(self::TABLE)->where('enrollment_id', $row['enrollment_id'])
                ->where('domain_code', $row['domain_code'])->where('valid_from', '<=', $date)
                ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $date))
                ->pluck('id')->all();
            $this->assertSame([], $atDate('2027-03-31'));
            $this->assertSame([$row['id']], $atDate('2027-04-01'));
            $this->assertSame([$row['id']], $atDate('2027-04-30'));
            $this->assertSame([$next['id']], $atDate('2027-05-01'));
            $this->assertSame(1, $db->table(self::TABLE)->where('id', $next['id'])->update(['valid_until' => '2027-05-01']));
            $this->assertSame([], $atDate('2027-05-01'));
            $replacement = $this->newRow($next, ['state_code' => 7, 'source_code' => 2]);
            $db->table(self::TABLE)->insert($replacement);
            $this->assertSame([$replacement['id']], $atDate('2027-05-01'));
            $this->assertSame(1, (int) $db->table(self::TABLE)->where('id', $row['id'])->value('state_code'));
        });
    }

    public function test_reversao_vazia_sem_backfill_e_reversao_com_dados_bloqueada(): void
    {
        $this->tenantTransaction(function (Connection $db): void {
            $migration = require database_path('migrations/tenant/2026_12_08_000084_create_special_education_state_versions.php');
            $schema = $db->getSchemaBuilder();
            [$row, , $student] = $this->fixture($db);
            $db->table('student_special_education')->insert(['student_id' => $student]);
            $before = $db->table('student_special_education')->where('student_id', $student)->first();
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $migration->down();
            $this->assertFalse($schema->hasTable(self::TABLE));
            foreach (['student_special_education', 'enrollment_class_allocations', 'enrollment_additional_participations', 'school_class_schedule_versions'] as $table) {
                $this->assertTrue($schema->hasTable($table));
            }
            $migration->up();
            $this->assertTrue($schema->hasTable(self::TABLE));
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertEquals($before, $db->table('student_special_education')->where('student_id', $student)->first());

            $db->table(self::TABLE)->insert($row);
            $this->denied($db, fn () => $migration->down(), '23514');
            $db->table(self::TABLE)->where('id', $row['id'])->update(['valid_until' => '2027-05-01']);
            $this->denied($db, fn () => $migration->down(), '23514');
            $this->assertTrue($schema->hasTable(self::TABLE));
            $this->assertSame(1, $db->table(self::TABLE)->count());
            $this->assertEquals($before, $db->table('student_special_education')->where('student_id', $student)->first());
        });
    }

    private function tenantTransaction(callable $callback): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($callback): void {
            $db = DB::connection('tenant');
            // Nenhuma fixture persiste após o teste, inclusive os ensaios DDL.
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
        $entry = (string) Str::uuid();
        $db->table('school_years')->insert([
            ['id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'planned'],
            ['id' => $otherYear, 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-17', 'status' => 'planned'],
        ]);
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício estado']);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-01',
        ]);

        return [[
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry,
            'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'domain_code' => 1, 'state_code' => 1, 'source_code' => 1,
            'valid_from' => '2027-04-01', 'valid_until' => null,
            'recorded_by' => $this->auditFixtureUser->id,
        ], $otherYear, $student];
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
