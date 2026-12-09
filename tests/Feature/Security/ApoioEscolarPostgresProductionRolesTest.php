<?php

namespace Tests\Feature\Security;

use App\EducacaoEspecial\ApoioEscolarService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class ApoioEscolarPostgresProductionRolesTest extends TestCase
{
    public function test_papel_web_imutavel_antes_e_depois_do_reprovisionamento(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\A[a-z0-9_]+_test\z/D', $name)
            || ! preg_match('/\A[a-z0-9_]+_test\z/D', $platform['database']) || $name === $platform['database']) {
            throw new RuntimeException('Bancos de testes devem ser distintos e descartáveis.');
        }
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => $platform['host'], 'port' => $platform['port'],
            'database' => $name, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        $web = array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]);
        $connect = function (array $configuration): Connection {
            config()->set('database.connections.tenant', $configuration);
            DB::purge('tenant');

            return DB::connection('tenant');
        };
        $connect($migration);
        try {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
            for ($round = 0; $round < 3; $round++) {
                if ($round > 0) {
                    $connect($migration);
                    $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
                }
                $db = $connect($web);
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
                $this->privileges($db);
                $this->dml($db);
            }
        } finally {
            $connect($migration);
            DB::purge('tenant');
        }
    }

    private function privileges(Connection $db): void
    {
        foreach ([
            ApoioEscolarService::NEEDS => ['id', 'enrollment_id', 'school_id', 'school_year_id', 'function_code', 'valid_from', 'valid_until', 'recorded_by'],
            ApoioEscolarService::DECISIONS => ['id', 'need_id', 'revision', 'previous_version_id', 'decision_code', 'effective_on', 'recorded_by'],
            ApoioEscolarService::ASSIGNMENTS => ['id', 'need_id', 'decision_id', 'revision', 'previous_version_id', 'staff_member_id', 'valid_from', 'valid_until', 'recorded_by'],
            ApoioEscolarService::ABSENCES => ['id', 'assignment_id', 'staff_member_id', 'school_id', 'absent_on', 'recorded_by'],
            ApoioEscolarService::SUBSTITUTIONS => ['id', 'assignment_id', 'absence_id', 'substitute_staff_member_id', 'service_on', 'revision', 'previous_version_id', 'recorded_by'],
        ] as $table => $columns) {
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                    CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                    CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                SQL, array_fill(0, 5, $table));
            $this->assertSame([1, 0, 0, 0, 0], [(int) $rights->reading, (int) $rights->inserting, (int) $rights->updating, (int) $rights->deleting, (int) $rights->truncating]);
            foreach ([...$columns, 'recorded_at'] as $column) {
                $r = $db->selectOne("SELECT CAST(has_column_privilege(current_user, ?, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_column_privilege(current_user, ?, ?, 'UPDATE') AS integer) AS updating", [$table, $column, $table, $column]);
                $this->assertSame($column === 'recorded_at' ? 0 : 1, (int) $r->inserting);
                $this->assertSame(0, (int) $r->updating);
                $this->denied(fn () => $db->statement("UPDATE {$table} SET {$column} = NULL WHERE false"), '42501');
            }
            foreach ([
                "INSERT INTO {$table} (recorded_at) SELECT clock_timestamp() WHERE false",
                "DELETE FROM {$table} WHERE false",
                "TRUNCATE TABLE {$table}",
                "ALTER TABLE {$table} DISABLE TRIGGER ALL",
            ] as $sql) {
                $this->denied(fn () => $db->statement($sql), '42501');
            }
        }
    }

    private function dml(Connection $db): void
    {
        $db->beginTransaction();
        try {
            $year = Str::uuid()->toString();
            $school = Str::uuid()->toString();
            $student = Str::uuid()->toString();
            $entry = Str::uuid()->toString();
            $actor = Str::uuid()->toString();
            $staff = Str::uuid()->toString();
            $replacement = Str::uuid()->toString();
            $db->table('school_years')->insertOrIgnore([
                'id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned',
            ]);
            $year = $db->table('school_years')->where('year', 2096)->value('id');
            $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício apoio']);
            $db->table('student_enrollments')->insert([
                'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                'status' => 'active', 'started_at' => '2096-02-01',
            ]);
            foreach ([$staff, $replacement] as $id) {
                $db->table('staff_members')->insert([
                    'id' => $id, 'school_id' => $school, 'full_name' => 'Profissional fictício '.Str::random(8),
                    'role' => 'assistant', 'status' => 'active',
                ]);
            }
            $need = [
                'id' => Str::uuid()->toString(), 'enrollment_id' => $entry, 'school_id' => $school,
                'school_year_id' => $year, 'function_code' => 1, 'valid_from' => '2096-03-01',
                'valid_until' => '2096-06-01', 'recorded_by' => $actor,
            ];
            $this->assertTrue($db->table(ApoioEscolarService::NEEDS)->insert($need));
            $decision = [
                'id' => Str::uuid()->toString(), 'need_id' => $need['id'], 'revision' => 1,
                'previous_version_id' => null, 'decision_code' => 2, 'effective_on' => '2096-03-01', 'recorded_by' => $actor,
            ];
            $this->assertTrue($db->table(ApoioEscolarService::DECISIONS)->insert($decision));
            $this->denied(fn () => $db->transaction(fn () => $db->table(ApoioEscolarService::DECISIONS)->insert([...$decision, 'id' => Str::uuid()->toString()])), '23514');
            $assignment = [
                'id' => Str::uuid()->toString(), 'need_id' => $need['id'], 'decision_id' => $decision['id'],
                'revision' => 1, 'previous_version_id' => null, 'staff_member_id' => $staff,
                'valid_from' => '2096-03-01', 'valid_until' => '2096-06-01', 'recorded_by' => $actor,
            ];
            $this->assertTrue($db->table(ApoioEscolarService::ASSIGNMENTS)->insert($assignment));
            $absence = [
                'id' => Str::uuid()->toString(), 'assignment_id' => $assignment['id'],
                'staff_member_id' => $staff, 'school_id' => $school, 'absent_on' => '2096-03-05', 'recorded_by' => $actor,
            ];
            $this->assertTrue($db->table(ApoioEscolarService::ABSENCES)->insert($absence));
            $substitute = [
                'id' => Str::uuid()->toString(), 'assignment_id' => $assignment['id'], 'absence_id' => $absence['id'],
                'substitute_staff_member_id' => $replacement, 'service_on' => '2096-03-05', 'revision' => 1,
                'previous_version_id' => null, 'recorded_by' => $actor,
            ];
            $this->denied(fn () => $db->transaction(fn () => $db->table(ApoioEscolarService::SUBSTITUTIONS)->insert([...$substitute, 'service_on' => '2096-03-06'])), '23514');
            $this->assertTrue($db->table(ApoioEscolarService::SUBSTITUTIONS)->insert($substitute));
            $this->assertSame($replacement, $db->table(ApoioEscolarService::SUBSTITUTIONS)->where('id', $substitute['id'])->value('substitute_staff_member_id'));
        } finally {
            $db->rollBack();
        }
    }

    private function denied(callable $operation, string $state): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita pelo papel web.');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->getCode());
        }
    }
}
