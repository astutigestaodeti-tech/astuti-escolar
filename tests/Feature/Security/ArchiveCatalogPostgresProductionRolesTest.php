<?php

namespace Tests\Feature\Security;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ArchiveCatalogPostgresProductionRolesTest extends TestCase
{
    public function test_papel_restrito_do_acervo_apos_migration_e_reprovisionamento(): void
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
        $application = array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        try {
            $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
            $this->verifyRights($application);
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
            $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
            $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
            $this->verifyRights($application);
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    private function verifyRights(array $application): void
    {
        config()->set('database.connections.tenant', $application);
        DB::purge('tenant');
        $db = DB::connection('tenant');
        $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
        $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
        foreach (['archive_documents', 'archive_originals', 'archive_document_versions'] as $table) {
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                    CAST(has_column_privilege(current_user, ?, 'status', 'UPDATE') AS integer) AS changing_status,
                    CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                    CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                SQL, array_fill(0, 6, $table));
            $this->assertSame([1, 1, 0, 1, 0, 0], [
                (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                (int) $rights->changing_status, (int) $rights->deleting, (int) $rights->truncating,
            ]);
            $columns = $db->select(<<<'SQL'
                SELECT column_name, CAST(has_column_privilege(current_user, table_name, column_name, 'UPDATE') AS integer) AS can_update
                FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ?
                SQL, [$table]);
            $this->assertNotEmpty($columns);
            foreach ($columns as $column) {
                $this->assertSame($column->column_name === 'status' ? 1 : 0, (int) $column->can_update);
            }
            foreach ([
                "DELETE FROM {$table} WHERE false",
                "TRUNCATE TABLE {$table}",
                "UPDATE {$table} SET school_id = school_id WHERE false",
                "ALTER TABLE {$table} DISABLE TRIGGER ALL",
            ] as $sql) {
                $this->denied(fn () => $db->statement($sql), '42501');
            }
        }

        // Transação revertida ao fim: não deixar objetos de teste persistentes.
        $db->beginTransaction();
        try {
            $year = (string) Str::uuid();
            $school = (string) Str::uuid();
            $student = (string) Str::uuid();
            $entry = (string) Str::uuid();
            $document = (string) Str::uuid();
            $original = (string) Str::uuid();
            $version = (string) Str::uuid();
            $actor = (string) Str::uuid();
            $db->table('school_years')->insertOrIgnore(['id' => $year, 'year' => 2097, 'start_date' => '2097-02-01', 'end_date' => '2097-12-17', 'status' => 'planned']);
            $year = $db->table('school_years')->where('year', 2097)->value('id');
            $db->table('schools')->insert(['id' => $school, 'name' => 'Escola Fictícia Acervo', 'status' => 'active']);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Estudante Fictício Acervo']);
            $db->table('student_enrollments')->insert(['id' => $entry, 'student_id' => $student,
                'school_id' => $school, 'school_year_id' => $year, 'status' => 'active', 'started_at' => '2097-02-01']);
            $scope = ['school_id' => $school, 'student_id' => $student];
            $db->table('archive_documents')->insert(['id' => $document, ...$scope, 'custody_enrollment_id' => $entry,
                'school_year_id' => $year, 'source_type' => 'physical_scan', 'recorded_at' => now(), 'recorded_by' => $actor]);
            $db->table('archive_originals')->insert(['id' => $original, ...$scope, 'document_id' => $document,
                'storage_key' => (string) Str::uuid(), 'sha256' => str_repeat('a', 64), 'size_bytes' => 100,
                'mime_type' => 'application/pdf', 'received_at' => now()]);
            $db->table('archive_document_versions')->insert(['id' => $version, ...$scope, 'document_id' => $document,
                'original_id' => $original, 'version_number' => 1, 'received_at' => now(), 'received_by' => $actor, 'source_type' => 'physical_scan']);
            $this->assertSame(1, $db->table('archive_originals')->where('id', $original)->update(['status' => 'available']));
            $this->assertSame(1, $db->table('archive_document_versions')->where('id', $version)->update(['status' => 'confirmed']));
            $this->assertSame(1, $db->table('archive_documents')->where('id', $document)->update(['status' => 'archived']));
            $this->assertSame('confirmed', $db->table('archive_document_versions')->where('id', $version)->value('status'));
            $this->denied(fn () => $db->transaction(fn () => $db->table('archive_document_versions')->where('id', $version)->update(['status' => 'superseded'])), '23514');
            $this->denied(fn () => $db->transaction(fn () => $db->table('archive_originals')->where('id', $original)->update(['sha256' => str_repeat('b', 64)])), '42501');
        } finally {
            $db->rollBack();
        }
    }

    private function denied(callable $operation, string $state): void
    {
        try {
            $operation();
            $this->fail('Operação indevida aceita pelo papel web.');
        } catch (QueryException $exception) {
            $this->assertSame($state, $exception->getCode());
        }
    }
}
