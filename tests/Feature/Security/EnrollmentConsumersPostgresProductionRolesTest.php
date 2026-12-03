<?php

namespace Tests\Feature\Security;

use App\Attendance\DailyAttendancePath;
use App\Attendance\DailyAttendanceReconciliation;
use App\Models\Platform\Municipality;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class EnrollmentConsumersPostgresProductionRolesTest extends TestCase
{
    public function test_consumidores_da_fronteira_transferida_com_papel_web(): void
    {
        if (getenv('ASTUTI_PG_ROLE_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige PostgreSQL descartável com papel web real.');
        }
        $name = (string) getenv('TENANT_DB_DATABASE');
        $platform = config('database.connections.platform');
        if (! preg_match('/\\A[a-z0-9_]+_test\\z/D', $name)
            || ! preg_match('/\\A[a-z0-9_]+_test\\z/D', $platform['database']) || $name === $platform['database']) {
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
        $settings = array_replace($migration, ['username' => 'astuti_aplicacao', 'password' => (string) getenv('ASTUTI_PG_TEST_APPLICATION_PASSWORD')]);
        $municipality = new Municipality;
        $municipality->forceFill(['id' => (string) Str::uuid(), 'db_key' => 'consumidores_teste', 'slug' => 'consumidores-teste', 'legal_name' => 'Monte Sereno Fictício', 'status' => 'active']);
        $municipality->exists = true;
        config()->set('tenancy.connections', ['consumidores_teste' => $settings]);
        config()->set('tenancy.deployed_db_key', 'consumidores_teste');
        $actor = (string) Str::uuid();
        try {
            app(TenantContext::class)->runFor($municipality, function () use ($actor): void {
                $db = DB::connection('tenant');
                $this->assertSame('astuti_aplicacao', $db->selectOne('SELECT current_user AS role')->role);
                $this->travelTo(Carbon::parse('2097-04-19 10:00:00'));
                $db->table('school_years')->insertOrIgnore(['id' => (string) Str::uuid(), 'year' => 2097,
                    'start_date' => '2097-02-01', 'end_date' => '2097-12-17', 'status' => 'planned']);
                $year = SchoolYear::query()->where('year', 2097)->sole();
                $schools = [];
                $classes = collect();
                for ($i = 0; $i < 3; $i++) {
                    $school = $i === 2 ? $schools[0] : (string) Str::uuid();
                    if ($i !== 2) {
                        $schools[] = $school;
                        $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia '.Str::random(8), 'status' => 'active']);
                    }
                    $class = (string) Str::uuid();
                    $db->table('school_classes')->insert(['id' => $class, 'school_id' => $school, 'school_year_id' => $year->id,
                        'name' => '3º Ano '.Str::random(8), 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                    $classes->push(SchoolClass::query()->findOrFail($class));
                }
                $student = (string) Str::uuid();
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício '.Str::random(8), 'birth_date' => '2088-05-01']);
                $entries = collect();
                foreach ($classes as $i => $class) {
                    $id = (string) Str::uuid();
                    $db->table('student_enrollments')->insert(['id' => $id, 'student_id' => $student, 'school_id' => $class->school_id,
                        'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => $i === 2 ? 'active' : 'transferred',
                        'started_at' => ['2097-02-01', '2097-02-08', '2097-02-15'][$i], 'ended_at' => ['2097-02-08', '2097-02-15', null][$i]]);
                    $entries->push(StudentEnrollment::query()->findOrFail($id));
                }
                foreach ([0, 1] as $i) {
                    $db->table('enrollment_transfer_links')->insert(['source_enrollment_id' => $entries[$i]->id,
                        'destination_enrollment_id' => $entries[$i + 1]->id, 'transfer_date' => ['2097-02-08', '2097-02-15'][$i]]);
                }
                foreach ([[0, '2097-02-02', 'present'], [0, '2097-02-08', 'absent'], [1, '2097-02-08', 'present'],
                    [1, '2097-02-09', 'absent'], [1, '2097-02-15', 'present'], [2, '2097-02-16', 'present']] as [$i, $day, $status]) {
                    $session = (string) Str::uuid();
                    $db->table('attendance_sessions')->insert(['id' => $session, 'school_class_id' => $classes[$i]->id,
                        'attendance_date' => $day, 'recorded_by' => $actor, 'recorded_at' => now()]);
                    $db->table('attendance_marks')->insert(['id' => (string) Str::uuid(), 'attendance_session_id' => $session, 'student_id' => $student, 'status' => $status]);
                }
                $totals = app(DailyAttendancePath::class)->localTotals($year, $entries, today());
                $this->assertSame(5, $totals->sum('total'));
                $this->assertSame(4, $totals->sum('present'));
                $reports = app(DailyAttendanceReconciliation::class)->forClasses($classes, $year, Carbon::parse('2097-02-01'), Carbon::parse('2097-02-28'), today());
                $this->assertSame(5, DailyAttendanceReconciliation::aggregate($reports)['marks']);
                $this->assertSame(4, DailyAttendanceReconciliation::aggregate($reports)['present']);
                $this->assertSame(6, $db->table('attendance_marks')->where('student_id', $student)->count());
            });
        } finally {
            $this->travelBack();
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }
}
