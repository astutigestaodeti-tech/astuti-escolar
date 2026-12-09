<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\CatalogoOrientacaoAlimentarService;
use App\AlimentacaoEscolar\OrientacaoAlimentarService;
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

final class CatalogoOrientacaoAlimentarServiceTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = CatalogoOrientacaoAlimentarService::VERSIONS;

    private const ITEMS = CatalogoOrientacaoAlimentarService::ITEMS;

    private const NO_AUTHORITY = 'catalogo_sem_autoridade_tecnica_configurada';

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

    public function test_rascunho_copia_publicacao_idempotencia_e_auditoria(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($rt): void {
            $this->assignment($db, $rt);
            $service = app(CatalogoOrientacaoAlimentarService::class);
            $this->assertSame(1, $service->criarRascunho($rt));
            $this->refused(fn () => $service->publicar($rt, 1), 'catalogo_sem_itens');
            $this->refused(fn () => $service->criarRascunho($rt, 1), 'versao_catalogo_indisponivel');
            $this->assertSame(1, $service->incluirItem($rt, 1, 1, 1, 'Item fictício A'));
            $this->assertSame(1, $service->incluirItem($rt, 1, 1, 1, 'Item fictício A'));
            $this->refused(fn () => $service->incluirItem($rt, 1, 1, 2, 'Item fictício A'), 'codigo_catalogo_divergente');
            $this->assertSame(1, $service->publicar($rt, 1));
            $this->assertSame(1, $service->publicar($rt, 1));
            $original = $db->table(self::VERSIONS)->where('catalog_version', 1)->sole();
            $this->assertSame($rt->user()->id, $original->created_by);
            $this->assertSame($rt->user()->id, $original->published_by);
            $this->refused(fn () => $service->incluirItem($rt, 1, 2, 2, 'Item fictício B'), 'versao_catalogo_publicada');
            $this->assertSame(2, $service->criarRascunho($rt, 1));
            $this->assertEquals(
                $db->table(self::ITEMS)->where('catalog_version', 1)->first(['code', 'action_kind', 'operational_label']),
                $db->table(self::ITEMS)->where('catalog_version', 2)->first(['code', 'action_kind', 'operational_label']),
            );
            $this->assertSame(2, $service->incluirItem($rt, 2, 2, 2, 'Item fictício B'));
            $this->assertSame(2, $service->publicar($rt, 2));
            $this->assertEquals($original, $db->table(self::VERSIONS)->where('catalog_version', 1)->sole());
            $this->assertSame(3, $service->criarRascunho($rt));
            $events = $this->audits($db)->get();
            $this->assertCount(7, $events);
            foreach ($events as $event) {
                $this->assertSame($rt->user()->id, $event->user_id);
                $this->assertNull($event->before);
                $after = json_decode($event->after, true, flags: JSON_THROW_ON_ERROR);
                $this->assertEqualsCanonicalizing(['catalog_version', 'item_count'], array_keys($after));
                $this->assertSame((string) $after['catalog_version'], $event->auditable_id);
                $this->assertStringNotContainsString('Item fictício', $event->after);
            }
            $copy = $this->audits($db)->where('action', CatalogoOrientacaoAlimentarService::AUDIT_TYPE.'.created')->where('auditable_id', '2')->sole();
            $this->assertEquals(['catalog_version' => 2, 'item_count' => 1], json_decode($copy->after, true, flags: JSON_THROW_ON_ERROR));
        });
    }

    public function test_registro_exige_versao_publicada_e_preserva_referencias_antigas(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($rt, $director): void {
            $this->assignment($db, $rt);
            $service = app(CatalogoOrientacaoAlimentarService::class);
            $orientation = app(OrientacaoAlimentarService::class);
            $year = (string) Str::uuid();
            $student = (string) Str::uuid();
            $entry = (string) Str::uuid();
            $db->table('school_years')->insert([
                'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
            ]);
            $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício']);
            $db->table('student_enrollments')->insert([
                'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            $version = $service->criarRascunho($rt);
            $service->incluirItem($rt, $version, 1, 1, 'Item fictício A');
            $items = [['catalog_version' => $version, 'code' => 1]];
            try {
                $orientation->registrar($director, $entry, '2027-04-01', $items);
                $this->fail('Rascunho aceito na orientação.');
            } catch (ValidationException $exception) {
                $this->assertSame(['catalogo_indisponivel_ou_codigo_invalido'], $exception->errors()['orientacao']);
            }
            $service->publicar($rt, $version);
            $id = $orientation->registrar($director, $entry, '2027-04-01', $items);
            $new = $service->criarRascunho($rt);
            $service->incluirItem($rt, $new, 1, 2, 'Item fictício B');
            $service->publicar($rt, $new);
            $this->assertSame($id, $orientation->registrar($director, $entry, '2027-04-01', $items));
            $this->assertSame($version, (int) $db->table(OrientacaoAlimentarService::ITEMS)->where('orientation_id', $id)->sole()->catalog_version);
            $this->assertSame('Item fictício A', $db->table(self::ITEMS)->where('catalog_version', $version)->value('operational_label'));
        });
    }

    public function test_validacao_e_limite_da_numeracao(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($rt): void {
            $this->assignment($db, $rt);
            $service = app(CatalogoOrientacaoAlimentarService::class);
            $v = $service->criarRascunho($rt);
            foreach ([0, 2147483648] as $invalid) {
                $this->refused(fn () => $service->publicar($rt, $invalid), 'versao_catalogo_invalida');
                $this->refused(fn () => $service->incluirItem($rt, $v, $invalid, 1, 'Item fictício'), 'codigo_catalogo_invalido');
            }
            $this->refused(fn () => $service->incluirItem($rt, $v, 1, 5, 'Item fictício'), 'tipo_acao_catalogo_invalido');
            foreach (['AB', ' ABC', 'ABC ', "A\nBC", "A\x01BC", '123', '!!!', '123-456', str_repeat('A', 121)] as $label) {
                $this->refused(fn () => $service->incluirItem($rt, $v, 1, 1, $label), 'rotulo_operacional_invalido');
            }
            $this->assertSame(0, $db->table(self::ITEMS)->count());
            $db->table(self::VERSIONS)->insert(['catalog_version' => 2147483647, 'created_by' => $rt->user()->id]);
            $this->refused(fn () => $service->criarRascunho($rt), 'limite_versoes_catalogo');
        });
    }

    public function test_somente_rt_vigente_com_2fa_real_e_revalidacao(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $ei = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $unassigned = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $missing = $this->requestFor(Membership::PNAE_NUTRITIONIST, verified: false);
        $expired = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $denied = [$qt, $ei, $unassigned];
        foreach (['municipal_manager', 'school_director', 'school_secretary', 'teacher', 'psicologo'] as $role) {
            $denied[] = $this->requestFor($role, [self::ESCOLA_A1]);
        }
        $this->tenant(function (Connection $db) use ($rt, $qt, $ei, $missing, $expired, $denied): void {
            $this->assignment($db, $rt);
            $this->assignment($db, $qt, 2);
            $this->assignment($db, $ei, 3);
            $service = app(CatalogoOrientacaoAlimentarService::class);
            $v = $service->criarRascunho($rt);
            $this->assertTrue(Gate::forUser($rt->user())->allows('managePnaeMealCatalog', [School::class, $this->municipioA]));
            foreach ($denied as $request) {
                $this->refused(fn () => $service->criarRascunho($request), self::NO_AUTHORITY);
                $this->refused(fn () => $service->incluirItem($request, $v, 1, 1, 'Item fictício'), self::NO_AUTHORITY);
                $this->refused(fn () => $service->publicar($request, $v), self::NO_AUTHORITY);
            }
            foreach ([$missing, $expired, Request::create('/teste')] as $request) {
                $this->forbidden(fn () => $service->publicar($request, $v));
            }
            Gate::before(function (User $user, string $ability) use ($rt): ?bool {
                if ($ability === 'managePnaeMealCatalog' && $user->id === $rt->user()->id) {
                    $calls = (int) $rt->attributes->get('calls', 0) + 1;
                    $rt->attributes->set('calls', $calls);
                    if ($calls === 3) {
                        Membership::query()->where('user_id', $user->id)->sole()->forceFill(['status' => 'inactive'])->save();
                    }
                }

                return null;
            });
            $this->refused(fn () => $service->incluirItem($rt, $v, 1, 1, 'Item fictício'), self::NO_AUTHORITY);
            $this->assertSame(0, $db->table(self::ITEMS)->count());
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_art_expirada_e_bypass_nao_conferem_autoridade(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST, verified: false);
        $actor = $rt->user();
        $actor->forceFill(['email' => 'admin@usuarios.astuti.invalid'])->save();
        $rt->server->set('HTTPS', 'on');
        $rt->server->set('REMOTE_ADDR', '8.8.4.4');
        $previous = config('auth.development_admin');
        $environment = app()->environment();
        $configuredEnvironment = config('app.env');
        try {
            app()->detectEnvironment(fn () => 'local');
            config()->set('app.env', 'local');
            config()->set('auth.development_admin', [
                'enabled' => true, 'ip' => '8.8.4.4', 'expires_at' => (string) now()->addHour()->getTimestamp(),
            ]);
            app(DevelopmentAdminAccess::class)->start($rt, $actor);
            $this->assertTrue(app(TwoFactorSession::class)->isRecentlyVerified($rt, $actor));
            $this->assertFalse(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($rt, $actor));
            $this->tenant(function (Connection $db) use ($rt, $actor): void {
                $this->assignment($db, $rt, 1, ['valid_from' => '2027-02-01', 'credential_valid_until' => '2027-02-28']);
                $service = app(CatalogoOrientacaoAlimentarService::class);
                $this->forbidden(fn () => $service->criarRascunho($rt));
                app(TwoFactorSession::class)->markVerified($rt, $actor);
                $this->refused(fn () => $service->criarRascunho($rt), self::NO_AUTHORITY);
                $this->assertSame(0, $db->table(self::VERSIONS)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_falha_de_auditoria_reverte_as_tres_operacoes(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($rt): void {
            $this->assignment($db, $rt);
            $service = app(CatalogoOrientacaoAlimentarService::class);
            $audit = app(AuditTrail::class);
            $fail = function (): void {
                $this->mock(AuditTrail::class, function ($mock): void {
                    $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
                });
            };
            $fail();
            $this->auditFailure(fn () => $service->criarRascunho($rt));
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            app()->instance(AuditTrail::class, $audit);
            $v = $service->criarRascunho($rt);
            $fail();
            $this->auditFailure(fn () => $service->incluirItem($rt, $v, 1, 1, 'Item fictício'));
            $this->assertSame(0, $db->table(self::ITEMS)->count());
            app()->instance(AuditTrail::class, $audit);
            $service->incluirItem($rt, $v, 1, 1, 'Item fictício');
            $fail();
            $this->auditFailure(fn () => $service->publicar($rt, $v));
            $this->assertSame('draft', $db->table(self::VERSIONS)->sole()->status);
            $this->assertSame(2, $this->audits($db)->count());
        });
    }

    public function test_concorrencia_real_numeracao_publicacao_item_e_encerramento_rt(): void
    {
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $manager = $this->requestFor('municipal_manager');
        app(TenantContext::class)->runFor($this->municipioA, function () use ($rt, $manager): void {
            $db = DB::connection('tenant');
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            $this->assertSame(0, $db->table(self::ITEMS)->count());
            $this->assertSame(0, $db->table(AtribuicaoNutricionistaService::TABLE)->count());
            $process = null;
            try {
                $rtId = $this->assignment($db, $rt);
                $service = app(CatalogoOrientacaoAlimentarService::class);
                $db->beginTransaction();
                $this->assertSame(1, $service->criarRascunho($rt));
                $name = 'pnae_catalogo_'.Str::random(12);
                $process = $this->concurrentOperation($rt, $name, 'create');
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $this->assertOutput($process, '2');

                $service->incluirItem($rt, 1, 1, 1, 'Item fictício A');
                // Publicação por DML direto detém o lock da versão, sem
                // advisory. Prova a segunda barreira além do serviço.
                $db->beginTransaction();
                $db->table(self::VERSIONS)->where('catalog_version', 1)->update(['status' => 'published', 'published_by' => $rt->user()->id]);
                $name = 'pnae_catalogo_'.Str::random(12);
                $process = $this->concurrentOperation($rt, $name, 'include', 1);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $this->assertOutput($process, 'versao_catalogo_publicada');
                $this->assertSame(1, $db->table(self::ITEMS)->where('catalog_version', 1)->count());

                $rawVersion = $service->criarRascunho($rt);
                $service->incluirItem($rt, $rawVersion, 1, 1, 'Item fictício A');
                $db->beginTransaction();
                $service->publicar($rt, $rawVersion);
                $name = 'pnae_catalogo_'.Str::random(12);
                $process = $this->concurrentOperation($rt, $name, 'raw_include', $rawVersion);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $this->assertOutput($process, '23514');
                $this->assertSame(1, $db->table(self::ITEMS)->where('catalog_version', $rawVersion)->count());

                $service->incluirItem($rt, 2, 1, 1, 'Item fictício A');
                $db->beginTransaction();
                $service->publicar($rt, 2);
                $name = 'pnae_catalogo_'.Str::random(12);
                $process = $this->concurrentOperation($rt, $name, 'publish', 2);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $this->assertOutput($process, '2');
                $this->assertSame(1, $this->audits($db)->where('action', CatalogoOrientacaoAlimentarService::AUDIT_TYPE.'.published')->where('auditable_id', '2')->count());

                $v = $service->criarRascunho($rt);
                $service->incluirItem($rt, $v, 1, 1, 'Item fictício A');
                $db->beginTransaction();
                app(AtribuicaoNutricionistaService::class)->encerrar($manager, $rtId, '2027-03-01');
                $name = 'pnae_catalogo_'.Str::random(12);
                $process = $this->concurrentOperation($rt, $name, 'publish', $v);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $this->assertOutput($process, self::NO_AUTHORITY);
                $this->assertSame('draft', $db->table(self::VERSIONS)->where('catalog_version', $v)->value('status'));
            } finally {
                if ($process !== null && $process->isRunning()) {
                    $process->stop(1);
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                // Apenas bases descartáveis validadas no setUp.
                $db->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions');
                $db->statement('TRUNCATE TABLE pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    private function awaitBlocked(Connection $db, Process $process, string $name): void
    {
        $deadline = microtime(true) + 10;
        $waiting = false;
        do {
            $db->selectOne('SELECT pg_stat_clear_snapshot()');
            $waiting = (int) $db->selectOne(<<<'SQL'
                SELECT CAST(EXISTS (
                    SELECT 1 FROM pg_stat_activity a
                    WHERE a.application_name = ?
                      AND pg_backend_pid() = ANY(pg_blocking_pids(a.pid))
                ) AS integer) AS waiting
                SQL, [$name])->waiting === 1;
            if (! $waiting && $process->isRunning()) {
                usleep(20000);
            }
        } while (! $waiting && $process->isRunning() && microtime(true) < $deadline);
        $this->assertTrue($waiting, 'A segunda operação deve aguardar a primeira.');
        $this->assertTrue($process->isRunning());
    }

    private function assertOutput(Process $process, string $expected): void
    {
        $process->wait();
        $this->assertSame(0, $process->getExitCode());
        $this->assertSame($expected, trim($process->getOutput()));
    }

    private function concurrentOperation(Request $request, string $name, string $operation, int $version = 0): Process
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
                    $service = app(\App\AlimentacaoEscolar\CatalogoOrientacaoAlimentarService::class);
                    echo match ($input['operation']) {
                        'create' => $service->criarRascunho($request),
                        'publish' => $service->publicar($request, $input['version']),
                        'include' => $service->incluirItem($request, $input['version'], 2, 2, 'Item fictício B'),
                        'raw_include' => $db->table('meal_orientation_catalog')->insert([
                            'catalog_version' => $input['version'], 'code' => 2, 'action_kind' => 2,
                            'operational_label' => 'Item fictício B',
                        ]),
                    };
                });
                exit(0);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                echo $exception->errors()['catalogo_orientacao'][0] ?? 'recusa_inesperada';
            } catch (\Illuminate\Database\QueryException $exception) {
                echo $exception->getCode();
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
            'operation' => $operation, 'version' => $version, 'name' => $name,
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
        $request = Request::create('/teste-catalogo-orientacao', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('catalogo-orientacao', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function assignment(Connection $db, Request $request, int $type = 1, array $changes = []): string
    {
        $id = (string) Str::uuid();
        $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
            'id' => $id, 'user_id' => $request->user()->id, 'assignment_type' => $type,
            'crn_region' => 8, 'crn_number' => '900001', 'credential_number' => 'DOC-FICTICIO',
            'credential_valid_until' => '2027-12-31', 'designation_reference' => 'Portaria fictícia',
            'direct_individual_employment' => $type === 1, 'valid_from' => '2027-03-01',
            'recorded_by' => $this->auditFixtureUser->id, ...$changes,
        ]);

        return $id;
    }

    private function audits(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('auditable_type', CatalogoOrientacaoAlimentarService::AUDIT_TYPE);
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['catalogo_orientacao']);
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

}
