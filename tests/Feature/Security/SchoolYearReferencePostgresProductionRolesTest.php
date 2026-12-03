<?php

namespace Tests\Feature\Security;

use App\Academics\SchoolYearReference;
use App\Attendance\DailyAttendanceReconciliation;
use App\Models\Platform\Municipality;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class SchoolYearReferencePostgresProductionRolesTest extends TestCase
{
    public function test_referencia_anual_e_consolidados_com_papel_web(): void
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
                // A suíte de papéis compartilha a base descartável: 2098 já
                // pertence a outro teste, como planned. Reservar anos novos,
                // sem reaproveitar ou alterar o estado das outras fixtures.
                $occupied = SchoolYear::query()->pluck('year')->map(fn ($year): int => (int) $year)->all();
                $first = collect(range(2080, 2092))->first(fn (int $year): bool => ! in_array($year, $occupied, true)
                    && ! in_array($year + 1, $occupied, true));
                $this->assertNotNull($first, 'A fixture precisa de dois anos consecutivos livres.');
                $second = $first + 1;
                $this->travelTo(Carbon::parse($first.'-04-19 10:00:00'));
                $school = (string) Str::uuid();
                $student = (string) Str::uuid();
                $db->table('schools')->insert(['id' => $school, 'name' => 'Escola fictícia referência anual '.Str::random(8), 'status' => 'active']);
                $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício referência anual '.Str::random(8), 'birth_date' => ($first - 9).'-05-01']);
                $ids = [];
                foreach ([$first, $second] as $number) {
                    $db->table('school_years')->insert(['id' => (string) Str::uuid(), 'year' => $number,
                        'start_date' => $number.'-02-01', 'end_date' => $number.'-12-17', 'status' => $number === $first ? 'active' : 'planned']);
                    $year = SchoolYear::query()->where('year', $number)->sole();
                    $class = (string) Str::uuid();
                    $db->table('school_classes')->insert(['id' => $class, 'school_id' => $school, 'school_year_id' => $year->id,
                        'name' => '3º Ano '.Str::random(8), 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                    $db->table('student_enrollments')->insert(['id' => (string) Str::uuid(), 'student_id' => $student,
                        'school_id' => $school, 'school_year_id' => $year->id, 'school_class_id' => $class,
                        'status' => 'active', 'started_at' => $number.'-02-01']);
                    $ids[$number] = ['year' => $year->id, 'class' => $class];
                }
                $session = (string) Str::uuid();
                $db->table('attendance_sessions')->insert(['id' => $session, 'school_class_id' => $ids[$first]['class'],
                    'attendance_date' => $first.'-04-05', 'recorded_by' => $actor, 'recorded_at' => now()]);
                $db->table('attendance_marks')->insert(['id' => (string) Str::uuid(), 'attendance_session_id' => $session,
                    'student_id' => $student, 'status' => 'present']);
                $reference = SchoolYearReference::current();
                $this->assertSame($ids[$first]['year'], $reference->year->id);
                $this->assertSame(SchoolYearReference::CURRENT, $reference->type);
                $years = SchoolYear::query()->whereIn('id', array_column($ids, 'year'))->get();
                $future = SchoolYearReference::select($years, $ids[$second]['year']);
                $this->assertSame(SchoolYearReference::PLANNING, $future->type);
                foreach ([$reference, $future] as $selected) {
                    $classes = SchoolClass::query()->where('school_id', $school)->where('school_year_id', $selected->year->id)->get();
                    $this->assertCount(1, $classes);
                    $reports = app(DailyAttendanceReconciliation::class)->forClasses($classes, $selected->year,
                        $selected->year->start_date->copy(), $selected->year->end_date->copy(), today());
                    $this->assertSame($selected->year->id === $reference->year->id ? 1 : 0, DailyAttendanceReconciliation::aggregate($reports)['marks']);
                }
                $this->assertSame('planned', $future->year->fresh()->status);
            });
        } finally {
            $this->travelBack();
            DB::purge('tenant');
            config()->set('database.connections.tenant', $migration);
        }
    }
}
