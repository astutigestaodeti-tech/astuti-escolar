<?php

namespace Tests\Feature\Academics;

use App\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class ObservacaoAlfabetizacaoSchemaTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = 'literacy_rubric_versions';

    private const LEVELS = 'literacy_rubric_levels';

    private const OBSERVATIONS = 'literacy_observation_versions';

    public function test_escopo_datas_dominios_e_revisao_sem_sobrescrever_original(): void
    {
        $this->tenant(function (Connection $db): void {
            $row = $this->fixture($db);
            $legacy = $db->table('literacy_assessments')->sole();
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert($row), '23514');
            $this->publish($db, $row['rubric_version_id']);
            foreach ([
                ['school_id' => self::ESCOLA_A2],
                ['academic_period_id' => (string) Str::uuid()],
                ['school_class_id' => (string) Str::uuid()],
                ['term' => 2],
                ['writing_level_code' => 2],
                ['reading_level_code' => 1],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$row, ...$change]), '23503');
            }
            foreach ([
                ['observed_on' => '2002-01-01'],
                ['observed_on' => '2003-12-31'],
                ['observed_on' => 'infinity'],
                ['revision_reason_code' => 1],
                ['revision' => 0],
                ['observation_id' => (string) Str::uuid()],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$row, ...$change]), '23514');
            }
            $db->table(self::OBSERVATIONS)->insert([...$row, 'recorded_at' => '2000-01-01 00:00:00+00']);
            $original = $db->table(self::OBSERVATIONS)->sole();
            $this->assertSame('2003-02-15', $original->observed_on);
            $this->assertNotSame('2000', substr($original->recorded_at, 0, 4));
            $this->assertSame(0, (int) $original->reading_level_code);
            $other = (string) Str::uuid();
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$row, 'id' => $other, 'observation_id' => $other]), '23505');

            $revision = $this->revision($row);
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'revision_reason_code' => null]), '23514');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'revision_reason_code' => 5]), '23514');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'revision' => 3]), '23514');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'previous_version_id' => (string) Str::uuid()]), '23503');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'observation_id' => (string) Str::uuid()]), '23514');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'rubric_version_id' => (string) Str::uuid()]), '23514');
            $db->table(self::OBSERVATIONS)->insert($revision);
            $this->assertSame(2, $db->table(self::OBSERVATIONS)->count());
            $this->assertEquals($original, $db->table(self::OBSERVATIONS)->where('id', $row['id'])->sole());
            $this->assertSame(2, (int) $db->table(self::OBSERVATIONS)->where('id', $revision['id'])->sole()->reading_level_code);
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert([...$revision, 'id' => (string) Str::uuid()]), '23505');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->where('id', $row['id'])->update(['writing_level_code' => 0]), '23514');
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->where('id', $row['id'])->delete(), '23514');
            $this->assertEquals($legacy, $db->table('literacy_assessments')->sole());
            $migration = require database_path('migrations/tenant/2026_12_09_000087_create_literacy_observations.php');
            $this->denied($db, fn () => $migration->down(), '23514');
        });
    }

    public function test_nao_observado_explicito_alocacao_e_fechamentos(): void
    {
        $this->tenant(function (Connection $db): void {
            $row = $this->fixture($db);
            $this->publish($db, $row['rubric_version_id']);
            $db->table('enrollment_class_allocations')->where('enrollment_id', $row['enrollment_id'])->update(['valid_until' => '2003-02-01']);
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert($row), '23514');
            $db->table('enrollment_class_allocations')->insert($this->allocation($row, '2003-02-01'));
            $db->table('school_years')->where('id', $row['school_year_id'])->update(['status' => 'planned']);
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert($row), '23514');
            $db->table('school_years')->where('id', $row['school_year_id'])->update(['status' => 'active']);
            $db->table('academic_periods')->where('id', $row['academic_period_id'])->update([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
            ]);
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert($row), '23514');
            $db->table('academic_periods')->where('id', $row['academic_period_id'])->update([
                'closed_at' => null, 'closed_by' => null, 'close_reason' => null,
            ]);
            $db->table(self::OBSERVATIONS)->insert([...$row, 'writing_level_code' => 0, 'reading_level_code' => 0]);
            $this->assertSame(0, (int) $db->table(self::OBSERVATIONS)->sole()->writing_level_code);
            $this->assertSame(0, (int) $db->table(self::OBSERVATIONS)->sole()->reading_level_code);
            $db->table('class_year_closures')->where('school_class_id', $row['school_class_id'])->update([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
            ]);
            $this->denied($db, fn () => $db->table(self::OBSERVATIONS)->insert($this->revision($row)), '23514');
            $this->assertSame(1, $db->table(self::OBSERVATIONS)->count());
        });
    }

    public function test_duas_conexoes_impedem_ramificacao_da_revisao(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            foreach ([self::OBSERVATIONS, self::VERSIONS, self::LEVELS] as $table) {
                $this->assertSame(0, $db->table($table)->count());
            }
            config()->set('database.connections.literacy_concurrent', $db->getConfig());
            DB::purge('literacy_concurrent');
            $second = DB::connection('literacy_concurrent');
            try {
                $second->statement("SET lock_timeout = '150ms'");
                $row = $db->transaction(function () use ($db): array {
                    $row = $this->fixture($db);
                    $this->publish($db, $row['rubric_version_id']);
                    $db->table(self::OBSERVATIONS)->insert($row);

                    return $row;
                });
                $revision = $this->revision($row);
                $other = [...$revision, 'id' => (string) Str::uuid(), 'reading_level_code' => 0];
                $db->beginTransaction();
                $db->table(self::OBSERVATIONS)->insert($revision);
                $this->denied($second, fn () => $second->table(self::OBSERVATIONS)->insert($other), '55P03');
                $db->commit();
                $this->denied($second, fn () => $second->table(self::OBSERVATIONS)->insert($other), '23505');
                $this->assertSame(2, $db->table(self::OBSERVATIONS)->count());
                $this->assertSame($revision['id'], $db->table(self::OBSERVATIONS)->where('revision', 2)->sole()->id);
            } finally {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('literacy_concurrent');
                // Somente fixtures das bases descartáveis verificadas no setUp.
                $db->statement('TRUNCATE TABLE literacy_observation_versions, literacy_rubric_levels, literacy_rubric_versions');
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    private function fixture(Connection $db): array
    {
        $actor = $this->auditFixtureUser->id;
        $year = (string) Str::uuid();
        $class = (string) Str::uuid();
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $rubric = (string) Str::uuid();
        $id = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2003, 'start_date' => '2003-02-01', 'end_date' => '2003-12-15', 'status' => 'active',
        ]);
        $period = $db->table('academic_periods')->where('school_year_id', $year)->where('kind', 'bimestre')->where('number', 1)->sole()->id;
        $db->table('school_classes')->insert([
            'id' => $class, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício']);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'school_class_id' => $class, 'status' => 'active', 'started_at' => '2003-02-01',
        ]);
        $row = [
            'id' => $id, 'observation_id' => $id, 'revision' => 1, 'enrollment_id' => $entry,
            'school_id' => self::ESCOLA_A1, 'school_year_id' => $year, 'school_class_id' => $class,
            'academic_period_id' => $period, 'term' => 1, 'rubric_version_id' => $rubric,
            'observed_on' => '2003-02-15', 'writing_level_code' => 1, 'reading_level_code' => 0,
            'recorded_by' => $actor,
        ];
        $db->table('enrollment_class_allocations')->insert($this->allocation($row, '2003-02-01'));
        $db->table('literacy_assessments')->insert([
            'id' => (string) Str::uuid(), 'student_enrollment_id' => $entry, 'school_class_id' => $class,
            'term' => 1, 'writing' => 'alphabetic', 'reading' => 'words', 'recorded_by' => $actor, 'updated_by' => $actor,
        ]);
        $db->table(self::VERSIONS)->insert(['id' => $rubric, 'version' => 1, 'created_by' => $actor]);
        foreach ([1 => 1, 2 => 2] as $domain => $code) {
            foreach ([0, $code] as $level) {
                $db->table(self::LEVELS)->insert([
                    'rubric_version_id' => $rubric, 'domain_code' => $domain, 'level_code' => $level,
                    'label' => $level === 0 ? 'Não observado' : 'Nível fictício', 'description' => 'Critério fictício',
                ]);
            }
        }

        return $row;
    }

    private function allocation(array $row, string $start): array
    {
        return [
            'id' => (string) Str::uuid(), 'enrollment_id' => $row['enrollment_id'], 'school_id' => $row['school_id'],
            'school_year_id' => $row['school_year_id'], 'school_class_id' => $row['school_class_id'],
            'class_type' => 6, 'class_inep_stage_code' => 14, 'valid_from' => $start,
            'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(), 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
        ];
    }

    private function publish(Connection $db, string $rubric): void
    {
        $db->table(self::VERSIONS)->where('id', $rubric)->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);
    }

    private function revision(array $row): array
    {
        return [...$row, 'id' => (string) Str::uuid(), 'revision' => 2, 'previous_version_id' => $row['id'],
            'reading_level_code' => 2, 'revision_reason_code' => 1];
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

    private function denied(Connection $db, callable $operation, string $state): void
    {
        try {
            $db->transaction($operation);
            $this->fail('Operação incompatível aceita.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }
}
