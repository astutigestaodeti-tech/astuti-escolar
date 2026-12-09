<?php

namespace Tests\Feature\Security;

use App\EducacaoEspecial\PlanoPedagogicoService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class PlanoPedagogicoPostgresProductionRolesTest extends TestCase
{
    public function test_papel_web_so_le_e_insere_colunas_autorizadas_antes_e_depois_de_reprovisionar(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL 17 descartável com papel web real.');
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
            // Conferir imediatamente após migration e após dois
            // reprovisionamentos, que inicialmente concedem DML geral.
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
        $table = PlanoPedagogicoService::TABLE;
        $rights = $db->selectOne(<<<'SQL'
            SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
            SQL, array_fill(0, 5, $table));
        $this->assertSame([1, 0, 0, 0, 0], [(int) $rights->reading, (int) $rights->inserting, (int) $rights->updating, (int) $rights->deleting, (int) $rights->truncating]);
        foreach ([
            'id', 'enrollment_id', 'school_id', 'school_year_id', 'kind', 'revision', 'previous_version_id', 'status',
            'valid_from', 'review_due_on', 'review_interval_days', 'barriers', 'accessibility_resources', 'objectives', 'strategies',
            'aee_teacher_participated', 'regular_teacher_participated', 'coordination_participated', 'family_informed', 'closed_on', 'recorded_by', 'recorded_at',
        ] as $column) {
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

    private function dml(Connection $db): void
    {
        $db->beginTransaction();
        try {
            $year = (string) Str::uuid();
            $school = (string) Str::uuid();
            $student = (string) Str::uuid();
            $entry = (string) Str::uuid();
            $db->table('school_years')->insertOrIgnore([
                'id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned',
            ]);
            $year = $db->table('school_years')->where('year', 2096)->value('id');
            $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício PEI']);
            $db->table('student_enrollments')->insert([
                'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                'status' => 'active', 'started_at' => '2096-02-01',
            ]);
            $draft = [
                'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                'kind' => 2, 'revision' => 1, 'previous_version_id' => null, 'status' => 'draft',
                'valid_from' => '2096-03-01', 'review_due_on' => '2096-03-31', 'review_interval_days' => 30,
                'barriers' => 'Ambiente com ruído', 'accessibility_resources' => 'Rotina visual',
                'objectives' => 'Comunicar escolhas', 'strategies' => 'Oferecer cartões para escolha',
                'aee_teacher_participated' => true, 'regular_teacher_participated' => false,
                'coordination_participated' => true, 'family_informed' => false,
                'closed_on' => null, 'recorded_by' => (string) Str::uuid(),
            ];
            $table = PlanoPedagogicoService::TABLE;
            $this->denied(fn () => $db->transaction(fn () => $db->table($table)->insert([...$draft, 'strategies' => 'CID F84.0'])), '23514');
            $this->assertTrue($db->table($table)->insert($draft));
            $old = $db->table($table)->where('id', $draft['id'])->sole();
            $active = [...$draft, 'id' => (string) Str::uuid(), 'revision' => 2, 'previous_version_id' => $draft['id'], 'status' => 'active'];
            $this->denied(fn () => $db->transaction(fn () => $db->table($table)->insert([...$active, 'objectives' => 'Outro objetivo fictício'])), '23514');
            $this->assertTrue($db->table($table)->insert($active));
            $this->assertEquals($old, $db->table($table)->where('id', $draft['id'])->sole());
            $this->denied(fn () => $db->transaction(fn () => $db->table($table)->insert([...$active, 'id' => (string) Str::uuid()])), '23514');
            $closed = [...$active, 'id' => (string) Str::uuid(), 'revision' => 3, 'previous_version_id' => $active['id'], 'status' => 'closed', 'closed_on' => '2096-03-05'];
            $this->assertTrue($db->table($table)->insert($closed));
            $this->assertSame(3, $db->table($table)->where('enrollment_id', $entry)->count());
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
