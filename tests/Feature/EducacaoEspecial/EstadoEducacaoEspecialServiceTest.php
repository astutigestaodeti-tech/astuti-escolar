<?php

namespace Tests\Feature\EducacaoEspecial;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\EstadoEducacaoEspecialService;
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
use Tests\Support\TwoMunicipalityTestCase;

final class EstadoEducacaoEspecialServiceTest extends TwoMunicipalityTestCase
{
    private const TABLE = EstadoEducacaoEspecialService::TABLE;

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

    public function test_registro_idempotencia_dominios_independentes_e_auditoria_minima(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($director, $secretary): void {
            [$entry, $student, $year] = $this->fixture($db);
            $service = app(EstadoEducacaoEspecialService::class);
            $id = $service->registrar($director, $entry, 1, 3, 2, '2027-04-01');
            $this->assertSame($id, $service->registrar($secretary, $entry, 1, 3, 2, '2027-04-01'));
            $this->assertSame(1, $this->audits($db)->count());
            $row = $db->table(self::TABLE)->where('id', $id)->sole();
            $this->assertSame(1, (int) $row->domain_code);
            $this->assertSame(3, (int) $row->state_code);
            $this->assertSame(2, (int) $row->source_code);
            $this->assertSame($director->user()->id, $row->recorded_by);
            $this->assertNull($row->valid_until);

            foreach (range(2, 6) as $domain) {
                $service->registrar($secretary, $entry, $domain, 1, 1, '2027-04-01');
            }
            $this->assertSame(6, $db->table(self::TABLE)->count());
            $this->assertSame(6, $this->audits($db)->count());
            foreach ([[4, 2, '2027-04-01'], [3, 3, '2027-04-01'], [3, 2, '2027-04-02']] as [$state, $source, $start]) {
                $this->refused(fn () => $service->registrar($director, $entry, 1, $state, $source, $start), 'versao_aberta_exige_encerramento');
            }

            $this->assertSame($id, $service->encerrar($secretary, $id, '2027-05-01'));
            $this->assertSame($id, $service->encerrar($director, $id, '2027-05-01'));
            $this->refused(fn () => $service->encerrar($director, $id, '2027-05-02'), 'versao_ja_encerrada');
            $this->refused(fn () => $service->registrar($director, $entry, 1, 6, 4, '2027-04-30'), 'conflito_vigencia_estado');
            $next = $service->registrar($director, $entry, 1, 6, 4, '2027-05-01');
            $this->assertNotSame($id, $next);
            $this->assertSame(5, $db->table(self::TABLE)->where('enrollment_id', $entry)->where('domain_code', '<>', 1)->whereNull('valid_until')->count());
            $this->assertSame(3, (int) $db->table(self::TABLE)->where('id', $id)->value('state_code'));
            $this->assertSame(2, (int) $db->table(self::TABLE)->where('id', $id)->value('source_code'));
            $atDate = fn (string $date) => $db->table(self::TABLE)->where('enrollment_id', $entry)->where('domain_code', 1)
                ->where('valid_from', '<=', $date)->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', $date))->pluck('id')->all();
            $this->assertSame([], $atDate('2027-03-31'));
            $this->assertSame([$id], $atDate('2027-04-30'));
            $this->assertSame([$next], $atDate('2027-05-01'));
            $this->assertSame(8, $this->audits($db)->count());
            $expected = [
                'id' => $id, 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'domain_code' => 1, 'valid_from' => '2027-04-01', 'valid_until' => null,
            ];
            $registered = $this->audits($db)->where('action', EstadoEducacaoEspecialService::AUDIT_TYPE.'.registered')->where('auditable_id', $id)->sole();
            $closed = $this->audits($db)->where('action', EstadoEducacaoEspecialService::AUDIT_TYPE.'.closed')->where('auditable_id', $id)->sole();
            $this->assertEquals($expected, json_decode($registered->after, true, flags: JSON_THROW_ON_ERROR));
            $this->assertEquals([...$expected, 'valid_until' => '2027-05-01'], json_decode($closed->after, true, flags: JSON_THROW_ON_ERROR));
            $this->assertSame($director->user()->id, $registered->user_id);
            $this->assertSame($secretary->user()->id, $closed->user_id);
            foreach ($this->audits($db)->get() as $audit) {
                $this->assertNull($audit->before);
                $snapshot = json_decode($audit->after, true, flags: JSON_THROW_ON_ERROR);
                $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($snapshot));
                foreach (['state_code', 'source_code', 'student_id', 'Aluno fictício', $student] as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $audit->after);
                }
            }
            // Cancelamento vazio não é negativa nem bloqueia nova versão.
            $this->assertSame($next, $service->encerrar($director, $next, '2027-05-01'));
            $this->assertSame([], $atDate('2027-05-01'));
            $replacement = $service->registrar($director, $entry, 1, 7, 2, '2027-05-01');
            $this->assertSame([$replacement], $atDate('2027-05-01'));
        });
    }

    public function test_matriz_completa_da_000084_e_validacao_antes_da_gravacao(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $service = app(EstadoEducacaoEspecialService::class);
            foreach ([0, 7, 32768] as $domain) {
                $this->refused(fn () => $service->registrar($request, $entry, $domain, 1, 1, '2027-04-01'), 'dominio_invalido');
            }
            foreach ([0, 8, 32768] as $state) {
                $this->refused(fn () => $service->registrar($request, $entry, 1, $state, 1, '2027-04-01'), 'estado_invalido');
            }
            foreach ([0, 5, 32768] as $source) {
                $this->refused(fn () => $service->registrar($request, $entry, 1, 1, $source, '2027-04-01'), 'fonte_invalida');
            }

            // Matriz independente do serviço, cobrindo os 28 pares.
            $permitted = [[1, 1], [2, 1], [2, 2], [2, 3], [2, 4], [3, 2], [3, 3], [4, 2], [4, 3], [5, 4], [6, 4], [7, 2]];
            $accepted = 0;
            foreach (range(1, 7) as $state) {
                foreach (range(1, 4) as $source) {
                    if (in_array([$state, $source], $permitted, true)) {
                        $id = $service->registrar($request, $entry, 1, $state, $source, '2027-04-01');
                        $row = $db->table(self::TABLE)->where('id', $id)->sole();
                        $this->assertSame($state, (int) $row->state_code);
                        $this->assertSame($source, (int) $row->source_code);
                        $service->encerrar($request, $id, '2027-04-01');
                        $accepted++;
                    } else {
                        $this->refused(fn () => $service->registrar($request, $entry, 1, $state, $source, '2027-04-01'), 'proveniencia_incompativel');
                    }
                }
            }
            $this->assertSame(12, $accepted);
            $this->assertSame(12, $db->table(self::TABLE)->count());
            $this->assertSame(24, $this->audits($db)->count());
        });
    }

    public function test_escopo_gate_e_2fa_real_revalidado_inclusive_na_repeticao(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $other = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $manager = $this->requestFor('municipal_manager');
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $team = $this->requestFor('psicologo');
        $missing = $this->requestFor('school_director', [self::ESCOLA_A1], verified: false);
        $expired = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($director, $secretary, $other, $manager, $teacher, $team, $missing, $expired): void {
            [$entry, , , $outside] = $this->fixture($db);
            $service = app(EstadoEducacaoEspecialService::class);
            $denied = [$other, $teacher, $team, $missing, $expired];
            foreach ($denied as $request) {
                $this->forbidden(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'));
            }
            $this->forbidden(fn () => $service->registrar($director, $outside, 1, 1, 1, '2027-04-01'));
            $id = $service->registrar($director, $entry, 1, 1, 1, '2027-04-01');
            $otherId = $service->registrar($manager, $outside, 1, 1, 1, '2027-04-01');
            $this->assertSame($id, $service->registrar($secretary, $entry, 1, 1, 1, '2027-04-01'));
            foreach ($denied as $request) {
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
            }
            $this->forbidden(fn () => $service->encerrar($director, $otherId, '2027-05-01'));
            $this->assertSame($otherId, $service->encerrar($manager, $otherId, '2027-05-01'));

            // Sessão real invalidada após a primeira autorização, antes
            // da revalidação sob as travas. Nenhuma repetição burla 2FA.
            Gate::before(function (User $user, string $ability) use ($secretary): ?bool {
                if ($user->id === $secretary->user()->id && $ability === 'manageHealth') {
                    $secretary->session()->forget('astuti.two_factor');
                }

                return null;
            });
            $this->forbidden(fn () => $service->registrar($secretary, $entry, 1, 1, 1, '2027-04-01'));
            app(TwoFactorSession::class)->markVerified($secretary, $secretary->user());
            $this->forbidden(fn () => $service->encerrar($secretary, $id, '2027-05-01'));
            $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(2, $db->table(self::TABLE)->count());
            $this->assertSame(3, $this->audits($db)->count());
        });
    }

    public function test_usuario_e_contexto_revalidados_apos_autorizacao_inicial(): void
    {
        $userRequest = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $contextRequest = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($userRequest, $contextRequest): void {
            [$entry] = $this->fixture($db);
            $service = app(EstadoEducacaoEspecialService::class);
            Gate::before(function (User $user, string $ability) use ($userRequest, $contextRequest): ?bool {
                if ($ability === 'manageHealth') {
                    if ($user->id === $userRequest->user()->id) {
                        User::query()->findOrFail($user->id)->forceFill(['status' => 'inactive'])->save();
                    }
                    if ($user->id === $contextRequest->user()->id) {
                        $contextRequest->attributes->remove('astuti.municipality');
                    }
                }

                return null;
            });
            $this->forbidden(fn () => $service->registrar($userRequest, $entry, 1, 1, 1, '2027-04-01'));
            $this->forbidden(fn () => $service->registrar($contextRequest, $entry, 1, 1, 1, '2027-04-01'));
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $this->audits($db)->count());
        });
    }

    public function test_bypass_real_nao_autoriza_nem_repeticao(): void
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
                $service = app(EstadoEducacaoEspecialService::class);
                $this->forbidden(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'));
                app(TwoFactorSession::class)->markVerified($request, $user);
                $id = $service->registrar($request, $entry, 1, 1, 1, '2027-04-01');
                $request->session()->forget('astuti.two_factor');
                $this->forbidden(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'));
                $this->forbidden(fn () => $service->encerrar($request, $id, '2027-05-01'));
                $this->assertSame(1, $this->audits($db)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_vigencia_sem_retroagir_ano_encerrado_e_transferencia(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, , $year] = $this->fixture($db);
            $service = app(EstadoEducacaoEspecialService::class);
            $this->refused(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-02-30'), 'data_invalida');
            foreach (['2027-01-31', '2027-02-28'] as $date) {
                $this->refused(fn () => $service->registrar($request, $entry, 1, 1, 1, $date), 'inicio_retroativo_nao_permitido');
            }
            $this->refused(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-12-18'), 'inicio_fora_da_vigencia');
            $db->table('student_enrollments')->where('id', $entry)->update(['started_at' => '2027-03-15']);
            $this->refused(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-03-01'), 'inicio_fora_da_vigencia');
            $db->table('school_years')->where('id', $year)->update(['status' => 'completed']);
            $this->refused(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'), 'ano_letivo_indisponivel');
            $db->table('school_years')->where('id', $year)->update(['status' => 'active']);
            $id = $service->registrar($request, $entry, 1, 1, 1, '2027-04-01');
            $this->refused(fn () => $service->encerrar($request, $id, '2027-03-31'), 'fim_fora_da_vigencia');
            $this->refused(fn () => $service->encerrar($request, $id, '2027-12-19'), 'fim_fora_da_vigencia');
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-06-01']);
            $this->refused(fn () => $service->registrar($request, $entry, 2, 1, 1, '2027-04-01'), 'vinculo_inativo_ou_encerrado');
            $this->refused(fn () => $service->encerrar($request, $id, '2027-06-02'), 'fim_fora_da_vigencia');
            $this->assertSame($id, $service->encerrar($request, $id, '2027-06-01'));
            $this->assertSame('2027-06-01', $db->table(self::TABLE)->where('id', $id)->value('valid_until'));
        });
    }

    public function test_ausencia_de_inferencia_e_preservacao_do_legado(): void
    {
        $request = $this->requestFor('municipal_manager');
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $student] = $this->fixture($db);
            $db->table('student_special_education')->insert([
                'student_id' => $student, 'conditions' => json_encode(['tea'], JSON_THROW_ON_ERROR),
                'support_professional' => true,
            ]);
            $before = $db->table('student_special_education')->where('student_id', $student)->sole();
            $service = app(EstadoEducacaoEspecialService::class);
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $id = $service->registrar($request, $entry, 1, 1, 1, '2027-04-01');
                $service->encerrar($request, $id, '2027-05-01');
                foreach ($db->getQueryLog() as $query) {
                    $this->assertDoesNotMatchRegularExpression('/"student_special_education"|"student_health[^"]*"/', $query['query']);
                }
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertSame(1, (int) $db->table(self::TABLE)->where('id', $id)->value('state_code'));
            $this->assertSame(1, $db->table(self::TABLE)->count());
            $this->assertEquals($before, $db->table('student_special_education')->where('student_id', $student)->sole());
        });
    }

    public function test_falha_de_auditoria_reverte_registro_e_encerramento(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $service = app(EstadoEducacaoEspecialService::class);
            $audit = app(AuditTrail::class);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'));
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $this->assertSame(0, $this->audits($db)->count());
            app()->instance(AuditTrail::class, $audit);
            $id = $service->registrar($request, $entry, 1, 1, 1, '2027-04-01');
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => $service->encerrar($request, $id, '2027-05-01'));
            $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
            $this->assertSame(1, $db->table(self::TABLE)->count());
            $this->assertSame(1, $this->audits($db)->count());
        });
    }

    public function test_concorrencia_real_vinculo_versao_e_exclusao_por_dominio(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        app(TenantContext::class)->runFor($this->municipioA, function () use ($request): void {
            $db = DB::connection('tenant');
            config()->set('database.connections.estado_especial_concurrent', $db->getConfig());
            DB::purge('estado_especial_concurrent');
            $second = DB::connection('estado_especial_concurrent');
            try {
                [$entry] = $db->transaction(fn (): array => $this->fixture($db));
                $service = app(EstadoEducacaoEspecialService::class);
                $second->beginTransaction();
                $second->table('student_enrollments')->where('id', $entry)->lockForUpdate()->first();
                $db->statement("SET lock_timeout = '150ms'");
                $this->sqlState(fn () => $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'), ['55P03']);
                $second->rollBack();
                $db->statement('RESET lock_timeout');
                $this->assertSame(0, $db->table(self::TABLE)->count());

                $second->statement("SET lock_timeout = '150ms'");
                $db->beginTransaction();
                $id = $service->registrar($request, $entry, 1, 1, 1, '2027-04-01');
                $row = (array) $db->table(self::TABLE)->where('id', $id)->first();
                $duplicate = [...$row, 'id' => (string) Str::uuid()];
                $this->sqlState(fn () => $second->table(self::TABLE)->insert($duplicate), ['55P03']);
                $db->commit();
                $this->sqlState(fn () => $second->table(self::TABLE)->insert($duplicate), ['23505', '23P01']);
                $this->assertSame($id, $service->registrar($request, $entry, 1, 1, 1, '2027-04-01'));
                $this->assertSame(1, $db->table(self::TABLE)->count());
                $this->assertSame(1, $this->audits($db)->count());

                $second->beginTransaction();
                $second->table(self::TABLE)->where('id', $id)->lockForUpdate()->first();
                $db->statement("SET lock_timeout = '150ms'");
                $this->sqlState(fn () => $service->encerrar($request, $id, '2027-05-01'), ['55P03']);
                $second->rollBack();
                $db->statement('RESET lock_timeout');
                $this->assertNull($db->table(self::TABLE)->where('id', $id)->value('valid_until'));
                $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
                $this->assertSame($id, $service->encerrar($request, $id, '2027-05-01'));
                $this->assertSame(2, $this->audits($db)->count());
            } finally {
                if ($second->transactionLevel() > 0) {
                    $second->rollBack();
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('estado_especial_concurrent');
                $db->statement('RESET lock_timeout');
                // Somente fixture na base descartável validada pelo setUp.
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
        $request = Request::create('/teste-estado-educacao-especial', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('estado-educacao-especial', new ArraySessionHandler(120)));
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

    private function audits(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('auditable_type', EstadoEducacaoEspecialService::AUDIT_TYPE);
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $exception) {
            $this->assertSame([$reason], $exception->errors()['estado_educacao_especial']);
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
