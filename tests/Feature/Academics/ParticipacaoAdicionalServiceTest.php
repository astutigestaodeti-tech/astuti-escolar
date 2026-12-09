<?php

namespace Tests\Feature\Academics;

use App\Academics\AdditionalParticipationService;
use App\Academics\EnrollmentAllocationHistory;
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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TwoMunicipalityTestCase;

class ParticipacaoAdicionalServiceTest extends TwoMunicipalityTestCase
{
    private const TABLE = AdditionalParticipationService::TABLE;

    public function test_registro_duas_escolas_idempotencia_encerramento_e_auditoria_minima(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1, self::ESCOLA_A2]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $class, $student, $year] = $this->fixture($db);
            $service = app(AdditionalParticipationService::class);
            $id = $service->registrar($request, $entry, $class, '2027-04-01');
            $this->assertSame($id, $service->registrar($request, $entry, $class, '2027-04-01'));
            $row = $db->table(self::TABLE)->where('id', $id)->first();
            $this->assertSame(self::ESCOLA_A1, $row->school_id);
            $this->assertSame(self::ESCOLA_A2, $row->offering_school_id);
            $this->assertSame($request->user()->id, $row->recorded_by);
            $this->assertSame(5, (int) $row->class_type);
            $this->assertSame(1, $this->audits($db)->count());
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-02'), 'conflito_participacao_adicional');
            $this->refused(fn () => $service->encerrar($request, $id, '2027-03-31'), 'fim_fora_da_vigencia');
            $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
            $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
            $this->refused(fn () => $service->encerrar($request, $id, '2027-05-02'), 'participacao_ja_encerrada');
            $next = $service->registrar($request, $entry, $class, '2027-05-01');
            $this->assertNotSame($id, $next);
            $this->assertSame(2, $db->table(self::TABLE)->count());
            $this->assertSame(3, $this->audits($db)->count());
            $audit = $this->audits($db)->where('action', AdditionalParticipationService::AUDIT_TYPE.'.registered')
                ->where('auditable_id', $id)->sole();
            $this->assertSame($request->user()->id, $audit->user_id);
            $data = json_decode($audit->after, true, flags: JSON_THROW_ON_ERROR);
            $this->assertEquals([
                'id' => $id, 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'offering_school_id' => self::ESCOLA_A2, 'school_year_id' => $year,
                'school_class_id' => $class, 'class_type' => 5, 'valid_from' => '2027-04-01',
                'valid_until' => null, 'reason_code' => 'registro',
            ], $data);
            $this->assertArrayNotHasKey('student_id', $data);
            $this->assertStringNotContainsString($student, $audit->after);
            $this->assertStringNotContainsString('Aluno fictício', $audit->after);
        });
    }

    public function test_gate_nas_duas_escolas_e_segundo_fator_real(): void
    {
        $origin = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $offering = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1, self::ESCOLA_A2]);
        $manager = $this->requestFor('municipal_manager');
        $missing = $this->requestFor('municipal_manager', verified: false);
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($origin, $offering, $teacher, $manager, $missing, $expired): void {
            [$entry, $class] = $this->fixture($db);
            $service = app(AdditionalParticipationService::class);
            foreach ([$origin, $offering, $teacher, $missing, $expired] as $request) {
                $this->forbidden(fn () => $service->registrar($request, $entry, $class, '2027-04-01'));
            }
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $this->audits($db)->count());
            $id = $service->registrar($manager, $entry, $class, '2027-04-01');
            foreach ([$origin, $offering, $teacher, $missing, $expired] as $request) {
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
            }
            $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_excecao_de_desenvolvimento_real_nao_autoriza_participacao(): void
    {
        $request = $this->requestFor('municipal_manager', verified: false);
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
                [$entry, $class] = $this->fixture($db);
                $service = app(AdditionalParticipationService::class);
                $this->forbidden(fn () => $service->registrar($request, $entry, $class, '2027-04-01'));
                app(TwoFactorSession::class)->markVerified($request, $user);
                $id = $service->registrar($request, $entry, $class, '2027-04-01');
                $request->session()->forget('astuti.two_factor');
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
                $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
                $this->assertSame(1, $this->audits($db)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_mesma_escola_e_tipo_censitario_no_fuso_da_aplicacao(): void
    {
        $request = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $class] = $this->fixture($db, offeringSchool: self::ESCOLA_A1, type: 4);
            $service = app(AdditionalParticipationService::class);
            $db->table('school_class_census')->where('school_class_id', $class)->update(['updated_at' => '2027-04-02 02:30:00+00']);
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-03-31'), 'tipo_da_turma_nao_comprovado_na_data');
            $id = $service->registrar($request, $entry, $class, '2027-04-01');
            $this->assertSame(4, (int) $db->table(self::TABLE)->where('id', $id)->value('class_type'));
        });
    }

    public function test_recusa_tipo_sem_evidencia_data_e_vinculo_sem_alocacao_ou_encerrado(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $class] = $this->fixture($db);
            $service = app(AdditionalParticipationService::class);
            foreach (['2027-01-31', '2027-12-18'] as $date) {
                $this->refused(fn () => $service->registrar($request, $entry, $class, $date), 'inicio_fora_da_vigencia');
            }
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-02-30'), 'data_invalida');
            $db->table('student_enrollments')->where('id', $entry)->update(['started_at' => '2027-04-02']);
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'inicio_fora_da_vigencia');
            $db->table('student_enrollments')->where('id', $entry)->update(['started_at' => '2027-02-01']);
            $db->table('school_class_census')->where('school_class_id', $class)->update(['class_type' => 6]);
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'tipo_da_turma_ofertante_invalido');
            $db->table('school_class_census')->where('school_class_id', $class)->update(['class_type' => null]);
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'tipo_da_turma_nao_comprovado_na_data');
            $db->table('school_class_census')->where('school_class_id', $class)->delete();
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'tipo_da_turma_nao_comprovado_na_data');
            $db->table(EnrollmentAllocationHistory::TABLE)->where('enrollment_id', $entry)->delete();
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'alocacao_curricular_nao_comprovada');
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-05-01']);
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'vinculo_curricular_encerrado_ou_transferido');
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $this->audits($db)->count());
        });
    }

    public function test_conflito_legado_por_alocacao_historica_e_cadastro_inconclusivo(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $class, $student, $year] = $this->fixture($db);
            $legacy = (string) Str::uuid();
            $db->table('student_enrollments')->insert([
                'id' => $legacy, 'student_id' => $student, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $year, 'school_class_id' => $class, 'status' => 'active',
                'started_at' => '2027-03-01',
            ]);
            $service = app(AdditionalParticipationService::class);
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'conflito_matricula_legada');
            $db->table('student_enrollments')->where('id', $legacy)->update([
                'school_class_id' => null, 'status' => 'left_network', 'ended_at' => '2027-05-01',
            ]);
            $this->allocation($db, $legacy, self::ESCOLA_A2, $year, $class, 5, '2027-03-01', '2027-05-01');
            $this->refused(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), 'conflito_matricula_legada');
            $id = $service->registrar($request, $entry, $class, '2027-05-01');
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-06-01']);
            $this->refused(fn () => $service->encerrar($request, $id, '2027-06-02'), 'fim_fora_da_vigencia');
            $this->assertSame($id, $service->encerrar($request, $id, '2027-06-01'));
        });
    }

    public function test_falha_de_auditoria_reverte_gravacao_e_encerramento(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $class] = $this->fixture($db);
            $service = app(AdditionalParticipationService::class);
            $audit = app(AuditTrail::class);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->registrar($request, $entry, $class, '2027-04-01'));
            $this->assertSame(0, $db->table(self::TABLE)->count());
            app()->instance(AuditTrail::class, $audit);
            $id = $service->registrar($request, $entry, $class, '2027-04-01');
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->encerrar($request, $id, '2027-05-01'));
            $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_concorrencia_real_duas_conexoes_serializa_turma_e_impede_duplicacao(): void
    {
        $request = $this->requestFor('municipal_manager');
        app(TenantContext::class)->runFor($this->municipioA, function () use ($request): void {
            $db = DB::connection('tenant');
            config()->set('database.connections.participation_concurrent', $db->getConfig());
            DB::purge('participation_concurrent');
            $second = DB::connection('participation_concurrent');
            try {
                [$entry, $class] = $db->transaction(fn () => $this->fixture($db));
                $service = app(AdditionalParticipationService::class);
                $second->beginTransaction();
                $second->table('school_classes')->where('id', $class)->lockForUpdate()->first();
                $db->statement("SET lock_timeout = '150ms'");
                $this->sqlState(fn () => $service->registrar($request, $entry, $class, '2027-04-01'), ['55P03']);
                $second->rollBack();
                $db->statement('RESET lock_timeout');
                $this->assertSame(0, $db->table(self::TABLE)->count());

                $second->statement("SET lock_timeout = '150ms'");
                $db->beginTransaction();
                $id = $service->registrar($request, $entry, $class, '2027-04-01');
                $row = (array) $db->table(self::TABLE)->where('id', $id)->first();
                $duplicate = [...$row, 'id' => (string) Str::uuid()];
                $this->sqlState(fn () => $second->table(self::TABLE)->insert($duplicate), ['55P03']);
                $db->commit();
                $this->sqlState(fn () => $second->table(self::TABLE)->insert($duplicate), ['23505', '23P01']);
                $this->assertSame($id, $service->registrar($request, $entry, $class, '2027-04-01'));
                $this->assertSame(1, $db->table(self::TABLE)->count());
                $this->assertSame(1, $this->audits($db)->count());
            } finally {
                if ($second->transactionLevel() > 0) {
                    $second->rollBack();
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('participation_concurrent');
                $db->statement('RESET lock_timeout');
                $db->table(self::TABLE)->delete();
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
        $request = Request::create('/teste-participacao', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('participacao', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function fixture(Connection $db, string $offeringSchool = self::ESCOLA_A2, int $type = 5): array
    {
        $year = (string) Str::uuid();
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $curricular = (string) Str::uuid();
        $offering = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);
        foreach ([[$curricular, self::ESCOLA_A1, 6], [$offering, $offeringSchool, $type]] as [$class, $school, $classType]) {
            $db->table('school_classes')->insert([
                'id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                'name' => 'Turma fictícia '.Str::random(8), 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
            $db->table('school_class_census')->insert([
                'school_class_id' => $class, 'census_code' => strtoupper(Str::random(20)), 'class_type' => $classType,
                'updated_at' => '2027-03-01 12:00:00+00',
            ]);
        }
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício participação']);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'school_class_id' => $curricular, 'status' => 'active', 'started_at' => '2027-02-01',
        ]);
        $this->allocation($db, $entry, self::ESCOLA_A1, $year, $curricular, 6, '2027-03-01', null);

        return [$entry, $offering, $student, $year];
    }

    private function allocation(Connection $db, string $entry, string $school, string $year, string $class, int $type, string $start, ?string $end): void
    {
        $db->table(EnrollmentAllocationHistory::TABLE)->insert([
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => $school,
            'school_year_id' => $year, 'school_class_id' => $class, 'class_type' => $type,
            'valid_from' => $start, 'valid_until' => $end, 'recorded_by' => $this->auditFixtureUser->id,
            'recorded_at' => now(), 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
        ]);
    }

    private function audits(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('auditable_type', AdditionalParticipationService::AUDIT_TYPE);
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['participacao']);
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
