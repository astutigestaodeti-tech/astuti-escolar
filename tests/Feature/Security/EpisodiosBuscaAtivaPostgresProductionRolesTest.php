<?php

namespace Tests\Feature\Security;

use App\BuscaAtiva\EpisodiosBuscaAtivaService;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

final class EpisodiosBuscaAtivaPostgresProductionRolesTest extends TestCase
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
            EpisodiosBuscaAtivaService::TABLE => ['id', 'episode_id', 'enrollment_id', 'school_id', 'school_year_id', 'revision', 'previous_version_id', 'event_code', 'event_on', 'responsible_user_id', 'next_action_code', 'due_on', 'closure_code', 'recorded_by'],
        ] as $table => $columns) {
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                    CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                    CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                SQL, array_fill(0, 5, $table));
            $this->assertSame([1, 0, 0, 0, 0], [(int) $rights->reading, (int) $rights->inserting, (int) $rights->updating, (int) $rights->deleting, (int) $rights->truncating]);
            foreach ([...$columns, 'recorded_at', 'return_evidence'] as $column) {
                $r = $db->selectOne("SELECT CAST(has_column_privilege(current_user, ?, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_column_privilege(current_user, ?, ?, 'UPDATE') AS integer) AS updating", [$table, $column, $table, $column]);
                $this->assertSame(in_array($column, ['recorded_at', 'return_evidence'], true) ? 0 : 1, (int) $r->inserting);
                $this->assertSame(0, (int) $r->updating);
                $this->denied(fn () => $db->statement("UPDATE {$table} SET {$column} = NULL WHERE false"), '42501');
            }
            foreach ([
                "INSERT INTO {$table} (recorded_at) SELECT clock_timestamp() WHERE false",
                "INSERT INTO {$table} (return_evidence) SELECT NULL::jsonb WHERE false",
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
            // Não reutilizar anos de outras classes deste job compartilhado.
            $number = collect(range(2080, 2099))->first(fn (int $candidate): bool => $db->table('school_years')->where('year', $candidate)->exists() === false);
            $this->assertNotNull($number);
            $friday = (new \DateTimeImmutable($number.'-03-01'))->modify('next friday');
            $opening = $friday->format('Y-m-d');
            $deadline = $friday->modify('+1 day')->format('Y-m-d');
            $days = array_map(fn (int $offset): string => $friday->modify('+'.$offset.' days')->format('Y-m-d'), [3, 4, 5]);
            $returnDay = $days[2];
            $returnDeadline = $friday->modify('+6 days')->format('Y-m-d');
            $start = $number.'-02-01';
            $end = $number.'-12-17';
            $year = Str::uuid()->toString();
            $school = Str::uuid()->toString();
            $student = Str::uuid()->toString();
            $entry = Str::uuid()->toString();
            $actor = Str::uuid()->toString();
            $episode = Str::uuid()->toString();
            $db->table('school_years')->insert([
                'id' => $year, 'year' => $number, 'start_date' => $start, 'end_date' => $end, 'status' => 'active',
            ]);
            $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício busca ativa']);
            $db->table('student_enrollments')->insert([
                'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                'status' => 'active', 'started_at' => $start,
            ]);
            $row = [
                'id' => $episode, 'episode_id' => $episode, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                'revision' => 1, 'previous_version_id' => null, 'event_code' => 1, 'event_on' => $opening,
                'responsible_user_id' => $actor, 'next_action_code' => 1, 'due_on' => $deadline, 'closure_code' => null, 'recorded_by' => $actor,
            ];
            $this->assertTrue($db->table(EpisodiosBuscaAtivaService::TABLE)->insert($row));
            $another = Str::uuid()->toString();
            $this->denied(fn () => $db->transaction(fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$row, 'id' => $another, 'episode_id' => $another])), '23514');
            $class = Str::uuid()->toString();
            $db->table('school_classes')->insert([
                'id' => $class, 'school_id' => $school, 'school_year_id' => $year, 'name' => 'Turma fictícia',
                'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
            $db->table('enrollment_class_allocations')->insert([
                'id' => Str::uuid()->toString(), 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                'school_class_id' => $class, 'class_type' => 6, 'class_inep_stage_code' => 14, 'valid_from' => $start,
                'recorded_by' => $actor, 'recorded_at' => $start.' 10:00:00', 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
            ]);
            $db->table('school_calendar_days')->insert([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year, 'school_id' => $school,
                'date' => $opening, 'kind' => 'event', 'description' => 'Calendário fictício',
            ]);
            $contact = [...$row, 'id' => Str::uuid()->toString(), 'revision' => 2, 'previous_version_id' => $episode, 'event_code' => 2, 'next_action_code' => 2];
            $this->denied(fn () => $db->transaction(fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$contact, 'event_code' => 5])), '23514');
            $this->denied(fn () => $db->transaction(fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$contact, 'due_on' => $opening])), '23514');
            $this->assertTrue($db->table(EpisodiosBuscaAtivaService::TABLE)->insert($contact));
            $this->denied(fn () => $db->transaction(fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$contact, 'id' => Str::uuid()->toString()])), '23514');
            foreach ($days as $day) {
                $session = Str::uuid()->toString();
                $db->table('attendance_sessions')->insert([
                    'id' => $session, 'school_class_id' => $class, 'attendance_date' => $day,
                    'recorded_by' => $actor, 'recorded_at' => $day.' 10:00:00',
                ]);
                $db->table('attendance_marks')->insert([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session, 'student_id' => $student, 'status' => 'present',
                ]);
            }
            $returned = [...$contact, 'id' => Str::uuid()->toString(), 'revision' => 3, 'previous_version_id' => $contact['id'],
                'event_code' => 5, 'event_on' => $returnDay, 'next_action_code' => 7, 'due_on' => $returnDeadline];
            $this->assertTrue($db->table(EpisodiosBuscaAtivaService::TABLE)->insert($returned));
            $proof = json_decode($db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $returned['id'])->value('return_evidence'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($days, array_column($proof, 'day'));
            $close = [...$returned, 'id' => Str::uuid()->toString(), 'revision' => 4, 'previous_version_id' => $returned['id'],
                'event_code' => 6, 'next_action_code' => null, 'due_on' => null, 'closure_code' => 2];
            $this->denied(fn () => $db->transaction(fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert($close)), '23514');
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => $returnDay]);
            $this->assertTrue($db->table(EpisodiosBuscaAtivaService::TABLE)->insert($close));
            $this->assertNull($db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $close['id'])->value('return_evidence'));
            $this->assertSame(4, $db->table(EpisodiosBuscaAtivaService::TABLE)->where('episode_id', $episode)->count());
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
