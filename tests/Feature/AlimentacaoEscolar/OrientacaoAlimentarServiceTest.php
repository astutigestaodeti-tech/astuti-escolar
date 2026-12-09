<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\Audit\AuditTrail;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TwoMunicipalityTestCase;

final class OrientacaoAlimentarServiceTest extends TwoMunicipalityTestCase
{
    private const CATALOG = OrientacaoAlimentarService::CATALOG;

    private const ORIENTATIONS = OrientacaoAlimentarService::ORIENTATIONS;

    private const ITEMS = OrientacaoAlimentarService::ITEMS;

    public function test_registro_pendente_idempotente_encerramento_e_auditoria_minima(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request, $secretary): void {
            [$entry, $student, $year] = $this->fixture($db);
            $this->catalogFixture($db);
            $service = app(OrientacaoAlimentarService::class);
            $id = $service->registrar($request, $entry, '2027-04-01', $this->items());
            $this->assertSame($id, $service->registrar($secretary, $entry, '2027-04-01', array_reverse($this->items())));
            $row = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->assertSame('pending', $row->status);
            $this->assertSame($request->user()->id, $row->recorded_by);
            $this->assertNull($row->confirmed_by);
            $this->assertNull($row->confirmed_at);
            $this->assertSame(1, (int) $row->reason_code);
            $this->assertSame(2, $db->table(self::ITEMS)->where('orientation_id', $id)->count());
            $this->assertSame(1, $this->audits($db)->count());
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-02', $this->items()), 'orientacao_aberta_exige_encerramento');
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', [['catalog_version' => 2, 'code' => 900001]]), 'orientacao_aberta_exige_encerramento');
            $this->refused(fn () => $service->encerrar($request, $id, '2027-03-31'), 'fim_fora_da_vigencia');

            $this->assertSame($id, $service->encerrar($secretary, $id, '2027-05-01'));
            $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
            $this->refused(fn () => $service->encerrar($request, $id, '2027-05-02'), 'orientacao_ja_encerrada');
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-30', $this->items()), 'conflito_vigencia_orientacao');
            $next = $service->registrar($secretary, $entry, '2027-05-01', [['catalog_version' => 2, 'code' => 900001]]);
            $this->assertNotSame($id, $next);
            $this->assertSame(2, (int) $db->table(self::ORIENTATIONS)->where('id', $next)->value('reason_code'));
            $this->assertSame(3, $this->audits($db)->count());
            $this->assertSame(2, $db->table(self::ITEMS)->where('orientation_id', $id)->count());

            $expected = [
                'id' => $id, 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'status' => 'pending', 'valid_from' => '2027-04-01',
                'valid_until' => null, 'item_count' => 2,
            ];
            $registered = $this->audits($db)->where('action', OrientacaoAlimentarService::AUDIT_TYPE.'.registered')->where('auditable_id', $id)->sole();
            $closed = $this->audits($db)->where('action', OrientacaoAlimentarService::AUDIT_TYPE.'.closed')->where('auditable_id', $id)->sole();
            $this->assertEquals($expected, json_decode($registered->after, true, flags: JSON_THROW_ON_ERROR));
            $this->assertEquals([...$expected, 'status' => 'closed', 'valid_until' => '2027-05-01'], json_decode($closed->after, true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame($secretary->user()->id, $closed->user_id);
            foreach ($this->audits($db)->get() as $audit) {
                foreach (['900001', '900002', 'catalog_version', 'Aluno fictício', $student] as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $audit->after);
                }
            }
        });
    }

    public function test_catalogo_vazio_codigos_inexistentes_duplicados_e_formato_invalido(): void
    {
        $request = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $service = app(OrientacaoAlimentarService::class);
            $this->assertSame(0, $db->table(self::CATALOG)->count());
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()), 'catalogo_indisponivel_ou_codigo_invalido');
            $this->catalogFixture($db);
            foreach ([
                [],
                [['catalog_version' => 0, 'code' => 900001]],
                [['catalog_version' => 1, 'code' => 2147483648]],
                [['catalog_version' => 1, 'code' => '900001']],
                [['catalog_version' => 1, 'code' => 900001, 'texto' => 'proibido']],
            ] as $invalid) {
                $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', $invalid), 'itens_catalogo_obrigatorios_ou_invalidos');
            }
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', [
                ['catalog_version' => 1, 'code' => 900001], ['catalog_version' => 2, 'code' => 900001],
            ]), 'codigo_catalogo_duplicado');
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', [
                ['catalog_version' => 2, 'code' => 900002],
            ]), 'catalogo_indisponivel_ou_codigo_invalido');
            $this->assertSame(0, $db->table(self::ORIENTATIONS)->count());
            $this->assertSame(0, $db->table(self::ITEMS)->count());
            $this->assertSame(0, $this->audits($db)->count());
            $this->assertSame(3, $db->table(self::CATALOG)->count());
        });
    }

    public function test_escopo_gestao_sem_vinculo_professor_2fa_e_confirmacao_bloqueada(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $other = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $manager = $this->requestFor('municipal_manager', [self::ESCOLA_A1]);
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $missing = $this->requestFor('school_director', [self::ESCOLA_A1], verified: false);
        $expired = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($director, $secretary, $other, $manager, $teacher, $missing, $expired): void {
            [$entry, , , $outside] = $this->fixture($db);
            $this->catalogFixture($db);
            $service = app(OrientacaoAlimentarService::class);
            $denied = [$other, $manager, $teacher, $missing, $expired];
            foreach ($denied as $request) {
                $this->forbidden(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()));
            }
            $this->forbidden(fn () => $service->registrar($director, $outside, '2027-04-01', $this->items()));
            $id = $service->registrar($director, $entry, '2027-04-01', $this->items());
            foreach ($denied as $request) {
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
            }
            foreach ([$director, $secretary, $other, $manager, $teacher] as $request) {
                foreach ([$id, (string) Str::uuid()] as $target) {
                    $this->refused(fn () => $service->confirmar($request, $target, 1, '2027-02-01'), 'confirmacao_sem_autoridade_tecnica_configurada');
                }
            }
            foreach ([$missing, $expired, Request::create('/teste')] as $request) {
                foreach ([$id, (string) Str::uuid()] as $target) {
                    $this->forbidden(fn () => $service->confirmar($request, $target, 1, '2027-02-01'));
                }
            }
            $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
            $this->assertSame(1, $this->audits($db)->count());
            Gate::before(function (User $user, string $ability) use ($secretary): ?bool {
                if ($user->id === $secretary->user()->id && $ability === 'viewMealAllergyNames') {
                    $secretary->session()->forget('astuti.two_factor');
                }

                return null;
            });
            $this->forbidden(fn () => $service->encerrar($secretary, $id, '2027-05-01'));
            $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_bypass_real_nao_autoriza_operacoes(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1], verified: false);
        $user = $request->user();
        $user->forceFill(['email' => 'admin@usuarios.astuti.invalid'])->save();
        $request->server->set('HTTPS', 'on');
        $request->server->set('REMOTE_ADDR', '8.8.4.4');
        $previous = config('auth.development_admin');
        $environment = app()->environment();
        $configuredEnvironment = config('app.env');
        try {
            app()->detectEnvironment(fn () => 'local');
            config()->set('app.env', 'local');
            config()->set('auth.development_admin', [
                'enabled' => true, 'ip' => '8.8.4.4',
                'expires_at' => (string) now()->addHour()->getTimestamp(),
            ]);
            app(DevelopmentAdminAccess::class)->start($request, $user);
            $this->assertTrue(app(TwoFactorSession::class)->isRecentlyVerified($request, $user));
            $this->assertFalse(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($request, $user));
            $this->tenant(function (Connection $db) use ($request, $user): void {
                [$entry] = $this->fixture($db);
                $this->catalogFixture($db);
                $service = app(OrientacaoAlimentarService::class);
                $this->forbidden(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()));
                app(TwoFactorSession::class)->markVerified($request, $user);
                $id = $service->registrar($request, $entry, '2027-04-01', $this->items());
                $request->session()->forget('astuti.two_factor');
                $this->forbidden(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()));
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
                $this->forbidden(fn () => $service->confirmar($request, $id, 1, '2027-02-01'));
                $this->assertSame(1, $this->audits($db)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_vigencia_transferencia_e_encerramento_administrativo(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, , $year] = $this->fixture($db);
            $this->catalogFixture($db);
            $service = app(OrientacaoAlimentarService::class);
            $this->refused(fn () => $service->registrar($request, $entry, '2027-02-30', $this->items()), 'data_invalida');
            foreach (['2027-01-31', '2027-02-01', '2027-12-18'] as $date) {
                $this->refused(fn () => $service->registrar($request, $entry, $date, $this->items()), 'inicio_fora_da_vigencia');
            }
            $db->table('school_years')->where('id', $year)->update(['status' => 'completed']);
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()), 'ano_letivo_indisponivel');
            $db->table('school_years')->where('id', $year)->update(['status' => 'active']);
            $id = $service->registrar($request, $entry, '2027-04-01', $this->items());
            $this->refused(fn () => $service->encerrar($request, $id, '2027-12-19'), 'fim_fora_da_vigencia');
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-06-01']);
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()), 'vinculo_inativo_ou_encerrado');
            $this->refused(fn () => $service->encerrar($request, $id, '2027-06-02'), 'fim_fora_da_vigencia');
            $this->assertSame($id, $service->encerrar($request, $id, '2027-06-01'));
            $this->assertSame('closed', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
        });
    }

    public function test_encerramento_preserva_confirmacao_preexistente_sem_conferir_autoridade(): void
    {
        $request = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $this->catalogFixture($db);
            $service = app(OrientacaoAlimentarService::class);
            $id = $service->registrar($request, $entry, '2027-04-01', $this->items());
            // Fixture de schema pelo papel de migração, não uma confirmação
            // acessível pela aplicação nem uma atribuição técnica inventada.
            $db->table(self::ORIENTATIONS)->where('id', $id)->update([
                'status' => 'confirmed', 'confirmed_by' => $this->auditFixtureUser->id,
                'confirmed_at' => $db->raw('clock_timestamp()'),
                'confirmation_basis' => 1, 'confirmation_document_date' => '2000-01-01',
            ]);
            $before = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->refused(fn () => $service->confirmar($request, $id, 1, '2027-02-01'), 'confirmacao_sem_autoridade_tecnica_configurada');
            $this->refused(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()), 'orientacao_aberta_exige_encerramento');
            $service->encerrar($request, $id, '2027-04-01');
            $after = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->assertSame('closed', $after->status);
            $this->assertSame($before->confirmed_by, $after->confirmed_by);
            $this->assertSame($before->confirmed_at, $after->confirmed_at);
            $this->assertSame(2, $db->table(self::ITEMS)->where('orientation_id', $id)->count());
            $this->assertSame(2, $this->audits($db)->count());
        });
    }

    public function test_falha_auditoria_reverte_cabecalho_itens_e_encerramento(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $this->catalogFixture($db);
            $service = app(OrientacaoAlimentarService::class);
            $audit = app(AuditTrail::class);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()));
            $this->assertSame(0, $db->table(self::ORIENTATIONS)->count());
            $this->assertSame(0, $db->table(self::ITEMS)->count());
            app()->instance(AuditTrail::class, $audit);
            $id = $service->registrar($request, $entry, '2027-04-01', $this->items());
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->encerrar($request, $id, '2027-05-01'));
            $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
            $this->assertNull($db->table(self::ORIENTATIONS)->where('id', $id)->value('valid_until'));
            $this->assertSame(2, $db->table(self::ITEMS)->count());
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_concorrencia_real_trava_vinculo_e_impede_dupla_orientacao(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        app(TenantContext::class)->runFor($this->municipioA, function () use ($request): void {
            $db = DB::connection('tenant');
            config()->set('database.connections.orientacao_concurrent', $db->getConfig());
            DB::purge('orientacao_concurrent');
            $second = DB::connection('orientacao_concurrent');
            try {
                [$entry] = $db->transaction(function () use ($db): array {
                    $this->catalogFixture($db);

                    return $this->fixture($db);
                });
                $service = app(OrientacaoAlimentarService::class);
                $second->beginTransaction();
                $second->table('student_enrollments')->where('id', $entry)->lockForUpdate()->first();
                $db->statement("SET lock_timeout = '150ms'");
                $this->sqlState(fn () => $service->registrar($request, $entry, '2027-04-01', $this->items()), ['55P03']);
                $second->rollBack();
                $db->statement('RESET lock_timeout');
                $this->assertSame(0, $db->table(self::ORIENTATIONS)->count());

                $second->statement("SET lock_timeout = '150ms'");
                $db->beginTransaction();
                $id = $service->registrar($request, $entry, '2027-04-01', $this->items());
                $row = (array) $db->table(self::ORIENTATIONS)->where('id', $id)->first();
                unset($row['creation_xact'], $row['creation_transaction_at']);
                $duplicate = [...$row, 'id' => (string) Str::uuid()];
                $this->sqlState(fn () => $second->table(self::ORIENTATIONS)->insert($duplicate), ['55P03']);
                $db->commit();
                $this->sqlState(fn () => $second->table(self::ORIENTATIONS)->insert($duplicate), ['23505', '23P01']);
                $this->assertSame($id, $service->registrar($request, $entry, '2027-04-01', $this->items()));
                $this->assertSame(1, $db->table(self::ORIENTATIONS)->count());
                $this->assertSame(2, $db->table(self::ITEMS)->count());
                $this->assertSame(1, $this->audits($db)->count());

                $second->beginTransaction();
                $second->table(self::ORIENTATIONS)->where('id', $id)->lockForUpdate()->first();
                $db->statement("SET lock_timeout = '150ms'");
                $this->sqlState(fn () => $service->encerrar($request, $id, '2027-05-01'), ['55P03']);
                $second->rollBack();
                $db->statement('RESET lock_timeout');
                $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
                $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
                $this->assertSame(2, $this->audits($db)->count());
            } finally {
                if ($second->transactionLevel() > 0) {
                    $second->rollBack();
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('orientacao_concurrent');
                $db->statement('RESET lock_timeout');
                // Exclusivamente bases descartáveis validadas pelo setUp.
                $db->table(self::ITEMS)->delete();
                $db->table(self::ORIENTATIONS)->delete();
                $db->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions');
                $this->limparBaseTenantDescartavel();
            }
        });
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
        $request = Request::create('/teste-orientacao', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('orientacao', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $outside = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);
        foreach ([[$entry, $student, self::ESCOLA_A1], [$outside, (string) Str::uuid(), self::ESCOLA_A2]] as [$id, $person, $school]) {
            $db->table('students')->insert(['id' => $person, 'full_name' => 'Aluno fictício '.Str::random(8)]);
            $db->table('student_enrollments')->insert([
                'id' => $id, 'student_id' => $person, 'school_id' => $school,
                'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-15',
            ]);
        }

        return [$entry, $student, $year, $outside];
    }

    private function catalogFixture(Connection $db): void
    {
        // Conexão descartável de migração do TwoMunicipalityTestCase.
        // Códigos sintéticos, sem significado clínico ou alimentar.
        foreach ([1, 2] as $version) {
            if (! $db->table('meal_orientation_catalog_versions')->where('catalog_version', $version)->exists()) {
                $db->table('meal_orientation_catalog_versions')->insert([
                    'catalog_version' => $version, 'created_by' => $this->auditFixtureUser->id,
                ]);
            }
        }
        $db->table(self::CATALOG)->insert([
            ['catalog_version' => 1, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A'],
            ['catalog_version' => 1, 'code' => 900002, 'action_kind' => 2, 'operational_label' => 'Item fictício B'],
            ['catalog_version' => 2, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício C'],
        ]);
        $db->table('meal_orientation_catalog_versions')->whereIn('catalog_version', [1, 2])
            ->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);
    }

    private function items(): array
    {
        return [
            ['catalog_version' => 1, 'code' => 900001],
            ['catalog_version' => 1, 'code' => 900002],
        ];
    }

    private function audits(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('auditable_type', OrientacaoAlimentarService::AUDIT_TYPE);
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['orientacao']);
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
