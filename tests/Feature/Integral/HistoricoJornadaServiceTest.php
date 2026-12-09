<?php

namespace Tests\Feature\Integral;

use App\Audit\AuditTrail;
use App\Models\Tenant\SchoolYear;
use App\Models\User;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\TempoIntegral\HistoricoJornadaService;
use App\TempoIntegral\JornadaDaTurma;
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
use Tests\Support\TwoMunicipalityTestCase;

final class HistoricoJornadaServiceTest extends TwoMunicipalityTestCase
{
    private const VERSIONS = HistoricoJornadaService::VERSIONS;

    private const INTERVALS = HistoricoJornadaService::INTERVALS;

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

    public function test_registro_revisao_idempotencia_e_auditoria_atomica(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$year, $class] = $this->fixture($db);
            $service = app(HistoricoJornadaService::class);
            $intervals = $this->week();
            $id = $service->registrar($request, $class, '2027-04-01', 1, false, $intervals);
            $this->assertSame($id, $service->registrar($request, $class, '2027-04-01', 1, false, array_reverse($intervals)));
            $this->assertSame($id, $service->registrar($request, $class, '2027-04-15', 1, false, $intervals));
            $this->assertSame(1, $db->table(self::VERSIONS)->count());
            $this->assertSame(3, $db->table(self::INTERVALS)->count());
            $this->assertSame(1, $this->audits($db)->count());
            $row = $db->table(self::VERSIONS)->where('id', $id)->sole();
            $this->assertSame($request->user()->id, $row->recorded_by);
            $this->assertSame('registro', $row->reason);
            $this->assertSame(self::ESCOLA_A1, $row->school_id);
            $this->assertSame($year, $row->school_year_id);

            $next = $service->registrar($request, $class, '2027-05-01', 1, false, [
                ['weekday' => 1, 'start_minute' => 480, 'end_minute' => 840],
            ]);
            $this->assertNotSame($id, $next);
            $this->assertSame('2027-05-01', $db->table(self::VERSIONS)->where('id', $id)->value('valid_until'));
            $this->assertNull($db->table(self::VERSIONS)->where('id', $next)->value('valid_until'));
            $this->assertSame('revisao', $db->table(self::VERSIONS)->where('id', $next)->value('reason'));
            $this->assertSame(3, $db->table(self::INTERVALS)->where('version_id', $id)->count());
            $this->assertSame(2, $this->audits($db)->count());

            $audit = $this->audits($db)->where('auditable_id', $id)->sole();
            $this->assertSame($request->user()->id, $audit->user_id);
            $this->assertEquals([
                'id' => $id, 'school_class_id' => $class, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'previous_version_id' => null, 'valid_from' => '2027-04-01',
                'previous_valid_until' => null, 'interval_count' => 3, 'weekly_minutes' => 840,
                'reason_code' => 'registro',
            ], json_decode($audit->after, true, flags: JSON_THROW_ON_ERROR));
            $revision = json_decode($this->audits($db)->where('auditable_id', $next)->sole()->after, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($id, $revision['previous_version_id']);
            $this->assertSame('2027-05-01', $revision['previous_valid_until']);
            $this->assertSame(360, $revision['weekly_minutes']);
            $this->assertStringNotContainsString('Turma fictícia', $audit->after);
            $this->assertArrayNotHasKey('intervalos', $revision);
            $this->assertSame('08:00-15:00', $db->table('school_class_census')->where('school_class_id', $class)->value('schedule_monday'));
            $this->refused(fn () => $service->registrar($request, $class, '2027-04-30', 1, false, $intervals), 'inicio');
        });
    }

    public function test_validacao_por_dia_datas_e_ano_concluido_sem_gravar(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [$year, $class] = $this->fixture($db);
            $service = app(HistoricoJornadaService::class);
            foreach ([
                ['weekday' => 1, 'start_minute' => 481, 'end_minute' => 900],
                ['weekday' => 1, 'start_minute' => 480, 'end_minute' => 480],
                ['weekday' => 1, 'start_minute' => 1320, 'end_minute' => 120],
                ['weekday' => 1, 'start_minute' => -5, 'end_minute' => 900],
                ['weekday' => 1, 'start_minute' => 480, 'end_minute' => 1445],
                ['weekday' => 1, 'start_minute' => '480', 'end_minute' => 900],
                ['weekday' => 1, 'start_minute' => 480, 'end_minute' => 900, 'texto' => 'não permitido'],
            ] as $invalid) {
                $this->refused(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, [$invalid]), 'intervalos.1', 'Segunda-feira');
            }
            $this->refused(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, [
                ['weekday' => 2, 'start_minute' => 480, 'end_minute' => 900],
                ['weekday' => 2, 'start_minute' => 890, 'end_minute' => 930],
            ]), 'intervalos.2', 'Terça-feira');
            $this->refused(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, [
                ['weekday' => 8, 'start_minute' => 480, 'end_minute' => 900],
            ]), 'intervalos');
            $this->refused(fn () => $service->registrar($request, $class, '2027-04-01', 4, false, $this->week()), 'mediacao');
            $this->refused(fn () => $service->registrar($request, $class, '2027-04-01', 1, 'false', $this->week()), 'alternancia');
            foreach (['2027-02-30', '2027-01-31', '2027-02-28', '2027-12-18'] as $date) {
                $this->refused(fn () => $service->registrar($request, $class, $date, 1, false, $this->week()), 'inicio');
            }
            $db->table('school_years')->where('id', $year)->update(['status' => 'completed']);
            $this->refused(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()), 'school_year_id');
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            $this->assertSame(0, $db->table(self::INTERVALS)->count());
            $this->assertSame(0, $this->audits($db)->count());
        });
    }

    public function test_gate_escola_e_2fa_ausente_vencido_e_revalidado(): void
    {
        $own = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $other = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $missing = $this->requestFor('municipal_manager', verified: false);
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $manager = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($own, $other, $teacher, $missing, $expired, $manager): void {
            [, $class, $outside] = $this->fixture($db);
            $service = app(HistoricoJornadaService::class);
            foreach ([$other, $teacher, $missing, $expired] as $request) {
                $this->forbidden(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()));
            }
            $this->forbidden(fn () => $service->registrar($own, $outside, '2027-04-01', 1, false, $this->week()));
            $service->registrar($own, $class, '2027-04-01', 1, false, $this->week());
            $service->registrar($manager, $outside, '2027-04-01', 1, false, $this->week());
            $this->assertSame(2, $this->audits($db)->count());
            // Simula expiração entre a autorização inicial e as travas,
            // usando a sessão real, não um verificador de 2FA simulado.
            Gate::before(function (User $user, string $ability) use ($manager): ?bool {
                if ($user->id === $manager->user()->id && $ability === 'manageStudents') {
                    $manager->session()->forget('astuti.two_factor');
                }

                return null;
            });
            $this->forbidden(fn () => $service->registrar($manager, $outside, '2027-05-01', 2, false, $this->week()));
            $this->assertSame(2, $db->table(self::VERSIONS)->count());
            $this->assertSame(2, $this->audits($db)->count());
        });
    }

    public function test_bypass_real_nao_autoriza_nem_repeticao_identica(): void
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
                [, $class] = $this->fixture($db);
                $service = app(HistoricoJornadaService::class);
                $this->forbidden(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()));
                app(TwoFactorSession::class)->markVerified($request, $user);
                $service->registrar($request, $class, '2027-04-01', 1, false, $this->week());
                $request->session()->forget('astuti.two_factor');
                $this->forbidden(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()));
                $this->assertSame(1, $this->audits($db)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_falha_de_auditoria_reverte_nova_versao_intervalos_e_fechamento_anterior(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [, $class] = $this->fixture($db);
            $service = app(HistoricoJornadaService::class);
            $audit = app(AuditTrail::class);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()));
            $this->assertSame(0, $db->table(self::VERSIONS)->count());
            $this->assertSame(0, $db->table(self::INTERVALS)->count());
            app()->instance(AuditTrail::class, $audit);
            $id = $service->registrar($request, $class, '2027-04-01', 1, false, $this->week());
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->registrar($request, $class, '2027-05-01', 2, false, $this->week()));
            $this->assertNull($db->table(self::VERSIONS)->where('id', $id)->value('valid_until'));
            $this->assertSame(1, $db->table(self::VERSIONS)->count());
            $this->assertSame(3, $db->table(self::INTERVALS)->count());
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_leitura_versionada_no_corte_sem_regressao_do_fallback_e_com_consultas_fixas(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->committed(function (Connection $db) use ($request): void {
            [$year, $class, $outside] = $this->fixture($db);
            $ano = SchoolYear::query()->findOrFail($year);
            $reader = app(JornadaDaTurma::class);
            $service = app(HistoricoJornadaService::class);
            $today = today()->toDateString();
            $before = $reader->para($ano, [$class, $outside], $today);
            $historicalBefore = $reader->para($ano, [$class, $outside], '2027-02-20');
            $this->assertSame('cadastro_atual', $before[$class]['fonte']);
            $this->assertTrue($before[$class]['integral_comprovado']);
            $this->assertSame('desconhecido', $historicalBefore[$class]['estado']);
            $this->assertNull($historicalBefore[$class]['minutos_semana']);

            $service->registrar($request, $class, '2027-04-01', 1, false, $this->week());
            $service->registrar($request, $class, '2027-05-01', 1, false, [
                ['weekday' => 7, 'start_minute' => 1080, 'end_minute' => 1440],
            ]);
            // Mesmo dia: correção pode produzir uma versão anterior vazia,
            // nunca duas versões simultaneamente vigentes.
            $service->registrar($request, $class, '2027-06-01', 1, true, $this->week());
            $service->registrar($request, $class, '2027-06-01', 1, null, $this->week());
            $this->assertSame($before, $reader->para($ano, [$class, $outside], $today));
            $this->assertSame($historicalBefore, $reader->para($ano, [$class, $outside], '2027-02-20'));
            // Dados atuais contraditórios não contaminam a versão do corte.
            $db->table('school_classes')->where('id', $class)->update(['shift' => 'Manhã', 'daily_hours' => '4.0']);
            $db->table('school_class_census')->where('school_class_id', $class)->update(['mediation' => 2, 'alternance' => true]);
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $r = $reader->para($ano, [$class, $outside], '2027-04-30');
                $this->assertCount(5, $db->getQueryLog());
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertSame('historico_versionado', $r[$class]['fonte']);
            $this->assertSame('comprovado', $r[$class]['estado']);
            $this->assertSame(840, $r[$class]['minutos_semana']);
            $this->assertSame(420, $r[$class]['minutos_por_dia']['monday']);
            $this->assertTrue($r[$class]['integral_comprovado']);
            $this->assertNull($r[$class]['integral_indicado_legado']);
            $this->assertSame('cadastro_atual', $r[$outside]['fonte']);
            $this->assertSame('desconhecido', $r[$outside]['estado']);
            $next = $reader->para($ano, [$class], '2027-05-01')[$class];
            $this->assertSame('historico_versionado', $next['fonte']);
            $this->assertSame(360, $next['minutos_por_dia']['sunday']);
            $this->assertFalse($next['integral_comprovado']);
            $unknown = $reader->para($ano, [$class], '2027-06-01')[$class];
            $this->assertSame('historico_versionado', $unknown['fonte']);
            $this->assertSame('desconhecido', $unknown['estado']);
            $this->assertNull($unknown['integral_comprovado']);
            $this->assertNull($unknown['minutos_semana']);
            $this->assertContains(['codigo' => 'alternancia_nao_informada', 'dia' => null], $unknown['pendencias']);
            $this->assertSame('cadastro_atual', $reader->para($ano, [$class], '2027-12-18')[$class]['fonte']);
            $this->assertSame('divergente', $reader->avaliar(['monday' => ['08:00-24:00']], mediacao: 1)['estado']);

            // Versão sem cadastro censitário e sem horários nunca recorre
            // silenciosamente ao legado.
            $db->table('school_class_census')->where('school_class_id', $outside)->delete();
            $service->registrar($request, $outside, '2027-04-01', null, null, []);
            $empty = $reader->para($ano, [$outside], '2027-04-01')[$outside];
            $this->assertSame('historico_versionado', $empty['fonte']);
            $this->assertSame('desconhecido', $empty['estado']);
            $this->assertNull($empty['minutos_semana']);
        });
    }

    public function test_concorrencia_real_serializa_primeira_versao_e_respeita_exclusao(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->committed(function (Connection $db) use ($request): void {
            [, $class] = $this->fixture($db);
            config()->set('database.connections.jornada_concurrent', $db->getConfig());
            DB::purge('jornada_concurrent');
            $second = DB::connection('jornada_concurrent');
            try {
                $service = app(HistoricoJornadaService::class);
                $second->beginTransaction();
                $second->table('school_classes')->where('id', $class)->lockForUpdate()->first();
                $db->statement("SET lock_timeout = '150ms'");
                $this->sqlState(fn () => $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()), ['55P03']);
                $second->rollBack();
                $db->statement('RESET lock_timeout');
                $this->assertSame(0, $db->table(self::VERSIONS)->count());

                $second->statement("SET lock_timeout = '150ms'");
                $db->beginTransaction();
                $id = $service->registrar($request, $class, '2027-04-01', 1, false, $this->week());
                $row = (array) $db->table(self::VERSIONS)->where('id', $id)->first();
                unset($row['creation_xact'], $row['creation_transaction_at']);
                $duplicate = [...$row, 'id' => (string) Str::uuid()];
                $this->sqlState(fn () => $second->table(self::VERSIONS)->insert($duplicate), ['55P03']);
                $db->commit();
                $this->sqlState(fn () => $second->table(self::VERSIONS)->insert($duplicate), ['23505', '23P01']);
                $this->assertSame($id, $service->registrar($request, $class, '2027-04-01', 1, false, $this->week()));
                $this->assertSame(1, $db->table(self::VERSIONS)->count());
                $this->assertSame(3, $db->table(self::INTERVALS)->count());
                $this->assertSame(1, $this->audits($db)->count());
            } finally {
                if ($second->transactionLevel() > 0) {
                    $second->rollBack();
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('jornada_concurrent');
                $db->statement('RESET lock_timeout');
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

    private function committed(callable $callback): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function () use ($callback): void {
            $db = DB::connection('tenant');
            try {
                $callback($db);
            } finally {
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                // Exclusivamente as bases descartáveis do TwoMunicipalityTestCase.
                $db->table(self::INTERVALS)->delete();
                $db->table(self::VERSIONS)->delete();
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    private function requestFor(string $role, array $schools = [], bool $verified = true): Request
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $request = Request::create('/teste-jornada', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('jornada', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $class = (string) Str::uuid();
        $outside = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);
        foreach ([[$class, self::ESCOLA_A1], [$outside, self::ESCOLA_A2]] as [$id, $school]) {
            $db->table('school_classes')->insert([
                'id' => $id, 'school_id' => $school, 'school_year_id' => $year,
                'name' => 'Turma fictícia '.Str::random(8), 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Integral', 'daily_hours' => '7.0', 'status' => 'active',
            ]);
            $db->table('school_class_census')->insert([
                'school_class_id' => $id, 'census_code' => strtoupper(Str::random(20)), 'class_type' => 6,
                'mediation' => 1, 'alternance' => false, 'schedule_monday' => '08:00-15:00', 'schedule_tuesday' => '08:00-15:00',
            ]);
        }

        return [$year, $class, $outside];
    }

    private function week(): array
    {
        return [
            ['weekday' => 1, 'start_minute' => 480, 'end_minute' => 720],
            ['weekday' => 1, 'start_minute' => 780, 'end_minute' => 960],
            ['weekday' => 2, 'start_minute' => 480, 'end_minute' => 900],
        ];
    }

    private function audits(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('auditable_type', HistoricoJornadaService::AUDIT_TYPE);
    }

    private function refused(callable $operation, string $field, ?string $message = null): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
            if ($message !== null) {
                $this->assertStringContainsString($message, $exception->errors()[$field][0]);
            }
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
