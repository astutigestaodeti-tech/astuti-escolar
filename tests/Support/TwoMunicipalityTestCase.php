<?php

namespace Tests\Support;

use App\Audit\AuditActor;
use App\Models\Platform\Membership;
use App\Models\Platform\Municipality;
use App\Models\Tenant\School;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

abstract class TwoMunicipalityTestCase extends TestCase
{
    use LimpaBaseTenantDescartavel;

    protected Municipality $municipioA;

    protected Municipality $municipioB;

    protected User $auditFixtureUser;

    protected const ESCOLA_A1 = '11111111-1111-4111-8111-111111111111';

    protected const ESCOLA_A2 = '22222222-2222-4222-8222-222222222222';

    protected const ESCOLA_B1 = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('TENANCY_INTEGRATION') !== '1') {
            $this->markTestSkipped('Exige tres bases PostgreSQL descartaveis de teste.');
        }

        $platformName = (string) getenv('PLATFORM_DB_DATABASE');
        $dbA = (string) getenv('TENANCY_TEST_DB_A');
        $dbB = (string) getenv('TENANCY_TEST_DB_B');

        foreach ([$platformName, $dbA, $dbB] as $name) {
            if (! preg_match('/\A[a-z0-9_]+_test\z/D', $name)) {
                throw new RuntimeException('Banco de testes deve terminar em _test.');
            }
        }

        if (count(array_unique([$platformName, $dbA, $dbB])) !== 3) {
            throw new RuntimeException('Bancos de testes devem ser distintos.');
        }

        $base = config('database.connections.pgsql');
        $settings = [
            'host' => (string) getenv('TENANCY_TEST_DB_HOST'),
            'port' => (string) getenv('TENANCY_TEST_DB_PORT'),
            'username' => (string) getenv('TENANCY_TEST_DB_USER'),
            'password' => (string) getenv('TENANCY_TEST_DB_PASSWORD'),
            'unix_socket' => '',
            'url' => null,
        ];

        config()->set('tenancy.connections', [
            'municipio_a' => array_replace($base, $settings, ['database' => $dbA]),
            'municipio_b' => array_replace($base, $settings, ['database' => $dbB]),
        ]);

        Artisan::call('migrate', [
            '--database' => 'platform',
            '--path' => database_path('migrations/platform'),
            '--realpath' => true,
            '--force' => true,
        ]);

        // Os bancos exclusivos de teste sobrevivem entre execucoes consecutivas
        // no CI; cada cenario precisa comecar sem sessoes ou tentativas antigas.
        foreach (['teacher_devices', 'platform_audit_logs', 'sessions', 'account_access_links', 'school_scopes', 'memberships', 'municipality_provision_attempts', 'users'] as $table) {
            if (Schema::connection('platform')->hasTable($table)) {
                if ($table === 'platform_audit_logs') {
                    $this->limparAuditoriaDescartavel('platform', 'platform_audit_logs', 'platform_audit_logs_block_truncate');
                } else {
                    DB::connection('platform')->table($table)->delete();
                }
            }
        }

        // Cenários de integração têm sempre uma identidade sintética rastreável;
        // o teste N3 remove explicitamente esse contexto para simular um job anônimo.
        $this->auditFixtureUser = User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Autor de auditoria sintético',
            'email' => 'autor-auditoria@astuti.invalid',
            'password' => Hash::make(Str::random(40)),
            'status' => 'active',
        ]);
        app(AuditActor::class)->enter($this->auditFixtureUser->id);

        $this->municipioA = Municipality::query()->updateOrCreate(
            ['slug' => 'municipio-a'],
            ['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'legal_name' => 'Municipio A', 'db_key' => 'municipio_a', 'status' => 'active'],
        );

        $this->municipioB = Municipality::query()->updateOrCreate(
            ['slug' => 'municipio-b'],
            ['id' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'legal_name' => 'Municipio B', 'db_key' => 'municipio_b', 'status' => 'active'],
        );

        // Cada cenário começa com a política padrão, inclusive após o teste de configuração.
        $this->municipioA->forceFill(['diary_offline_hours' => 72])->save();
        $this->municipioB->forceFill(['diary_offline_hours' => 72])->save();

        $context = app(TenantContext::class);

        foreach ([
            [$this->municipioA, [self::ESCOLA_A1 => 'Unidade A', self::ESCOLA_A2 => 'Outra Unidade A']],
            [$this->municipioB, [self::ESCOLA_B1 => 'Unidade B']],
        ] as [$municipio, $escolas]) {
            $context->enter($municipio);

            try {
                Artisan::call('migrate', [
                    '--database' => 'tenant',
                    '--path' => database_path('migrations/tenant'),
                    '--realpath' => true,
                    '--force' => true,
                ]);

                $this->limparBaseTenantDescartavel();

                foreach ($escolas as $id => $name) {
                    School::query()->create(['id' => $id, 'name' => $name, 'status' => 'active']);
                }
            } finally {
                $context->leave();
            }
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->auditFixtureUser)) {
            app(AuditActor::class)->leave();
        }

        if (isset($this->municipioA)) {
            app(TenantContext::class)->leave();
        }

        parent::tearDown();
    }

    protected function criarUsuario(string $email, string $status = 'active'): User
    {
        return User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Pessoa sintética',
            'email' => $email,
            'password' => Hash::make('SenhaForteDeTeste123!'),
            'status' => $status,
        ]);
    }

    /**
     * Atribui a turma ao professor pelo e-mail institucional do servidor (Plano 2: o perfil
     * só de professor vê apenas as turmas atribuídas a ele).
     */
    protected function atribuirTurma(User $teacher, string $classId, ?string $schoolId = null, string $startsOn = '2000-01-01'): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($teacher, $classId, $schoolId, $startsOn): void {
            $db = DB::connection('tenant');
            $schoolId ??= (string) $db->table('school_classes')->where('id', $classId)->value('school_id');
            $staff = $db->table('staff_members')->where('school_id', $schoolId)->where('role', 'teacher')
                ->whereRaw('lower(btrim(institutional_email)) = ?', [mb_strtolower(trim($teacher->email))])->value('id');
            if ($staff === null) {
                $staff = (string) Str::uuid();
                $db->table('staff_members')->insert([
                    'id' => $staff, 'school_id' => $schoolId, 'full_name' => 'Docente fictício atribuído', 'role' => 'teacher',
                    'institutional_email' => $teacher->email, 'status' => 'active',
                ]);
            }
            $db->table('class_teacher_assignments')->insert([
                'id' => (string) Str::uuid(), 'school_class_id' => $classId, 'staff_member_id' => $staff,
                'subject' => 'Polivalente', 'starts_on' => $startsOn,
                // Só a primeira atribuição aberta da turma é a principal (índice único do banco).
                'is_main' => ! $db->table('class_teacher_assignments')->where('school_class_id', $classId)
                    ->where('is_main', true)->whereNull('ends_on')->exists(),
            ]);
        });
    }

    /**
     * Para testes em que o professor age sobre os alunos da escola: põe numa turma fictícia
     * as matrículas que ainda não têm turma e atribui ao professor todas as turmas da escola.
     */
    protected function atribuirTurmasDaEscola(User $teacher, string $schoolId): void
    {
        $classIds = app(TenantContext::class)->runFor($this->municipioA, function () use ($schoolId): array {
            $db = DB::connection('tenant');
            foreach ($db->table('student_enrollments')->where('school_id', $schoolId)->whereNull('school_class_id')
                ->distinct()->pluck('school_year_id') as $yearId) {
                $classId = (string) Str::uuid();
                $db->table('school_classes')->insert([
                    'id' => $classId, 'school_id' => $schoolId, 'school_year_id' => $yearId, 'name' => 'Turma fictícia do professor '.substr($classId, 0, 4),
                    'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                $db->table('student_enrollments')->where('school_id', $schoolId)->where('school_year_id', $yearId)
                    ->whereNull('school_class_id')->update(['school_class_id' => $classId]);
            }

            return $db->table('school_classes')->where('school_id', $schoolId)->pluck('id')->map(fn ($id): string => (string) $id)->all();
        });
        foreach ($classIds as $classId) {
            $this->atribuirTurma($teacher, $classId, $schoolId);
        }
    }

    protected function vincular(User $user, Municipality $municipio, string $role, array $schoolIds = [], string $status = 'active'): Membership
    {
        $membership = Membership::query()->create([
            'id' => (string) Str::uuid(),
            'user_id' => $user->id,
            'municipality_id' => $municipio->id,
            'role' => $role,
            'status' => $status,
        ]);

        foreach ($schoolIds as $schoolId) {
            DB::connection('platform')->table('school_scopes')->insert([
                'membership_id' => $membership->id,
                'school_id' => $schoolId,
            ]);
        }

        return $membership;
    }
}
