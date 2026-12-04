<?php

namespace Tests\Feature\Security;

use App\Academics\SchoolYearLifecycle;
use App\Http\Controllers\SchoolYearLifecycleController;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SchoolYearLifecyclePostgresProductionRolesTest extends TestCase
{
    public function test_conclusao_aguarda_nota_com_lock_compartilhado_usando_papel_web(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }

        $tenantName = (string) getenv('TENANT_DB_DATABASE');
        $platformName = (string) getenv('PLATFORM_DB_DATABASE');
        foreach ([$tenantName, $platformName] as $database) {
            if (! preg_match('/\A[a-z0-9_]+_test\z/D', $database)) {
                throw new RuntimeException('O teste exige bases descartáveis.');
            }
        }

        $base = config('database.connections.pgsql');
        $migration = array_replace($base, [
            'driver' => 'pgsql', 'url' => null, 'host' => '127.0.0.1', 'port' => '5432',
            'username' => 'astuti_migracao', 'password' => (string) getenv('ASTUTI_PG_TEST_MIGRATION_PASSWORD'),
        ]);
        config()->set('database.connections.platform', array_replace($migration, ['database' => $platformName]));
        config()->set('database.connections.tenant', array_replace($migration, ['database' => $tenantName]));
        DB::purge('platform');
        DB::purge('tenant');
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'platform', '--path' => database_path('migrations/platform'), '--realpath' => true, '--force' => true,
        ]));
        $this->assertSame(0, Artisan::call('migrate', [
            '--database' => 'tenant', '--path' => database_path('migrations/tenant'), '--realpath' => true, '--force' => true,
        ]));
        $this->assertSame(0, Artisan::call('astuti:permissoes-pg', ['--confirmar' => 'PERMISSOES-PG']));

        $application = array_replace($migration, [
            'username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD'),
        ]);
        $municipality = Municipality::query()->create([
            'id' => (string) Str::uuid(), 'slug' => 'lifecycle-teste', 'legal_name' => 'Município fictício lifecycle',
            'db_key' => 'lifecycle_teste', 'status' => 'active',
        ]);
        $manager = User::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Gestora municipal fictícia',
            'email' => 'gestora-lifecycle-'.strtolower(Str::random(10)).'@astuti.invalid',
            'password' => 'SenhaFicticiaDaIntegracao2026!', 'status' => 'active',
        ]);
        Membership::query()->create([
            'id' => (string) Str::uuid(), 'user_id' => $manager->id, 'municipality_id' => $municipality->id,
            'role' => 'municipal_manager', 'status' => 'active',
        ]);
        $schoolId = (string) Str::uuid();
        $yearId = (string) Str::uuid();
        $classId = (string) Str::uuid();
        $studentId = (string) Str::uuid();
        $enrollmentId = (string) Str::uuid();
        $actorId = (string) Str::uuid();
        $componentId = (string) DB::connection('tenant')->table('curricular_components')->where('code', 'matematica')->value('id');
        $occupiedYears = DB::connection('tenant')->table('school_years')->pluck('year')->map(fn ($year): int => (int) $year);
        $yearNumber = collect(range(2190, 2200))->first(fn (int $year): bool => ! $occupiedYears->contains($year));
        $this->assertNotNull($yearNumber, 'A fixture precisa de um ano letivo livre.');

        DB::connection('tenant')->table('schools')->insert([
            'id' => $schoolId, 'name' => 'Escola fictícia lifecycle', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('tenant')->table('students')->insert([
            'id' => $studentId, 'full_name' => 'Aluno fictício lifecycle', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('tenant')->table('school_years')->insert([
            'id' => $yearId, 'year' => $yearNumber, 'start_date' => $yearNumber.'-01-01', 'end_date' => $yearNumber.'-12-31',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('tenant')->table('school_classes')->insert([
            'id' => $classId, 'school_id' => $schoolId, 'school_year_id' => $yearId, 'name' => 'Turma fictícia lifecycle',
            'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('tenant')->table('student_enrollments')->insert([
            'id' => $enrollmentId, 'student_id' => $studentId, 'school_id' => $schoolId,
            'school_year_id' => $yearId, 'school_class_id' => $classId, 'status' => 'active', 'started_at' => $yearNumber.'-01-01',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $periodId = DB::connection('tenant')->table('academic_periods')->where('school_year_id', $yearId)->where('number', 1)->value('id');

        $webConnection = 'lifecycle_web_writer';
        config()->set('database.connections.'.$webConnection, array_replace($application, ['database' => $tenantName]));
        config()->set('tenancy.connections', ['lifecycle_teste' => array_replace($application, ['database' => $tenantName])]);
        config()->set('tenancy.deployed_db_key', 'lifecycle_teste');
        $writer = DB::connection($webConnection)->getPdo();
        $writer->beginTransaction();
        $writer->prepare('SELECT id FROM school_classes WHERE id = ? FOR UPDATE')->execute([$classId]);
        $writer->prepare('SELECT id FROM school_years WHERE id = ? FOR SHARE')->execute([$yearId]);
        $writer->prepare('INSERT INTO grade_entries (id, student_enrollment_id, school_class_id, academic_period_id, curricular_component_id, grade, absences, recorded_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, now(), now())')
            ->execute([(string) Str::uuid(), $enrollmentId, $classId, $periodId, $componentId, 8.5, 0, $actorId, $actorId]);
        $this->assertSame('astuti_aplicacao', $writer->query('SELECT current_user')->fetchColumn());

        try {
            config()->set('database.connections.tenant', array_replace($application, ['database' => $tenantName]));
            DB::purge('tenant');
            DB::connection('tenant')->statement("SET lock_timeout = '150ms'");
            $this->assertSame('astuti_aplicacao', DB::connection('tenant')->selectOne('SELECT current_user AS role')->role);
            Auth::setUser($manager);
            $request = Request::create('/m/lifecycle-teste/anos-letivos/'.$yearId.'/concluir', 'POST', [
                'operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão fictícia em concorrência.',
            ]);
            $request->setUserResolver(fn (): User => $manager);
            $request->attributes->set('astuti.municipality', $municipality);

            try {
                app(TenantContext::class)->runFor($municipality, fn () => app(SchoolYearLifecycleController::class)
                    ->complete($request, $municipality->slug, $yearId, app(SchoolYearLifecycle::class)));
                $this->fail('A conclusão deveria aguardar a gravação de nota em curso.');
            } catch (\Illuminate\Database\QueryException $exception) {
                $this->assertSame('55P03', $exception->errorInfo[0] ?? $exception->getCode());
            }
        } finally {
            $writer->rollBack();
            DB::connection('tenant')->statement('SET lock_timeout = 0');
            DB::purge($webConnection);
            DB::purge('tenant');
            Auth::logout();
        }

        $this->assertSame('active', DB::connection('lifecycle_web_writer')->table('school_years')->where('id', $yearId)->value('status'));
        $this->assertSame(1, DB::connection('lifecycle_web_writer')->table('grade_entries')->where('school_class_id', $classId)->count());
        DB::purge('lifecycle_web_writer');
    }
}
