<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Tenant\School;
use App\Models\User;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tests\Support\TwoMunicipalityTestCase;

final class AtribuicaoNutricionistaServiceTest extends TwoMunicipalityTestCase
{
    private const TABLE = AtribuicaoNutricionistaService::TABLE;

    private const SCHOOLS = AtribuicaoNutricionistaService::SCHOOLS;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_rt_qt_escopo_idempotencia_substituicao_e_auditoria_minima(): void
    {
        $request = $this->requestFor('municipal_manager');
        $first = $this->professional();
        $second = $this->professional();
        $this->tenant(function (Connection $db) use ($request, $first, $second): void {
            $service = app(AtribuicaoNutricionistaService::class);
            $id = $this->design($request, $first);
            $row = $db->table(self::TABLE)->where('id', $id)->sole();
            $this->assertSame($first->id, $row->user_id);
            $this->assertSame($request->user()->id, $row->recorded_by);
            $this->assertSame(1, (int) $row->assignment_type);
            $this->assertTrue((bool) $row->direct_individual_employment);
            $this->assertNull($row->valid_until);
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            $this->assertSame($id, $this->design($request, $first));
            $this->refused(fn () => $this->design($request, $second), 'rt_aberta_exige_encerramento');
            $this->refused(fn () => $this->design($request, $first, ['documento' => 'ART-FICTICIA-002']), 'rt_aberta_exige_encerramento');

            $qt = $this->design($request, $first, [
                'tipo' => 2, 'documento' => 'DQT-FICTICIA-001', 'vinculoDireto' => false,
                'escolas' => [self::ESCOLA_A2, self::ESCOLA_A1],
            ]);
            $this->assertSame([self::ESCOLA_A1, self::ESCOLA_A2], $db->table(self::SCHOOLS)->where('assignment_id', $qt)->orderBy('school_id')->pluck('school_id')->all());
            $this->assertSame($qt, $this->design($request, $first, [
                'tipo' => 2, 'documento' => 'DQT-FICTICIA-001', 'vinculoDireto' => false,
                'escolas' => [self::ESCOLA_A1, self::ESCOLA_A2],
            ]));
            $this->refused(fn () => $this->design($request, $first, [
                'tipo' => 2, 'documento' => 'DQT-FICTICIA-001', 'vinculoDireto' => false,
                'escolas' => [self::ESCOLA_A1],
            ]), 'atribuicao_aberta_exige_encerramento');
            $network = $this->design($request, $second, ['tipo' => 3, 'documento' => 'DQT-FICTICIA-003', 'vinculoDireto' => false]);
            $this->assertSame(0, $db->table(self::SCHOOLS)->where('assignment_id', $network)->count());
            $this->assertSame(3, $this->audits($db)->count());

            $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
            $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
            $this->refused(fn () => $service->encerrar($request, $id, '2027-05-02'), 'atribuicao_ja_encerrada');
            $this->refused(fn () => $this->design($request, $second, ['inicio' => '2027-04-30']), 'conflito_vigencia_atribuicao');
            $next = $this->design($request, $second, ['inicio' => '2027-05-01']);
            $this->assertNotSame($id, $next);
            $this->assertSame(5, $this->audits($db)->count());

            $expected = [
                'id' => $id, 'user_id' => $first->id, 'municipality_id' => $this->municipioA->id,
                'assignment_type' => 1, 'crn_region' => 8, 'credential_valid_until' => '2027-12-31',
                'valid_from' => '2027-04-01', 'valid_until' => null, 'school_count' => 0,
            ];
            $registered = $this->audits($db)->where('action', AtribuicaoNutricionistaService::AUDIT_TYPE.'.registered')->where('auditable_id', $id)->sole();
            $closed = $this->audits($db)->where('action', AtribuicaoNutricionistaService::AUDIT_TYPE.'.closed')->where('auditable_id', $id)->sole();
            $this->assertEquals($expected, json_decode($registered->after, true, flags: JSON_THROW_ON_ERROR));
            $this->assertEquals([...$expected, 'valid_until' => '2027-05-01'], json_decode($closed->after, true, flags: JSON_THROW_ON_ERROR));
            foreach ($this->audits($db)->get() as $audit) {
                $this->assertSame($request->user()->id, $audit->user_id);
                $this->assertNull($audit->before);
                $this->assertEqualsCanonicalizing(array_keys($expected), array_keys(json_decode($audit->after, true, flags: JSON_THROW_ON_ERROR)));
                foreach (['crn_number', 'credential_number', 'designation_reference', '900001', 'ART-FICTICIA', 'DQT-FICTICIA', 'Portaria fictícia', self::ESCOLA_A1, self::ESCOLA_A2] as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $audit->after);
                }
            }
            $this->assertSame(2, json_decode($this->audits($db)->where('auditable_id', $qt)->sole()->after, true, flags: JSON_THROW_ON_ERROR)['school_count']);
            $this->assertSame(0, $db->table('meal_orientation_catalog')->count());
            $this->assertSame(0, $db->table('student_meal_orientations')->count());
        });
        $this->assertSame(1, Membership::query()->where('user_id', $first->id)->count());
        $this->assertSame(Membership::PNAE_NUTRITIONIST, Membership::query()->where('user_id', $first->id)->sole()->role);
    }

    public function test_validacao_de_identificadores_profissionais_e_escolas(): void
    {
        $request = $this->requestFor('municipal_manager');
        $user = $this->professional();
        $this->tenant(function (Connection $db) use ($request, $user): void {
            foreach ([
                [['tipo' => 0], 'tipo_atribuicao_invalido'],
                [['tipo' => 4], 'tipo_atribuicao_invalido'],
                [['crnRegiao' => 0], 'regiao_crn_invalida'],
                [['crnRegiao' => 21], 'regiao_crn_invalida'],
                [['vinculoDireto' => false], 'rt_exige_vinculo_direto'],
                [['validadeDocumento' => '2027-03-31'], 'documento_vencido_no_inicio'],
                [['inicio' => '2027-02-30'], 'data_invalida'],
                [['validadeDocumento' => '2027-02-30'], 'data_invalida'],
                [['inicio' => '2027-02-28'], 'inicio_retroativo_nao_permitido'],
                [['escolas' => [self::ESCOLA_A1]], 'rt_nao_admite_escolas'],
                [['tipo' => 2, 'escolas' => [self::ESCOLA_A1, strtoupper(self::ESCOLA_A1)]], 'escolas_duplicadas'],
                [['crnNumero' => str_repeat('1', 25)], 'numero_crn_invalido'],
                [['documento' => str_repeat('A', 41)], 'documento_profissional_invalido'],
                [['referenciaDesignacao' => 'AB'], 'referencia_designacao_invalida'],
                [['referenciaDesignacao' => str_repeat('A', 121)], 'referencia_designacao_invalida'],
            ] as [$changes, $reason]) {
                $this->refused(fn () => $this->design($request, $user, $changes), $reason);
            }
            foreach (['crnNumero' => 'numero_crn_invalido', 'documento' => 'documento_profissional_invalido', 'referenciaDesignacao' => 'referencia_designacao_invalida'] as $field => $reason) {
                foreach (['', ' X123', 'X123 ', "X\n123", "X\r123", "X\t123", "X\x01 123"] as $bad) {
                    $this->refused(fn () => $this->design($request, $user, [$field => $bad]), $reason);
                }
            }
            foreach (['invalido', (string) Str::uuid(), self::ESCOLA_B1] as $school) {
                $this->notFound(fn () => $this->design($request, $user, ['tipo' => 2, 'escolas' => [$school]]));
            }
            $db->table('schools')->where('id', self::ESCOLA_A2)->update(['status' => 'inactive']);
            $this->notFound(fn () => $this->design($request, $user, ['tipo' => 3, 'escolas' => [self::ESCOLA_A2]]));
            $db->table('schools')->where('id', self::ESCOLA_A2)->update(['status' => 'active', 'deleted_at' => now()]);
            $this->notFound(fn () => $this->design($request, $user, ['tipo' => 2, 'escolas' => [self::ESCOLA_A2]]));
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            $this->assertSame(0, $this->audits($db)->count());
        });
    }

    public function test_gate_exclusivo_e_identidade_profissional_uniforme(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $user = $this->professional();
        $absent = $this->criarUsuario('sem-papel@example.invalid');
        $wrong = $this->criarUsuario('papel-incorreto@example.invalid');
        $this->vincular($wrong, $this->municipioA, 'teacher');
        $inactive = $this->criarUsuario('nutricionista-inativa@example.invalid', 'inactive');
        $this->vincular($inactive, $this->municipioA, Membership::PNAE_NUTRITIONIST);
        $inactiveMembership = $this->criarUsuario('vinculo-inativo@example.invalid');
        $this->vincular($inactiveMembership, $this->municipioA, Membership::PNAE_NUTRITIONIST, [], 'inactive');
        $denied = [];
        foreach (['school_director', 'school_secretary', 'teacher', 'psicologo', Membership::PNAE_NUTRITIONIST] as $role) {
            $denied[] = $this->requestFor($role, [self::ESCOLA_A1]);
        }
        $this->tenant(function (Connection $db) use ($manager, $user, $absent, $wrong, $inactive, $inactiveMembership, $denied): void {
            $service = app(AtribuicaoNutricionistaService::class);
            $this->assertTrue(Gate::forUser($manager->user())->allows('designatePnaeNutritionist', [School::class, $this->municipioA]));
            foreach ($denied as $request) {
                $this->assertFalse(Gate::forUser($request->user())->allows('designatePnaeNutritionist', [School::class, $this->municipioA]));
                $this->forbidden(fn () => $this->design($request, $user));
            }
            foreach ([$absent, $wrong, $inactive, $inactiveMembership] as $professional) {
                $this->notFound(fn () => $this->design($manager, $professional));
            }
            foreach (['invalido', (string) Str::uuid()] as $missing) {
                $this->notFound(fn () => $this->design($manager, $user, ['userId' => $missing]));
                $this->notFound(fn () => $service->encerrar($manager, $missing, '2027-05-01'));
            }
            $id = $this->design($manager, $user);
            foreach ($denied as $request) {
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
            }
            Membership::query()->where('user_id', $user->id)->sole()->forceFill(['status' => 'inactive'])->save();
            $this->notFound(fn () => $this->design($manager, $user));
            $this->assertSame($id, $service->encerrar($manager, $id, '2027-05-01'));
            $this->assertSame(2, $this->audits($db)->count());
            $this->assertSame('inactive', Membership::query()->where('user_id', $user->id)->sole()->status);
        });
    }

    public function test_revalidacao_de_2fa_ator_contexto_e_membership_profissional(): void
    {
        $manager = $this->requestFor('municipal_manager');
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $missing = $this->requestFor('municipal_manager', verified: false);
        $lostSession = $this->requestFor('municipal_manager');
        $lostRole = $this->requestFor('municipal_manager');
        $lostContext = $this->requestFor('municipal_manager');
        $lostProfessional = $this->requestFor('municipal_manager');
        $user = $this->professional();
        $other = $this->professional();
        $this->tenant(function (Connection $db) use ($manager, $expired, $missing, $lostSession, $lostRole, $lostContext, $lostProfessional, $user, $other): void {
            $service = app(AtribuicaoNutricionistaService::class);
            foreach ([$expired, $missing] as $request) {
                $this->forbidden(fn () => $this->design($request, $user));
            }
            $id = $this->design($manager, $user);
            Gate::before(function (User $actor, string $ability) use ($lostSession, $lostRole, $lostContext, $lostProfessional, $other): ?bool {
                if ($ability !== 'designatePnaeNutritionist') {
                    return null;
                }
                if ($actor->id === $lostSession->user()->id) {
                    $lostSession->session()->forget('astuti.two_factor');
                }
                if ($actor->id === $lostRole->user()->id) {
                    Membership::query()->where('user_id', $actor->id)->sole()->forceFill(['status' => 'inactive'])->save();
                }
                if ($actor->id === $lostContext->user()->id) {
                    $lostContext->attributes->remove('astuti.municipality');
                }
                if ($actor->id === $lostProfessional->user()->id) {
                    // Revogar somente na segunda autorização (sob as travas).
                    $calls = (int) $lostProfessional->attributes->get('calls', 0) + 1;
                    $lostProfessional->attributes->set('calls', $calls);
                    if ($calls === 2) {
                        Membership::query()->where('user_id', $other->id)->sole()->forceFill(['status' => 'inactive'])->save();
                    }
                }

                return null;
            });
            foreach ([$lostSession, $lostRole, $lostContext] as $request) {
                $this->forbidden(fn () => $this->design($request, $user));
            }
            $this->notFound(fn () => $this->design($lostProfessional, $other, ['tipo' => 2]));
            app(TwoFactorSession::class)->markVerified($lostSession, $lostSession->user());
            $this->forbidden(fn () => $service->encerrar($lostSession, $id, '2027-05-01'));
            $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(1, $db->table(self::TABLE)->count());
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_bypass_real_e_repeticao_nao_autorizam(): void
    {
        $request = $this->requestFor('municipal_manager', verified: false);
        $actor = $request->user();
        $actor->forceFill(['email' => 'admin@usuarios.astuti.invalid'])->save();
        $request->server->set('HTTPS', 'on');
        $request->server->set('REMOTE_ADDR', '8.8.4.4');
        $previous = config('auth.development_admin');
        $environment = app()->environment();
        $configuredEnvironment = config('app.env');
        $user = $this->professional();
        try {
            app()->detectEnvironment(fn () => 'local');
            config()->set('app.env', 'local');
            config()->set('auth.development_admin', [
                'enabled' => true, 'ip' => '8.8.4.4',
                'expires_at' => (string) now()->addHour()->getTimestamp(),
            ]);
            app(DevelopmentAdminAccess::class)->start($request, $actor);
            $this->assertTrue(app(TwoFactorSession::class)->isRecentlyVerified($request, $actor));
            $this->assertFalse(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $actor));
            $this->tenant(function (Connection $db) use ($request, $actor, $user): void {
                $this->forbidden(fn () => $this->design($request, $user));
                app(TwoFactorSession::class)->markVerified($request, $actor);
                $id = $this->design($request, $user);
                $request->session()->forget('astuti.two_factor');
                $this->forbidden(fn () => $this->design($request, $user));
                $this->forbidden(fn () => app(AtribuicaoNutricionistaService::class)->encerrar($request, $id, '2027-05-01'));
                $this->assertSame(1, $this->audits($db)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_vigencia_cancelamento_e_reenvio_sem_criar_retroativo(): void
    {
        $request = $this->requestFor('municipal_manager');
        $user = $this->professional();
        $other = $this->professional();
        $this->tenant(function (Connection $db) use ($request, $user, $other): void {
            $service = app(AtribuicaoNutricionistaService::class);
            $id = $this->design($request, $user, ['validadeDocumento' => '2027-04-01']);
            $this->refused(fn () => $service->encerrar($request, $id, '2027-03-31'), 'fim_fora_da_vigencia');
            $this->travelTo(Carbon::parse('2027-04-02 10:00:00'));
            app(TwoFactorSession::class)->markVerified($request, $request->user());
            $this->assertSame($id, $this->design($request, $user, ['validadeDocumento' => '2027-04-01']));
            $this->refused(fn () => $this->design($request, $other, ['inicio' => '2027-04-02']), 'rt_aberta_exige_encerramento');
            $this->assertSame($id, $service->encerrar($request, $id, '2027-04-01'));
            $this->refused(fn () => $this->design($request, $other), 'inicio_retroativo_nao_permitido');
            $next = $this->design($request, $other, ['inicio' => '2027-04-02']);
            $this->assertNotSame($id, $next);
            $this->assertSame('2027-04-01', $db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(3, $this->audits($db)->count());
        });
    }

    public function test_auditoria_atomica_reverte_cabecalho_escolas_e_encerramento(): void
    {
        $request = $this->requestFor('municipal_manager');
        $user = $this->professional();
        $this->tenant(function (Connection $db) use ($request, $user): void {
            $audit = app(AuditTrail::class);
            $changes = ['tipo' => 2, 'escolas' => [self::ESCOLA_A1, self::ESCOLA_A2]];
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $this->design($request, $user, $changes));
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            $this->assertSame(0, $this->audits($db)->count());
            app()->instance(AuditTrail::class, $audit);
            $id = $this->design($request, $user, $changes);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => app(AtribuicaoNutricionistaService::class)->encerrar($request, $id, '2027-05-01'));
            $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(2, $db->table(self::SCHOOLS)->count());
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_segunda_designacao_aguarda_trava_real_e_recusa_apos_commit(): void
    {
        $request = $this->requestFor('municipal_manager');
        $first = $this->professional();
        $second = $this->professional();
        app(TenantContext::class)->runFor($this->municipioA, function () use ($request, $first, $second): void {
            $db = DB::connection('tenant');
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            $process = null;
            try {
                $db->beginTransaction();
                $id = $this->design($request, $first);
                $name = 'pnae_test_'.Str::random(16);
                $process = $this->concurrentDesign($request, $second, $name);
                $process->start();
                $deadline = microtime(true) + 10;
                $waiting = false;
                do {
                    // A vista de atividade pode ser cacheada na transação.
                    $db->selectOne('SELECT pg_stat_clear_snapshot()');
                    $waiting = (int) $db->selectOne(<<<'SQL'
                        SELECT CAST(EXISTS (
                            SELECT 1 FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
                            WHERE a.application_name = ? AND l.locktype = 'advisory' AND NOT l.granted
                              AND pg_backend_pid() = ANY(pg_blocking_pids(a.pid))
                        ) AS integer) AS waiting
                        SQL, [$name])->waiting === 1;
                    if (! $waiting && $process->isRunning()) {
                        usleep(20000);
                    }
                } while (! $waiting && $process->isRunning() && microtime(true) < $deadline);
                $this->assertTrue($waiting, 'A segunda operação deve estar bloqueada pela trava consultiva da primeira.');
                $this->assertTrue($process->isRunning());
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode(), 'A segunda operação deve terminar com recusa de domínio, não timeout.');
                $this->assertSame('rt_aberta_exige_encerramento', trim($process->getOutput()));
                $this->assertSame(1, $db->table(self::TABLE)->count());
                $this->assertSame($id, $db->table(self::TABLE)->sole()->id);
                $this->assertSame(1, $this->audits($db)->count());
                $this->assertSame($id, $this->design($request, $first));

                // O mesmo bigint precisa serializar o encerramento.
                config()->set('database.connections.pnae_service_concurrent', $db->getConfig());
                DB::purge('pnae_service_concurrent');
                $otherConnection = DB::connection('pnae_service_concurrent');
                try {
                    $otherConnection->beginTransaction();
                    $otherConnection->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]);
                    $db->statement("SET lock_timeout = '150ms'");
                    $this->sqlState(fn () => app(AtribuicaoNutricionistaService::class)->encerrar($request, $id, '2027-05-01'), ['55P03']);
                    $otherConnection->rollBack();
                    $db->statement('RESET lock_timeout');
                    $this->assertSame($id, app(AtribuicaoNutricionistaService::class)->encerrar($request, $id, '2027-05-01'));
                    $this->assertSame(2, $this->audits($db)->count());
                } finally {
                    if ($otherConnection->transactionLevel() > 0) {
                        $otherConnection->rollBack();
                    }
                    DB::purge('pnae_service_concurrent');
                    $db->statement('RESET lock_timeout');
                }
            } finally {
                if ($process !== null && $process->isRunning()) {
                    $process->stop(1);
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                // Exclusivamente as tabelas novas inicialmente vazias nas
                // bases *_test validadas pelo setUp; sem CASCADE ou triggers
                // desabilitados. O papel web não tem TRUNCATE.
                $db->statement('TRUNCATE TABLE pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    private function concurrentDesign(Request $request, User $user, string $name): Process
    {
        // Um segundo processo PHP executa o serviço real, não um mock de
        // lock ou uma repetição após timeout. Configuração descartável e
        // identidades sintéticas são passadas pelo stdin, nunca pelo argv.
        $script = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            try {
                $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
                if (! $app->environment('testing')
                    || ! preg_match('/\A[a-z0-9_]+_test\z/D', $input['platform']['database'])
                    || ! preg_match('/\A[a-z0-9_]+_test\z/D', $input['tenant']['database'])
                    || $input['platform']['database'] === $input['tenant']['database']) {
                    exit(2);
                }
                config()->set('database.connections.platform', $input['platform']);
                config()->set('tenancy.connections', ['municipio_a' => $input['tenant']]);
                \Illuminate\Support\Facades\DB::purge('platform');
                \Illuminate\Support\Carbon::setTestNow(\Illuminate\Support\Carbon::parse('2027-03-01 10:00:00'));
                $municipality = \App\Models\Platform\Municipality::query()->findOrFail($input['municipality']);
                $actor = \App\Models\User::query()->findOrFail($input['actor']);
                $request = \Illuminate\Http\Request::create('/teste-atribuicao-nutricionista', 'POST');
                $request->setUserResolver(fn () => $actor);
                $request->setLaravelSession(new \Illuminate\Session\Store('pnae-test', new \Illuminate\Session\ArraySessionHandler(120)));
                $request->attributes->set('astuti.municipality', $municipality);
                app(\App\Security\TwoFactorSession::class)->markVerified($request, $actor);
                app(\App\Tenancy\TenantContext::class)->runFor($municipality, function () use ($request, $input): void {
                    $db = \Illuminate\Support\Facades\DB::connection('tenant');
                    $db->selectOne("SELECT set_config('application_name', ?, false)", [$input['name']]);
                    $db->statement("SET lock_timeout = '15s'");
                    app(\App\AlimentacaoEscolar\AtribuicaoNutricionistaService::class)->designar(
                        $request, $input['user'], 1, 8, '900001', 'ART-FICTICIA-001',
                        '2027-12-31', 'Portaria fictícia 001', true, '2027-04-01', [],
                    );
                });
                echo 'designacao_indevida';
                exit(3);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                echo $exception->errors()['atribuicao_nutricionista'][0] ?? 'recusa_inesperada';
            } catch (\Throwable) {
                echo 'falha_inesperada';
                exit(4);
            }
            PHP;

        $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'),
        ]);
        $process->setInput(json_encode([
            'platform' => config('database.connections.platform'),
            'tenant' => DB::connection('tenant')->getConfig(),
            'municipality' => $this->municipioA->id, 'actor' => $request->user()->id,
            'user' => $user->id, 'name' => $name,
        ], JSON_THROW_ON_ERROR));
        $process->setTimeout(25);

        return $process;
    }

    private function tenant(callable $callback): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($callback): void {
            $db = DB::connection('tenant');
            $db->beginTransaction();
            try {
                $callback($db);
            } finally {
                $db->rollBack();
            }
        });
    }

    private function requestFor(string $role, array $schools = [], bool $verified = true): Request
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $request = Request::create('/teste-atribuicao-nutricionista', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('atribuicao-nutricionista', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function professional(): User
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, Membership::PNAE_NUTRITIONIST);

        return $user;
    }

    private function design(Request $request, User $user, array $changes = []): string
    {
        return app(AtribuicaoNutricionistaService::class)->designar(...[
            'request' => $request, 'userId' => $user->id, 'tipo' => 1,
            'crnRegiao' => 8, 'crnNumero' => '900001', 'documento' => 'ART-FICTICIA-001',
            'validadeDocumento' => '2027-12-31', 'referenciaDesignacao' => 'Portaria fictícia 001',
            'vinculoDireto' => true, 'inicio' => '2027-04-01', 'escolas' => [],
            ...$changes,
        ]);
    }

    private function audits(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('auditable_type', AtribuicaoNutricionistaService::AUDIT_TYPE);
    }

    private function notFound(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Identificador indisponível aceito.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['atribuicao_nutricionista']);
        }
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Operação não autorizada aceita.');
        } catch (AuthorizationException $exception) {
            $this->assertFalse($exception->hasStatus() && $exception->status() !== 403);
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    private function auditFailure(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Falha de auditoria ignorada.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha fictícia de auditoria', $exception->getMessage());
        }
    }

    private function sqlState(callable $operation, array $states): void
    {
        try {
            $operation();
            $this->fail('Operação concorrente indevida aceita.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->getCode(), $states);
        }
    }
}
