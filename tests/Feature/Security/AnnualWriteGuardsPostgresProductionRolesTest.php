<?php

namespace Tests\Feature\Security;

use App\Academics\SchoolYearWriteGuard;
use App\Models\Platform\Municipality;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class AnnualWriteGuardsPostgresProductionRolesTest extends TestCase
{
    public function test_conclusao_espera_nota_e_chamada_com_papel_web(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }

        $database = (string) getenv('TENANT_DB_DATABASE');
        if (! preg_match('/\A[a-z0-9_]+_test\z/D', $database)) {
            throw new RuntimeException('O teste exige uma base municipal descartável.');
        }

        $platform = config('database.connections.platform');
        $migration = array_replace(config('database.connections.pgsql'), [
            'driver' => 'pgsql', 'url' => null, 'host' => $platform['host'], 'port' => $platform['port'],
            'database' => $database, 'username' => 'astuti_migracao',
            'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.tenant', $migration);
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true,
        ]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));

        $application = array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]);
        $contender = array_replace($migration, ['database' => $database]);
        config()->set('database.connections.annual_completion', $contender);
        $municipality = new Municipality;
        $municipality->forceFill([
            'id' => (string) Str::uuid(), 'db_key' => 'guardas_teste', 'slug' => 'guardas-teste',
            'legal_name' => 'Monte Sereno Fictício', 'status' => 'active',
        ]);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['guardas_teste' => $application]);
        config()->set('tenancy.deployed_db_key', 'guardas_teste');

        try {
            app(TenantContext::class)->runFor($municipality, function (): void {
                $web = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $web->selectOne('SELECT current_user AS role')->role);
                $this->assertFalse((bool) $web->selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')->rolsuper);

                $occupied = $web->table('school_years')->pluck('year')->map(fn ($year): int => (int) $year)->all();
                $first = collect(range(2170, 2190))->first(fn (int $year): bool => ! in_array($year, $occupied, true)
                    && ! in_array($year + 1, $occupied, true));
                $this->assertNotNull($first, 'A fixture precisa de dois anos consecutivos livres.');
                $student = (string) Str::uuid();
                $school = (string) Str::uuid();
                $component = (string) $web->table('curricular_components')->where('code', 'matematica')->value('id');
                $actor = (string) Str::uuid();
                $web->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia anual', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                $web->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício anual', 'created_at' => now(), 'updated_at' => now()]);

                $fixture = [];
                foreach ([$first, $first + 1] as $number) {
                    $yearId = (string) Str::uuid();
                    $web->table('school_years')->insert([
                        'id' => $yearId, 'year' => $number, 'start_date' => $number.'-02-01',
                        'end_date' => $number.'-12-17', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $class = (string) Str::uuid();
                    $web->table('school_classes')->insert([
                        'id' => $class, 'school_id' => $school, 'school_year_id' => $yearId,
                        'name' => 'Turma fictícia '.$number, 'stage' => 'Ensino Fundamental',
                        'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $enrollment = (string) Str::uuid();
                    $web->table('student_enrollments')->insert([
                        'id' => $enrollment, 'student_id' => $student, 'school_id' => $school,
                        'school_year_id' => $yearId, 'school_class_id' => $class, 'status' => 'active',
                        'started_at' => $number.'-02-01', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $fixture[] = ['year' => $yearId, 'class' => $class, 'enrollment' => $enrollment, 'number' => $number];
                }

                $period = (string) $web->table('academic_periods')->where('school_year_id', $fixture[0]['year'])->where('number', 1)->value('id');
                foreach (['grade', 'attendance'] as $index => $kind) {
                    $record = $fixture[$index];
                    $web->transaction(function () use ($web, $record, $kind, $period, $component, $actor, $student): void {
                        app(SchoolYearWriteGuard::class)->lock($record['year']);
                        if ($kind === 'grade') {
                            $web->table('grade_entries')->insert([
                                'id' => (string) Str::uuid(), 'student_enrollment_id' => $record['enrollment'],
                                'school_class_id' => $record['class'], 'academic_period_id' => $period,
                                'curricular_component_id' => $component, 'grade' => 8.5, 'absences' => 1,
                                'recorded_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
                            ]);
                        } else {
                            $session = (string) Str::uuid();
                            $web->table('attendance_sessions')->insert([
                                'id' => $session, 'school_class_id' => $record['class'],
                                'attendance_date' => $record['number'].'-04-15', 'recorded_by' => $actor,
                                'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                            ]);
                            $web->table('attendance_marks')->insert([
                                'id' => (string) Str::uuid(), 'attendance_session_id' => $session,
                                'student_id' => $student, 'status' => 'present',
                                'created_at' => now(), 'updated_at' => now(),
                            ]);
                        }

                        $other = DB::connection('annual_completion')->getPdo();
                        $other->exec("SET lock_timeout = '150ms'");
                        try {
                            $other->prepare('UPDATE school_years SET status = ? WHERE id = ?')->execute(['completed', $record['year']]);
                            $this->fail('A conclusão deveria aguardar o lançamento anual.');
                        } catch (PDOException $exception) {
                            $this->assertSame('55P03', $exception->getCode());
                        }
                    });

                    DB::connection('annual_completion')->table('school_years')->where('id', $record['year'])->update(['status' => 'completed']);
                }
            });
        } finally {
            DB::purge('tenant');
            DB::purge('annual_completion');
            config()->set('database.connections.tenant', $migration);
        }
    }
}
