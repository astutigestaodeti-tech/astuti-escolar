<?php

namespace Tests\Feature\Security;

use App\EducacaoEspecial\SessoesAeeService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class SessoesAeePostgresProductionRolesTest extends TestCase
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
            SessoesAeeService::OFFERS => ['id', 'offer_id', 'enrollment_id', 'school_id', 'school_year_id', 'revision', 'previous_version_id', 'active', 'staff_member_id', 'function_code', 'space_code', 'weekday', 'start_minute', 'end_minute', 'valid_from', 'valid_until', 'recorded_by'],
            SessoesAeeService::SESSIONS => ['id', 'offer_version_id', 'offer_id', 'session_on', 'revision', 'previous_version_id', 'outcome_code', 'cancellation_code', 'presence_code', 'pedagogical_note', 'recorded_by'],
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
            $teacher = Str::uuid()->toString();
            $offerId = Str::uuid()->toString();
            $db->table('school_years')->insertOrIgnore([
                'id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned',
            ]);
            $year = $db->table('school_years')->where('year', 2096)->value('id');
            $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício AEE']);
            $db->table('student_enrollments')->insert([
                'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                'status' => 'active', 'started_at' => '2096-02-01',
            ]);
            $db->table('staff_members')->insert([
                'id' => $teacher, 'school_id' => $school, 'full_name' => 'Professor fictício AEE',
                'role' => 'teacher', 'status' => 'active',
            ]);
            $offer = [
                'id' => $offerId, 'offer_id' => $offerId, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                'revision' => 1, 'previous_version_id' => null, 'active' => true, 'staff_member_id' => $teacher,
                'function_code' => 1, 'space_code' => 1, 'weekday' => (int) (new \DateTimeImmutable('2096-03-05'))->format('N'),
                'start_minute' => 480, 'end_minute' => 540, 'valid_from' => '2096-03-01', 'valid_until' => '2096-06-01', 'recorded_by' => $actor,
            ];
            $this->assertTrue($db->table(SessoesAeeService::OFFERS)->insert($offer));
            $session = [
                'id' => Str::uuid()->toString(), 'offer_version_id' => $offerId, 'offer_id' => $offerId, 'session_on' => '2096-03-05',
                'revision' => 1, 'previous_version_id' => null, 'outcome_code' => 1, 'cancellation_code' => null,
                'presence_code' => 1, 'pedagogical_note' => 'Leu de 5 a 10 palavras.', 'recorded_by' => $actor,
            ];
            $this->denied(fn () => $db->transaction(fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'pedagogical_note' => 'F84.0'])), '23514');
            $this->denied(fn () => $db->transaction(fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'presence_code' => null])), '23514');
            $this->assertTrue($db->table(SessoesAeeService::SESSIONS)->insert($session));
            $this->denied(fn () => $db->transaction(fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'id' => Str::uuid()->toString()])), '23514');
            $this->denied(fn () => $db->transaction(fn () => $db->table(SessoesAeeService::OFFERS)->insert([...$offer,
                'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $offerId,
            ])), '23514');
            $this->assertTrue($db->table(SessoesAeeService::SESSIONS)->insert([...$session,
                'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $session['id'],
                'outcome_code' => 2, 'cancellation_code' => 3, 'presence_code' => null, 'pedagogical_note' => null,
            ]));
            $this->assertSame(2, $db->table(SessoesAeeService::SESSIONS)->where('offer_id', $offerId)->count());
            $this->assertSame(1, (int) $db->table(SessoesAeeService::SESSIONS)->where('id', $session['id'])->value('presence_code'));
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
