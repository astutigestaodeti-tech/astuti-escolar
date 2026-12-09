<?php

namespace Tests\Feature\Security;

use App\Academics\EnrollmentAllocationHistory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class EnrollmentAllocationsPostgresProductionRolesTest extends TestCase
{
    public function test_atribuicao_nutricionista_e_base_documental_restritas_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            foreach ([
                'pnae_nutritionist_assignments' => [
                    'id', 'user_id', 'assignment_type', 'crn_region', 'crn_number', 'credential_number',
                    'credential_valid_until', 'designation_reference', 'direct_individual_employment',
                    'valid_from', 'recorded_by', 'recorded_at', 'creation_xact', 'creation_transaction_at',
                ],
                'pnae_nutritionist_assignment_schools' => ['assignment_id', 'school_id'],
            ] as $table => $columns) {
                $rights = $db->selectOne(<<<'SQL'
                    SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                        CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                        CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                        CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                        CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                    SQL, array_fill(0, 5, $table));
                $this->assertSame([1, 1, 0, 0, 0], [
                    (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                    (int) $rights->deleting, (int) $rights->truncating,
                ]);
                foreach ($columns as $column) {
                    $this->denied(fn () => $db->statement("UPDATE {$table} SET {$column} = NULL WHERE false"), '42501');
                }
                foreach ([
                    "DELETE FROM {$table} WHERE false",
                    "TRUNCATE TABLE {$table}",
                    "ALTER TABLE {$table} DISABLE TRIGGER ALL",
                ] as $sql) {
                    $this->denied(fn () => $db->statement($sql), '42501');
                }
            }
            $this->assertTrue($db->statement('UPDATE pnae_nutritionist_assignments SET valid_until = NULL WHERE false'));
            foreach (['status', 'valid_until', 'confirmed_by', 'confirmed_at', 'confirmation_basis', 'confirmation_document_date'] as $column) {
                $this->assertTrue($db->statement("UPDATE student_meal_orientations SET {$column} = NULL WHERE false"));
            }
            foreach (['enrollment_id', 'reason_code', 'recorded_by', 'creation_xact'] as $column) {
                $this->denied(fn () => $db->statement("UPDATE student_meal_orientations SET {$column} = NULL WHERE false"), '42501');
            }

            $db->beginTransaction();
            try {
                $school = (string) Str::uuid();
                $id = (string) Str::uuid();
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $row = [
                    'id' => $id, 'user_id' => (string) Str::uuid(), 'assignment_type' => 2,
                    'crn_region' => 8, 'crn_number' => '900001', 'credential_number' => 'DQT-900001',
                    'credential_valid_until' => '2096-12-31', 'designation_reference' => 'Portaria fictícia 001',
                    'direct_individual_employment' => false, 'valid_from' => '2096-04-01',
                    'recorded_by' => (string) Str::uuid(),
                ];
                $this->assertTrue($db->table('pnae_nutritionist_assignments')->insert($row));
                $this->assertTrue($db->table('pnae_nutritionist_assignment_schools')->insert(['assignment_id' => $id, 'school_id' => $school]));
                $this->assertSame(1, $db->table('pnae_nutritionist_assignments')->where('id', $id)->update(['valid_until' => '2096-05-01']));
                $this->denied(fn () => $db->transaction(fn () => $db->table('pnae_nutritionist_assignments')->where('id', $id)->update(['valid_until' => null])), '23514');
                $this->denied(fn () => $db->transaction(fn () => $db->table('pnae_nutritionist_assignment_schools')->insert(['assignment_id' => $id, 'school_id' => $school])), '23514');
                $this->assertSame(1, $db->table('pnae_nutritionist_assignment_schools')->where('assignment_id', $id)->count());
            } finally {
                $db->rollBack();
            }
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_estados_educacao_especial_restritos_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, 'student_special_education_state_versions', 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, 'student_special_education_state_versions', 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, 'student_special_education_state_versions', 'UPDATE') AS integer) AS updating,
                    CAST(has_table_privilege(current_user, 'student_special_education_state_versions', 'DELETE') AS integer) AS deleting,
                    CAST(has_table_privilege(current_user, 'student_special_education_state_versions', 'TRUNCATE') AS integer) AS truncating,
                    CAST(has_column_privilege(current_user, 'student_special_education_state_versions', 'valid_until', 'UPDATE') AS integer) AS closing
                SQL);
            $this->assertSame([1, 1, 0, 0, 0, 1], [
                (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                (int) $rights->deleting, (int) $rights->truncating, (int) $rights->closing,
            ]);
            foreach ([
                'id', 'enrollment_id', 'school_id', 'school_year_id', 'domain_code', 'state_code',
                'source_code', 'valid_from', 'recorded_by', 'recorded_at',
            ] as $column) {
                $this->denied(fn () => $db->statement("UPDATE student_special_education_state_versions SET {$column} = NULL WHERE false"), '42501');
            }
            foreach ([
                'DELETE FROM student_special_education_state_versions WHERE false',
                'TRUNCATE TABLE student_special_education_state_versions',
                'ALTER TABLE student_special_education_state_versions DISABLE TRIGGER ALL',
            ] as $sql) {
                $this->denied(fn () => $db->statement($sql), '42501');
            }
            $db->beginTransaction();
            try {
                $year = (string) Str::uuid();
                $school = (string) Str::uuid();
                $student = (string) Str::uuid();
                $entry = (string) Str::uuid();
                $id = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore([
                    'id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned',
                ]);
                $year = $db->table('school_years')->where('year', 2096)->value('id');
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício estado']);
                $db->table('student_enrollments')->insert([
                    'id' => $entry, 'student_id' => $student, 'school_id' => $school,
                    'school_year_id' => $year, 'status' => 'active', 'started_at' => '2096-02-01',
                ]);
                $row = [
                    'id' => $id, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                    'domain_code' => 1, 'state_code' => 1, 'source_code' => 1,
                    'valid_from' => '2096-04-01', 'recorded_by' => (string) Str::uuid(),
                ];
                $this->assertTrue($db->table('student_special_education_state_versions')->insert($row));
                $this->assertSame(1, $db->table('student_special_education_state_versions')->where('id', $id)->update([
                    'valid_until' => '2096-05-01',
                ]));
                $this->denied(fn () => $db->transaction(fn () => $db->table('student_special_education_state_versions')->where('id', $id)->update([
                    'valid_until' => null,
                ])), '23514');
                $this->assertTrue($db->table('student_special_education_state_versions')->insert([
                    ...$row, 'id' => (string) Str::uuid(), 'state_code' => 5, 'source_code' => 4, 'valid_from' => '2096-05-01',
                ]));
            } finally {
                $db->rollBack();
            }
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_papel_web_fecha_somente_valid_until_mesmo_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, 'enrollment_class_allocations', 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, 'enrollment_class_allocations', 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, 'enrollment_class_allocations', 'UPDATE') AS integer) AS updating,
                    CAST(has_column_privilege(current_user, 'enrollment_class_allocations', 'valid_until', 'UPDATE') AS integer) AS closing
                SQL);
            $this->assertSame([1, 1, 0, 1], [(int) $rights->reading, (int) $rights->inserting, (int) $rights->updating, (int) $rights->closing]);
            foreach ([
                'DELETE FROM enrollment_class_allocations WHERE false',
                'TRUNCATE TABLE enrollment_class_allocations',
                'UPDATE enrollment_class_allocations SET inep_stage_code = 14 WHERE false',
                'ALTER TABLE enrollment_class_allocations DISABLE TRIGGER ALL',
            ] as $sql) {
                $this->denied(fn () => $db->statement($sql), '42501');
            }

            $db->transaction(function () use ($db): void {
                $year = (string) Str::uuid();
                $school = (string) Str::uuid();
                $student = (string) Str::uuid();
                $entry = (string) Str::uuid();
                $id = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore(['id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned']);
                $year = $db->table('school_years')->where('year', 2096)->value('id');
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício alocação']);
                $db->table('student_enrollments')->insert(['id' => $entry, 'student_id' => $student,
                    'school_id' => $school, 'school_year_id' => $year, 'status' => 'active', 'started_at' => '2096-02-01']);
                $db->table(EnrollmentAllocationHistory::TABLE)->insert(['id' => $id, 'enrollment_id' => $entry,
                    'school_id' => $school, 'school_year_id' => $year, 'valid_from' => '2096-03-01', 'recorded_at' => now(),
                    'recorded_by' => (string) Str::uuid(), 'source' => 'ingresso', 'reason' => 'Fixture fictícia']);
                $this->assertSame(1, $db->table(EnrollmentAllocationHistory::TABLE)->where('id', $id)->update(['valid_until' => '2096-04-01']));
                $this->denied(fn () => $db->transaction(fn () => $db->table(EnrollmentAllocationHistory::TABLE)->where('id', $id)->update(['valid_until' => null])), '23514');
                $this->denied(fn () => $db->transaction(fn () => $db->table(EnrollmentAllocationHistory::TABLE)->where('id', $id)->update(['valid_until' => '2096-05-01'])), '23514');
                $this->assertSame('2096-04-01', $db->table(EnrollmentAllocationHistory::TABLE)->where('id', $id)->value('valid_until'));
            });
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_participacao_adicional_restrita_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            $rights = $db->selectOne(<<<'SQL'
                SELECT CAST(has_table_privilege(current_user, 'enrollment_additional_participations', 'SELECT') AS integer) AS reading,
                    CAST(has_table_privilege(current_user, 'enrollment_additional_participations', 'INSERT') AS integer) AS inserting,
                    CAST(has_table_privilege(current_user, 'enrollment_additional_participations', 'UPDATE') AS integer) AS updating,
                    CAST(has_table_privilege(current_user, 'enrollment_additional_participations', 'DELETE') AS integer) AS deleting,
                    CAST(has_table_privilege(current_user, 'enrollment_additional_participations', 'TRUNCATE') AS integer) AS truncating,
                    CAST(has_column_privilege(current_user, 'enrollment_additional_participations', 'valid_until', 'UPDATE') AS integer) AS closing
                SQL);
            $this->assertSame([1, 1, 0, 0, 0, 1], [
                (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                (int) $rights->deleting, (int) $rights->truncating, (int) $rights->closing,
            ]);
            foreach ([
                'id', 'enrollment_id', 'school_id', 'offering_school_id', 'school_year_id',
                'school_class_id', 'class_type', 'valid_from', 'recorded_by', 'recorded_at',
            ] as $column) {
                $this->denied(fn () => $db->statement("UPDATE enrollment_additional_participations SET {$column} = NULL WHERE false"), '42501');
            }
            foreach ([
                'DELETE FROM enrollment_additional_participations WHERE false',
                'TRUNCATE TABLE enrollment_additional_participations',
                'ALTER TABLE enrollment_additional_participations DISABLE TRIGGER ALL',
            ] as $sql) {
                $this->denied(fn () => $db->statement($sql), '42501');
            }
            $this->assertTrue($db->statement('UPDATE enrollment_additional_participations SET valid_until = NULL WHERE false'));
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_historico_jornada_restrito_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            foreach ([
                'school_class_schedule_versions' => [
                    'id', 'school_class_id', 'school_id', 'school_year_id', 'mediation', 'alternance',
                    'valid_from', 'recorded_by', 'recorded_at', 'reason', 'creation_xact', 'creation_transaction_at',
                ],
                'school_class_schedule_intervals' => ['version_id', 'school_class_id', 'weekday', 'start_minute', 'end_minute'],
            ] as $table => $columns) {
                $rights = $db->selectOne(<<<'SQL'
                    SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                        CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                        CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                        CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                        CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                    SQL, array_fill(0, 5, $table));
                $this->assertSame([1, 1, 0, 0, 0], [
                    (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                    (int) $rights->deleting, (int) $rights->truncating,
                ]);
                foreach ($columns as $column) {
                    $this->denied(fn () => $db->statement("UPDATE {$table} SET {$column} = NULL WHERE false"), '42501');
                }
                foreach ([
                    "DELETE FROM {$table} WHERE false",
                    "TRUNCATE TABLE {$table}",
                    "ALTER TABLE {$table} DISABLE TRIGGER ALL",
                ] as $sql) {
                    $this->denied(fn () => $db->statement($sql), '42501');
                }
            }
            $this->assertTrue($db->statement('UPDATE school_class_schedule_versions SET valid_until = NULL WHERE false'));
            $db->beginTransaction();
            try {
                $year = (string) Str::uuid();
                $school = (string) Str::uuid();
                $class = (string) Str::uuid();
                $version = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore([
                    'id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned',
                ]);
                $year = $db->table('school_years')->where('year', 2096)->value('id');
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $db->table('school_classes')->insert([
                    'id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                    'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental',
                    'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                $this->assertTrue($db->table('school_class_schedule_versions')->insert([
                    'id' => $version, 'school_class_id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                    'valid_from' => '2096-04-01', 'recorded_by' => (string) Str::uuid(),
                    'recorded_at' => now(), 'reason' => 'Fixture fictícia',
                ]));
                $interval = [
                    'version_id' => $version, 'school_class_id' => $class, 'weekday' => 1,
                    'start_minute' => 420, 'end_minute' => 720,
                ];
                $this->assertTrue($db->table('school_class_schedule_intervals')->insert($interval));
                $this->assertSame(1, $db->table('school_class_schedule_versions')->where('id', $version)->update([
                    'valid_until' => '2096-05-01',
                ]));
                $this->denied(fn () => $db->transaction(fn () => $db->table('school_class_schedule_intervals')->insert([
                    ...$interval, 'weekday' => 2,
                ])), '23514');
            } finally {
                $db->rollBack();
            }
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_rubricas_e_observacoes_restritas_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            foreach ([
                'literacy_rubric_versions' => [
                    'columns' => ['id', 'version', 'status', 'created_by', 'created_at', 'published_by', 'published_at'],
                    'insert' => ['id', 'version', 'created_by'],
                    'update' => ['status', 'published_by'],
                ],
                'literacy_rubric_levels' => [
                    'columns' => ['rubric_version_id', 'domain_code', 'level_code', 'label', 'description'],
                    'insert' => ['rubric_version_id', 'domain_code', 'level_code', 'label', 'description'],
                    'update' => [],
                ],
                'literacy_observation_versions' => [
                    'columns' => ['id', 'observation_id', 'revision', 'previous_version_id', 'enrollment_id', 'school_id',
                        'school_year_id', 'school_class_id', 'academic_period_id', 'term', 'period_kind', 'rubric_version_id',
                        'observed_on', 'writing_level_code', 'reading_level_code', 'writing_domain_code', 'reading_domain_code',
                        'revision_reason_code', 'recorded_by', 'recorded_at'],
                    'insert' => ['id', 'observation_id', 'revision', 'previous_version_id', 'enrollment_id', 'school_id',
                        'school_year_id', 'school_class_id', 'academic_period_id', 'term', 'rubric_version_id',
                        'observed_on', 'writing_level_code', 'reading_level_code', 'revision_reason_code', 'recorded_by'],
                    'update' => [],
                ],
            ] as $table => $permissions) {
                $rights = $db->selectOne(<<<'SQL'
                    SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                        CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                        CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                        CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                        CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                    SQL, array_fill(0, 5, $table));
                $this->assertSame([1, 0, 0, 0, 0], [
                    (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                    (int) $rights->deleting, (int) $rights->truncating,
                ]);
                foreach ($permissions['columns'] as $column) {
                    foreach (['insert', 'update'] as $privilege) {
                        $allowed = (int) $db->selectOne(
                            'SELECT CAST(has_column_privilege(current_user, ?, ?, ?) AS integer) AS allowed',
                            [$table, $column, strtoupper($privilege)],
                        )->allowed;
                        $this->assertSame(in_array($column, $permissions[$privilege], true) ? 1 : 0, $allowed);
                    }
                }
                foreach ([
                    "DELETE FROM {$table} WHERE false",
                    "TRUNCATE TABLE {$table}",
                    "ALTER TABLE {$table} DISABLE TRIGGER ALL",
                ] as $sql) {
                    $this->denied(fn () => $db->statement($sql), '42501');
                }
            }
            $db->beginTransaction();
            try {
                $actor = (string) Str::uuid();
                $rubric = (string) Str::uuid();
                $versions = $db->table('literacy_rubric_versions');
                $levels = $db->table('literacy_rubric_levels');
                $this->assertTrue($versions->insert(['id' => $rubric, 'version' => 2147483647, 'created_by' => $actor]));
                $this->denied(fn () => $db->transaction(fn () => $versions->where('id', $rubric)->update(['published_at' => now()])), '42501');
                foreach ([1, 2] as $domain) {
                    foreach ([0, 1] as $code) {
                        $this->assertTrue($levels->insert([
                            'rubric_version_id' => $rubric, 'domain_code' => $domain, 'level_code' => $code,
                            'label' => $code === 0 ? 'Não observado' : 'Nível fictício', 'description' => 'Critério fictício',
                        ]));
                    }
                }
                $this->denied(fn () => $db->transaction(fn () => $levels->where('rubric_version_id', $rubric)->update(['label' => 'Outro nível'])), '42501');
                $this->assertSame(1, $versions->where('id', $rubric)->update(['status' => 'published', 'published_by' => $actor]));
                $this->denied(fn () => $db->transaction(fn () => $versions->where('id', $rubric)->update(['status' => 'draft'])), '23514');
                $this->denied(fn () => $db->transaction(fn () => $levels->insert([
                    'rubric_version_id' => $rubric, 'domain_code' => 1, 'level_code' => 2,
                    'label' => 'Outro nível', 'description' => 'Critério fictício',
                ])), '23514');

                $school = (string) Str::uuid();
                $year = (string) Str::uuid();
                $class = (string) Str::uuid();
                $student = (string) Str::uuid();
                $entry = (string) Str::uuid();
                $id = (string) Str::uuid();
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $db->table('school_years')->insert([
                    'id' => $year, 'year' => 2003, 'start_date' => '2003-02-01', 'end_date' => '2003-12-15', 'status' => 'active',
                ]);
                $period = $db->table('academic_periods')->where('school_year_id', $year)->where('kind', 'bimestre')->where('number', 1)->sole()->id;
                $db->table('school_classes')->insert([
                    'id' => $class, 'school_id' => $school, 'school_year_id' => $year, 'name' => 'Turma fictícia',
                    'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício']);
                $db->table('student_enrollments')->insert([
                    'id' => $entry, 'student_id' => $student, 'school_id' => $school, 'school_year_id' => $year,
                    'school_class_id' => $class, 'status' => 'active', 'started_at' => '2003-02-01',
                ]);
                $db->table('enrollment_class_allocations')->insert([
                    'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => $school,
                    'school_year_id' => $year, 'school_class_id' => $class, 'class_type' => 6,
                    'class_inep_stage_code' => 14, 'valid_from' => '2003-02-01', 'recorded_by' => $actor,
                    'recorded_at' => now(), 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
                ]);
                $row = [
                    'id' => $id, 'observation_id' => $id, 'revision' => 1, 'enrollment_id' => $entry,
                    'school_id' => $school, 'school_year_id' => $year, 'school_class_id' => $class,
                    'academic_period_id' => $period, 'term' => 1, 'rubric_version_id' => $rubric,
                    'observed_on' => '2003-02-15', 'writing_level_code' => 1, 'reading_level_code' => 0,
                    'recorded_by' => $actor,
                ];
                $observations = $db->table('literacy_observation_versions');
                $this->denied(fn () => $db->transaction(fn () => $observations->insert([...$row, 'recorded_at' => now()])), '42501');
                $this->assertTrue($observations->insert($row));
                $revision = [...$row, 'id' => (string) Str::uuid(), 'revision' => 2,
                    'previous_version_id' => $id, 'reading_level_code' => 1, 'revision_reason_code' => 1];
                $this->assertTrue($observations->insert($revision));
                $this->denied(fn () => $db->transaction(fn () => $observations->insert([...$revision, 'id' => (string) Str::uuid()])), '23505');
                $this->denied(fn () => $db->transaction(fn () => $db->table('literacy_observation_versions')->where('id', $id)->update(['writing_level_code' => 0])), '42501');
                $this->assertSame(2, $observations->count());
                $this->assertSame(0, (int) $db->table('literacy_observation_versions')->where('id', $id)->value('reading_level_code'));
            } finally {
                $db->rollBack();
            }
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_catalogo_versionado_restrito_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            foreach ([
                'meal_orientation_catalog_versions' => [
                    'insert' => ['catalog_version', 'created_by'],
                    'update' => ['status', 'published_by'],
                    'columns' => ['catalog_version', 'status', 'created_by', 'created_at', 'published_by', 'published_at'],
                ],
                'meal_orientation_catalog' => [
                    'insert' => ['catalog_version', 'code', 'action_kind', 'operational_label'],
                    'update' => [],
                    'columns' => ['catalog_version', 'code', 'action_kind', 'operational_label'],
                ],
            ] as $table => $permissions) {
                $rights = $db->selectOne(<<<'SQL'
                    SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                        CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                        CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                        CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                        CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                    SQL, array_fill(0, 5, $table));
                $this->assertSame([1, 0, 0, 0, 0], [
                    (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                    (int) $rights->deleting, (int) $rights->truncating,
                ]);
                foreach ($permissions['columns'] as $column) {
                    foreach (['insert', 'update'] as $privilege) {
                        $allowed = (int) $db->selectOne(
                            'SELECT CAST(has_column_privilege(current_user, ?, ?, ?) AS integer) AS allowed',
                            [$table, $column, strtoupper($privilege)],
                        )->allowed;
                        $this->assertSame(in_array($column, $permissions[$privilege], true) ? 1 : 0, $allowed);
                    }
                }
                foreach ([
                    "DELETE FROM {$table} WHERE false",
                    "TRUNCATE TABLE {$table}",
                    "ALTER TABLE {$table} DISABLE TRIGGER ALL",
                ] as $sql) {
                    $this->denied(fn () => $db->statement($sql), '42501');
                }
            }
            $db->beginTransaction();
            try {
                $version = 2147483647;
                $actor = (string) Str::uuid();
                $versions = $db->table('meal_orientation_catalog_versions');
                $items = $db->table('meal_orientation_catalog');
                $this->assertTrue($versions->insert(['catalog_version' => $version, 'created_by' => $actor]));
                $item = ['catalog_version' => $version, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A'];
                $this->assertTrue($items->insert($item));
                $this->denied(fn () => $db->transaction(fn () => $items->where('catalog_version', $version)->update(['operational_label' => 'Outro item'])), '42501');
                $this->assertSame(1, $versions->where('catalog_version', $version)->update(['status' => 'published', 'published_by' => $actor]));
                $this->denied(fn () => $db->transaction(fn () => $items->insert([...$item, 'code' => 900002])), '23514');
                $this->denied(fn () => $db->transaction(fn () => $versions->where('catalog_version', $version)->update(['status' => 'draft'])), '23514');
                $this->denied(fn () => $db->transaction(fn () => $versions->where('catalog_version', $version)->update(['published_at' => now()])), '42501');
                $this->assertSame(1, $items->where('catalog_version', $version)->count());
                $this->assertSame('published', $versions->where('catalog_version', $version)->value('status'));
            } finally {
                $db->rollBack();
            }
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
        }
    }

    public function test_orientacao_alimentar_restrita_apos_reprovisionamento(): void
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
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));
        config()->set('database.connections.tenant', array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]));
        DB::purge('tenant');
        try {
            $db = DB::connection('tenant');
            $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
            $this->assertGreaterThanOrEqual(170000, (int) $db->selectOne("SELECT current_setting('server_version_num') AS version")->version);
            foreach ([
                'meal_orientation_catalog' => ['catalog_version', 'code', 'action_kind'],
                'student_meal_orientations' => [
                    'id', 'enrollment_id', 'school_id', 'school_year_id', 'valid_from', 'recorded_by',
                    'recorded_at', 'reason_code', 'creation_xact', 'creation_transaction_at',
                ],
                'student_meal_orientation_items' => ['orientation_id', 'enrollment_id', 'school_id', 'school_year_id', 'catalog_version', 'code'],
            ] as $table => $columns) {
                $rights = $db->selectOne(<<<'SQL'
                    SELECT CAST(has_table_privilege(current_user, ?, 'SELECT') AS integer) AS reading,
                        CAST(has_table_privilege(current_user, ?, 'INSERT') AS integer) AS inserting,
                        CAST(has_table_privilege(current_user, ?, 'UPDATE') AS integer) AS updating,
                        CAST(has_table_privilege(current_user, ?, 'DELETE') AS integer) AS deleting,
                        CAST(has_table_privilege(current_user, ?, 'TRUNCATE') AS integer) AS truncating
                    SQL, array_fill(0, 5, $table));
                $this->assertSame([1, $table === 'meal_orientation_catalog' ? 0 : 1, 0, 0, 0], [
                    (int) $rights->reading, (int) $rights->inserting, (int) $rights->updating,
                    (int) $rights->deleting, (int) $rights->truncating,
                ]);
                foreach ($columns as $column) {
                    $this->denied(fn () => $db->statement("UPDATE {$table} SET {$column} = NULL WHERE false"), '42501');
                    if ($table === 'meal_orientation_catalog') {
                        $this->assertTrue($db->statement("INSERT INTO {$table} ({$column}) SELECT 1 WHERE false"));
                    }
                }
                foreach ([
                    "DELETE FROM {$table} WHERE false",
                    "TRUNCATE TABLE {$table}",
                    "ALTER TABLE {$table} DISABLE TRIGGER ALL",
                ] as $sql) {
                    $this->denied(fn () => $db->statement($sql), '42501');
                }
            }
            foreach (['status', 'valid_until', 'confirmed_by', 'confirmed_at'] as $column) {
                $this->assertTrue($db->statement("UPDATE student_meal_orientations SET {$column} = NULL WHERE false"));
            }
            $this->denied(fn () => $db->table('meal_orientation_catalog')->insert([
                'catalog_version' => 1, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A',
            ]), '23503');
            $this->assertSame(0, $db->table('meal_orientation_catalog')->count());

            $db->beginTransaction();
            try {
                $year = (string) Str::uuid();
                $school = (string) Str::uuid();
                $student = (string) Str::uuid();
                $entry = (string) Str::uuid();
                $id = (string) Str::uuid();
                $db->table('school_years')->insertOrIgnore([
                    'id' => $year, 'year' => 2096, 'start_date' => '2096-02-01', 'end_date' => '2096-12-17', 'status' => 'planned',
                ]);
                $year = $db->table('school_years')->where('year', 2096)->value('id');
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício orientação']);
                $db->table('student_enrollments')->insert([
                    'id' => $entry, 'student_id' => $student, 'school_id' => $school,
                    'school_year_id' => $year, 'status' => 'active', 'started_at' => '2096-02-01',
                ]);
                $this->assertTrue($db->table('student_meal_orientations')->insert([
                    'id' => $id, 'enrollment_id' => $entry, 'school_id' => $school, 'school_year_id' => $year,
                    'valid_from' => '2096-04-01', 'recorded_by' => (string) Str::uuid(), 'reason_code' => 1,
                ]));
                $this->denied(fn () => $db->transaction(fn () => $db->table('student_meal_orientation_items')->insert([
                    'orientation_id' => $id, 'enrollment_id' => $entry, 'school_id' => $school,
                    'school_year_id' => $year, 'catalog_version' => 1, 'code' => 900001,
                ])), '23503');
                $this->denied(fn () => $db->transaction(fn () => $db->table('student_meal_orientations')->where('id', $id)->update([
                    'status' => 'confirmed', 'confirmed_by' => (string) Str::uuid(), 'confirmed_at' => $db->raw('clock_timestamp()'),
                ])), '23514');
                $this->assertSame(1, $db->table('student_meal_orientations')->where('id', $id)->update([
                    'status' => 'closed', 'valid_until' => '2096-05-01',
                ]));
                $this->denied(fn () => $db->transaction(fn () => $db->table('student_meal_orientations')->where('id', $id)->update([
                    'status' => 'pending', 'valid_until' => null,
                ])), '23514');
            } finally {
                $db->rollBack();
            }
        } finally {
            config()->set('database.connections.tenant', $migration);
            DB::purge('tenant');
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
