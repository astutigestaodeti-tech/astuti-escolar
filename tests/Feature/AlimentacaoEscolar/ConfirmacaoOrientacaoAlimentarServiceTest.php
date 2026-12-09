<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Academics\EnrollmentAllocationHistory;
use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\OrientacaoAlimentarService;
use App\Audit\AuditTrail;
use App\Models\Platform\Membership;
use App\Models\Tenant\School;
use App\Models\Tenant\StudentEnrollment;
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
use Symfony\Component\Process\Process;
use Tests\Support\TwoMunicipalityTestCase;

final class ConfirmacaoOrientacaoAlimentarServiceTest extends TwoMunicipalityTestCase
{
    private const ORIENTATIONS = OrientacaoAlimentarService::ORIENTATIONS;

    private const ITEMS = OrientacaoAlimentarService::ITEMS;

    private const ASSIGNMENTS = AtribuicaoNutricionistaService::TABLE;

    private const SCHOOLS = AtribuicaoNutricionistaService::SCHOOLS;

    private const NO_AUTHORITY = 'confirmacao_sem_autoridade_tecnica_configurada';

    public function test_rt_confirma_e_reenvio_exato_preserva_autoria_e_auditoria(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $rt, $qt): void {
            [$id, $entry, $year, $student] = $this->fixture($db, $director);
            $this->assignment($db, $rt);
            $this->assignment($db, $qt, 2);
            $service = app(OrientacaoAlimentarService::class);
            $before = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->assertTrue(Gate::forUser($rt->user())->allows('confirmPnaeMealOrientation', [School::class, $this->municipioA]));
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $this->assertFalse(Gate::forUser($rt->user())->allows('viewMealAllergyNames', [$school, $this->municipioA]));
            $this->assertSame($id, $service->confirmar($rt, $id, 1, $this->today()));
            $confirmed = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->assertSame('confirmed', $confirmed->status);
            $this->assertSame($rt->user()->id, $confirmed->confirmed_by);
            $this->assertSame($before->recorded_by, $confirmed->recorded_by);
            $this->assertSame($before->recorded_at, $confirmed->recorded_at);
            $this->assertSame($before->valid_from, $confirmed->valid_from);
            $this->assertNull($confirmed->valid_until);
            $this->assertNotNull($confirmed->confirmed_at);
            $this->assertSame(1, (int) $confirmed->confirmation_basis);
            $this->assertSame($this->today(), $confirmed->confirmation_document_date);
            $this->assertSame(2, $db->table(self::ITEMS)->where('orientation_id', $id)->count());
            $this->assertSame($id, $service->confirmar($rt, $id, 1, $this->today()));
            $this->assertEquals($confirmed, $db->table(self::ORIENTATIONS)->where('id', $id)->sole());
            $this->refused(fn () => $service->confirmar($rt, $id, 2, $this->today()), 'orientacao_ja_confirmada');
            if ($this->yearStart() !== $this->today()) {
                $this->refused(fn () => $service->confirmar($rt, $id, 1, $this->yearStart()), 'orientacao_ja_confirmada');
            }
            $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), 'orientacao_ja_confirmada');
            $event = $this->confirmations($db)->sole();
            $this->assertSame($rt->user()->id, $event->user_id);
            $this->assertNull($event->before);
            $this->assertEquals([
                'id' => $id, 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'status' => 'confirmed',
                'confirmation_basis' => 1, 'confirmation_document_date' => $this->today(), 'item_count' => 2,
            ], json_decode($event->after, true, flags: JSON_THROW_ON_ERROR));
            foreach (['student_id', $student, 'catalog_version', '900001', '900002', 'crn_number', 'credential_number', 'designation_reference'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $event->after);
            }
            $service->encerrar($director, $id, $this->today());
            $closed = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->assertSame($confirmed->confirmed_at, $closed->confirmed_at);
            $this->assertSame($confirmed->confirmed_by, $closed->confirmed_by);
            $this->assertSame($confirmed->confirmation_basis, $closed->confirmation_basis);
            $this->assertSame($confirmed->confirmation_document_date, $closed->confirmation_document_date);
            $this->refused(fn () => $service->confirmar($rt, $id, 1, $this->today()), 'orientacao_ja_encerrada');
            $this->assertSame(1, $this->confirmations($db)->count());
        });
    }

    public function test_qt_de_rede_e_de_escola_e_rt_obrigatoria(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $manager = $this->requestFor('municipal_manager');
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $network = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $specific = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $outside = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $manager, $rt, $network, $specific, $outside): void {
            [$id] = $this->fixture($db, $director);
            $service = app(OrientacaoAlimentarService::class);
            $this->assignment($db, $network, 2);
            $this->assignment($db, $specific, 2, [self::ESCOLA_A1]);
            $this->assignment($db, $outside, 2, [self::ESCOLA_A2]);
            $this->refused(fn () => $service->confirmar($network, $id, 2, $this->today()), self::NO_AUTHORITY);
            $rtId = $this->assignment($db, $rt);
            $this->refused(fn () => $service->confirmar($outside, $id, 2, $this->today()), self::NO_AUTHORITY);
            $this->assertSame($id, $service->confirmar($specific, $id, 2, $this->yearStart()));
            $service->encerrar($director, $id, $this->today());
            [$other] = $this->fixture($db, $director);
            $this->assertSame($other, $service->confirmar($network, $other, 3, $this->today()));
            app(AtribuicaoNutricionistaService::class)->encerrar($manager, $rtId, $this->today());
            $this->refused(fn () => $service->confirmar($network, $other, 3, $this->today()), self::NO_AUTHORITY);
            $this->assertSame(2, $this->confirmations($db)->count());
        });
    }

    public function test_autoridade_expirada_futura_inativa_e_revogada(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $expired = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $future = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $noAssignment = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $rt, $expired, $future, $noAssignment, $qt): void {
            [$id] = $this->fixture($db, $director);
            $service = app(OrientacaoAlimentarService::class);
            $this->assignment($db, $rt);
            $this->assignment($db, $expired, 2, [], ['valid_from' => $this->yesterday(), 'credential_valid_until' => $this->yesterday()]);
            $tomorrow = today('America/Sao_Paulo')->addDay()->toDateString();
            $this->assignment($db, $future, 2, [], ['valid_from' => $tomorrow, 'credential_valid_until' => $tomorrow]);
            $this->assignment($db, $qt, 2);
            foreach ([$expired, $future, $noAssignment] as $request) {
                $this->refused(fn () => $service->confirmar($request, $id, 1, $this->today()), self::NO_AUTHORITY);
                $this->refused(fn () => $service->confirmar($request, (string) Str::uuid(), 1, $this->today()), self::NO_AUTHORITY);
            }
            Membership::query()->where('user_id', $rt->user()->id)->sole()->forceFill(['status' => 'inactive'])->save();
            $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), self::NO_AUTHORITY);
            Membership::query()->where('user_id', $rt->user()->id)->sole()->forceFill(['status' => 'active'])->save();
            $rt->user()->forceFill(['status' => 'inactive'])->save();
            $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), self::NO_AUTHORITY);
            $rt->user()->forceFill(['status' => 'active'])->save();
            Membership::query()->where('user_id', $qt->user()->id)->sole()->forceFill(['status' => 'inactive'])->save();
            $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), self::NO_AUTHORITY);
            $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
            $this->assertSame(0, $this->confirmations($db)->count());
        });
    }

    public function test_rt_expirada_nao_habilita_qt_vigente(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $rt, $qt): void {
            [$id] = $this->fixture($db, $director);
            $this->assignment($db, $rt, 1, [], ['valid_from' => $this->yesterday(), 'credential_valid_until' => $this->yesterday()]);
            $this->assignment($db, $qt, 2);
            $service = app(OrientacaoAlimentarService::class);
            $this->refused(fn () => $service->confirmar($rt, $id, 1, $this->today()), self::NO_AUTHORITY);
            $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), self::NO_AUTHORITY);
            $this->assertSame(0, $this->confirmations($db)->count());
        });
    }

    public function test_qt_exclusiva_exige_alocacao_curricular_e_etapa_individual_compativel(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $rt, $qt): void {
            $this->assignment($db, $rt);
            $this->assignment($db, $qt, 3);
            $service = app(OrientacaoAlimentarService::class);
            foreach ([
                [1, null, 6, true], [2, 2, 9, true], [3, 1, 6, true], [3, 2, 6, true],
                [56, 1, 6, true], [56, 2, 6, true], [1, 2, 6, false], [3, null, 6, false],
                [56, null, 6, false], [56, 14, 6, false], [14, 1, 6, false],
                [1, 1, 5, false], [null, 1, 6, false],
            ] as [$stage, $individual, $type, $allowed]) {
                [$id, $entry, $year] = $this->fixture($db, $director);
                $this->allocation($db, $entry, $year, $stage, $individual, $type);
                if ($allowed) {
                    $this->assertSame($id, $service->confirmar($qt, $id, 2, $this->today()));
                } else {
                    $this->refused(fn () => $service->confirmar($qt, $id, 2, $this->today()), self::NO_AUTHORITY);
                }
            }
            [$missing] = $this->fixture($db, $director);
            $this->refused(fn () => $service->confirmar($qt, $missing, 1, $this->today()), self::NO_AUTHORITY);
            $this->assertSame(6, $this->confirmations($db)->count());
            $this->assignment($db, $qt, 2);
            $this->assertSame($missing, $service->confirmar($qt, $missing, 3, $this->today()));
        });
    }

    public function test_validacao_documental_uuid_vigencia_e_itens(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $rt): void {
            [$id, $entry, $year] = $this->fixture($db, $director);
            $this->assignment($db, $rt);
            $service = app(OrientacaoAlimentarService::class);
            foreach (['inválido', (string) Str::uuid()] as $target) {
                try {
                    $service->confirmar($rt, $target, 1, $this->today());
                    $this->fail('Identificador inexistente aceito.');
                } catch (HttpExceptionInterface $exception) {
                    $this->assertSame(404, $exception->getStatusCode());
                }
            }
            foreach ([0, 4, 32768] as $base) {
                $this->refused(fn () => $service->confirmar($rt, $id, $base, $this->today()), 'base_confirmacao_invalida');
            }
            $this->refused(fn () => $service->confirmar($rt, $id, 1, '2027-02-30'), 'data_invalida');
            $this->refused(fn () => $service->confirmar($rt, $id, 1, today('America/Sao_Paulo')->addDay()->toDateString()), 'data_documento_futura');
            $this->refused(fn () => $service->confirmar($rt, $id, 1, today('America/Sao_Paulo')->startOfYear()->subDay()->toDateString()), 'data_documento_anterior_ao_ano_letivo');
            $db->table('school_years')->where('id', $year)->update(['status' => 'completed']);
            $this->refused(fn () => $service->confirmar($rt, $id, 1, $this->today()), 'ano_letivo_indisponivel');
            $db->table('school_years')->where('id', $year)->update(['status' => 'active']);
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => $this->today()]);
            $this->refused(fn () => $service->confirmar($rt, $id, 1, $this->today()), 'vinculo_inativo_ou_encerrado');
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'active', 'ended_at' => null]);
            $db->table(self::ITEMS)->where('orientation_id', $id)->delete();
            $this->refused(fn () => $service->confirmar($rt, $id, 1, $this->today()), 'orientacao_sem_itens');
            $this->assertSame(0, $this->confirmations($db)->count());
        });
    }

    public function test_2fa_real_e_revalidacao_da_membership_apos_travas(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $missing = $this->requestFor(Membership::PNAE_NUTRITIONIST, verified: false);
        $expired = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($director, $rt, $qt, $missing, $expired): void {
            [$id] = $this->fixture($db, $director);
            $this->assignment($db, $rt);
            $this->assignment($db, $qt, 2);
            $service = app(OrientacaoAlimentarService::class);
            foreach ([$missing, $expired, Request::create('/teste')] as $request) {
                $this->forbidden(fn () => $service->confirmar($request, $id, 1, $this->today()));
            }
            Gate::before(function (User $actor, string $ability) use ($qt): ?bool {
                if ($ability === 'confirmPnaeMealOrientation' && $actor->id === $qt->user()->id) {
                    $calls = (int) $qt->attributes->get('calls', 0) + 1;
                    $qt->attributes->set('calls', $calls);
                    if ($calls === 3) {
                        Membership::query()->where('user_id', $actor->id)->sole()->forceFill(['status' => 'inactive'])->save();
                    }
                }

                return null;
            });
            $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), self::NO_AUTHORITY);
            $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
            $this->assertSame(0, $this->confirmations($db)->count());
        });
    }

    public function test_bypass_real_nao_confirma(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST, verified: false);
        $user = $rt->user();
        $user->forceFill(['email' => 'admin@usuarios.astuti.invalid'])->save();
        $rt->server->set('HTTPS', 'on');
        $rt->server->set('REMOTE_ADDR', '8.8.4.4');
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
            app(DevelopmentAdminAccess::class)->start($rt, $user);
            $this->assertTrue(app(TwoFactorSession::class)->isRecentlyVerified($rt, $user));
            $this->assertFalse(app(TwoFactorSession::class)->isRecentlyVerifiedWithoutBypass($rt, $user));
            $this->tenant(function (Connection $db) use ($director, $rt, $user): void {
                [$id] = $this->fixture($db, $director);
                $this->assignment($db, $rt);
                $service = app(OrientacaoAlimentarService::class);
                $this->forbidden(fn () => $service->confirmar($rt, $id, 1, $this->today()));
                app(TwoFactorSession::class)->markVerified($rt, $user);
                $this->assertSame($id, $service->confirmar($rt, $id, 1, $this->today()));
                $rt->session()->forget('astuti.two_factor');
                $this->forbidden(fn () => $service->confirmar($rt, $id, 1, $this->today()));
                $this->assertSame(1, $this->confirmations($db)->count());
            });
        } finally {
            app()->detectEnvironment(fn () => $environment);
            config()->set('app.env', $configuredEnvironment);
            config()->set('auth.development_admin', $previous);
        }
    }

    public function test_falha_de_auditoria_reverte_confirmacao(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $this->tenant(function (Connection $db) use ($director, $rt): void {
            [$id] = $this->fixture($db, $director);
            $this->assignment($db, $rt);
            $before = $db->table(self::ORIENTATIONS)->where('id', $id)->sole();
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            $this->auditFailure(fn () => app(OrientacaoAlimentarService::class)->confirmar($rt, $id, 1, $this->today()));
            $this->assertEquals($before, $db->table(self::ORIENTATIONS)->where('id', $id)->sole());
            $this->assertSame(0, $this->confirmations($db)->count());
        });
    }

    public function test_concorrencia_real_encerramento_rt_e_confirmacao(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $manager = $this->requestFor('municipal_manager');
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        app(TenantContext::class)->runFor($this->municipioA, function () use ($director, $manager, $rt, $qt): void {
            $db = DB::connection('tenant');
            $this->assertSame(0, $db->table(self::ASSIGNMENTS)->count());
            $this->assertSame(0, $db->table(self::SCHOOLS)->count());
            $this->assertSame(0, $db->table(self::ORIENTATIONS)->count());
            $process = null;
            try {
                [$id] = $db->transaction(fn (): array => $this->fixture($db, $director));
                $rtId = $this->assignment($db, $rt);
                $qtId = $this->assignment($db, $qt, 2);
                $service = app(OrientacaoAlimentarService::class);
                $assignments = app(AtribuicaoNutricionistaService::class);
                $db->beginTransaction();
                $assignments->encerrar($manager, $rtId, $this->today());
                $name = 'pnae_confirm_'.Str::random(16);
                $process = $this->concurrentConfirmation($qt, $id, $name);
                $process->start();
                $deadline = microtime(true) + 10;
                $waiting = false;
                do {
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
                $this->assertTrue($waiting, 'Confirmação deve aguardar encerramento da RT.');
                $this->assertTrue($process->isRunning());
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode());
                $this->assertSame(self::NO_AUTHORITY, trim($process->getOutput()));
                $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
                $this->assertSame(0, $this->confirmations($db)->count());

                // Ordem inversa: confirmação consumada primeiro, encerramento
                // da QT depois. O ato histórico não perde a autoria.
                $this->assignment($db, $rt);
                $db->beginTransaction();
                $assignments->encerrar($manager, $qtId, $this->today());
                $name = 'pnae_qt_'.Str::random(16);
                $process = $this->concurrentConfirmation($qt, $id, $name);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode());
                $this->assertSame(self::NO_AUTHORITY, trim($process->getOutput()));
                $this->assertSame(0, $this->confirmations($db)->count());
                $qtId = $this->assignment($db, $qt, 2);
                $db->beginTransaction();
                $this->assertSame($id, $service->confirmar($qt, $id, 1, $this->today()));
                config()->set('database.connections.pnae_confirm_concurrent', $db->getConfig());
                DB::purge('pnae_confirm_concurrent');
                $second = DB::connection('pnae_confirm_concurrent');
                try {
                    $second->statement("SET lock_timeout = '150ms'");
                    $this->sqlState(fn () => $second->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AtribuicaoNutricionistaService::LOCK_KEY]), ['55P03']);
                    $db->commit();
                    $assignments->encerrar($manager, $qtId, $this->today());
                    $this->refused(fn () => $service->confirmar($qt, $id, 1, $this->today()), self::NO_AUTHORITY);
                    $this->assertSame('confirmed', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
                    $this->assertSame($qt->user()->id, $db->table(self::ORIENTATIONS)->where('id', $id)->value('confirmed_by'));
                    $this->assertSame(1, $this->confirmations($db)->count());
                } finally {
                    DB::purge('pnae_confirm_concurrent');
                }
            } finally {
                if ($process !== null && $process->isRunning()) {
                    $process->stop(1);
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                // Apenas fixtures na base descartável verificada no setUp,
                // sem CASCADE e sem desativar triggers das tabelas novas.
                $db->table(self::ITEMS)->delete();
                $db->table(self::ORIENTATIONS)->delete();
                $db->statement('TRUNCATE TABLE student_meal_orientation_items, meal_orientation_catalog, meal_orientation_catalog_versions');
                $db->statement('TRUNCATE TABLE pnae_nutritionist_assignment_schools, pnae_nutritionist_assignments');
                $this->limparBaseTenantDescartavel();
            }
        });
    }

    public function test_concorrencia_real_troca_de_etapa_e_encerramento_da_orientacao(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $rt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        $qt = $this->requestFor(Membership::PNAE_NUTRITIONIST);
        app(TenantContext::class)->runFor($this->municipioA, function () use ($director, $rt, $qt): void {
            $db = DB::connection('tenant');
            $this->assertSame(0, $db->table(self::ASSIGNMENTS)->count());
            $this->assertSame(0, $db->table(self::ORIENTATIONS)->count());
            $process = null;
            try {
                [$id, $entry] = $db->transaction(function () use ($db, $director): array {
                    $fixture = $this->fixture($db, $director);
                    $this->allocation($db, $fixture[1], $fixture[2], 56, 1, 6);

                    return $fixture;
                });
                $class = $db->table('student_enrollments')->where('id', $entry)->value('school_class_id');
                $db->table('school_class_census')->insert([
                    'school_class_id' => $class, 'census_code' => strtoupper(Str::random(20)),
                    'inep_stage_code' => 56, 'class_type' => 6,
                ]);
                $this->assignment($db, $rt);
                $this->assignment($db, $qt, 3);
                $db->beginTransaction();
                // Caminho real do model: grava troca de etapa e histórico
                // na mesma transação, mantendo o vínculo travado.
                $enrollment = StudentEnrollment::query()->findOrFail($entry);
                $enrollment->inep_stage_code = 14;
                $enrollment->save();
                $this->assertSame(14, (int) EnrollmentAllocationHistory::atDate($this->today())
                    ->where('enrollment_id', $entry)->value('inep_stage_code'));
                $name = 'pnae_etapa_'.Str::random(16);
                $process = $this->concurrentConfirmation($qt, $id, $name);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode());
                $this->assertSame(self::NO_AUTHORITY, trim($process->getOutput()));
                $this->assertSame('pending', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));

                $db->beginTransaction();
                app(OrientacaoAlimentarService::class)->encerrar($director, $id, $this->today());
                $name = 'pnae_orientacao_'.Str::random(16);
                $process = $this->concurrentConfirmation($rt, $id, $name);
                $process->start();
                $this->awaitBlocked($db, $process, $name);
                $db->commit();
                $process->wait();
                $this->assertSame(0, $process->getExitCode());
                $this->assertSame('orientacao_ja_encerrada', trim($process->getOutput()));
                $this->assertSame('closed', $db->table(self::ORIENTATIONS)->where('id', $id)->value('status'));
                $this->assertSame(0, $this->confirmations($db)->count());
            } finally {
                if ($process !== null && $process->isRunning()) {
                    $process->stop(1);
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                $db->table(self::ITEMS)->delete();
                $db->table(self::ORIENTATIONS)->delete();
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
        $this->assertTrue($waiting, 'A segunda operação precisa aguardar o vínculo mantido pela primeira.');
        $this->assertTrue($process->isRunning());
    }

    private function concurrentConfirmation(Request $request, string $id, string $name): Process
    {
        // Um segundo processo PHP executa a confirmação real, não um mock de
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
                $municipality = \App\Models\Platform\Municipality::query()->findOrFail($input['municipality']);
                $actor = \App\Models\User::query()->findOrFail($input['actor']);
                $request = \Illuminate\Http\Request::create('/teste-confirmacao-orientacao', 'POST');
                $request->setUserResolver(fn () => $actor);
                $request->setLaravelSession(new \Illuminate\Session\Store('pnae-test', new \Illuminate\Session\ArraySessionHandler(120)));
                $request->attributes->set('astuti.municipality', $municipality);
                app(\App\Security\TwoFactorSession::class)->markVerified($request, $actor);
                app(\App\Tenancy\TenantContext::class)->runFor($municipality, function () use ($request, $input): void {
                    $db = \Illuminate\Support\Facades\DB::connection('tenant');
                    $db->selectOne("SELECT set_config('application_name', ?, false)", [$input['name']]);
                    $db->statement("SET lock_timeout = '15s'");
                    app(\App\AlimentacaoEscolar\OrientacaoAlimentarService::class)->confirmar(
                        $request, $input['orientation'], 1, $input['date'],
                    );
                });
                echo 'confirmacao_indevida';
                exit(3);
            } catch (\Illuminate\Validation\ValidationException $exception) {
                echo $exception->errors()['orientacao'][0] ?? 'recusa_inesperada';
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
            'orientation' => $id, 'date' => $this->today(), 'name' => $name,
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
        $request = Request::create('/teste-orientacao', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('confirmacao-orientacao', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function today(): string
    {
        return today('America/Sao_Paulo')->toDateString();
    }

    private function yesterday(): string
    {
        return today('America/Sao_Paulo')->subDay()->toDateString();
    }

    private function yearStart(): string
    {
        return today('America/Sao_Paulo')->startOfYear()->toDateString();
    }

    private function fixture(Connection $db, Request $director): array
    {
        // Ano e documento acompanham o relógio real do PostgreSQL; o
        // trigger da 000085 não usa o relógio de teste do Carbon.
        $year = $db->table('school_years')->where('year', today('America/Sao_Paulo')->year)->value('id');
        if ($year === null) {
            $year = (string) Str::uuid();
            $db->table('school_years')->insert([
                'id' => $year, 'year' => today('America/Sao_Paulo')->year,
                'start_date' => $this->yearStart(), 'end_date' => today('America/Sao_Paulo')->endOfYear()->toDateString(),
                'status' => 'active',
            ]);
        }
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício '.Str::random(8)]);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'status' => 'active', 'started_at' => $this->yearStart(),
        ]);
        if (! $db->table(OrientacaoAlimentarService::CATALOG)->exists()) {
            $db->table('meal_orientation_catalog_versions')->insert([
                'catalog_version' => 1, 'created_by' => $this->auditFixtureUser->id,
            ]);
            $db->table(OrientacaoAlimentarService::CATALOG)->insert([
                ['catalog_version' => 1, 'code' => 900001, 'action_kind' => 1, 'operational_label' => 'Item fictício A'],
                ['catalog_version' => 1, 'code' => 900002, 'action_kind' => 2, 'operational_label' => 'Item fictício B'],
            ]);
            $db->table('meal_orientation_catalog_versions')->where('catalog_version', 1)
                ->update(['status' => 'published', 'published_by' => $this->auditFixtureUser->id]);
        }
        $id = app(OrientacaoAlimentarService::class)->registrar($director, $entry, $this->today(), [
            ['catalog_version' => 1, 'code' => 900001],
            ['catalog_version' => 1, 'code' => 900002],
        ]);

        return [$id, $entry, $year, $student];
    }

    private function assignment(Connection $db, Request $request, int $type = 1, array $schools = [], array $changes = []): string
    {
        $id = (string) Str::uuid();
        $db->transaction(function () use ($db, $request, $type, $schools, $changes, $id): void {
            $db->table(self::ASSIGNMENTS)->insert([
                'id' => $id, 'user_id' => $request->user()->id, 'assignment_type' => $type, 'crn_region' => 8,
                'crn_number' => '900001', 'credential_number' => 'DOC-FICTICIO', 'designation_reference' => 'Portaria fictícia',
                'direct_individual_employment' => $type === 1, 'valid_from' => $this->today(),
                'credential_valid_until' => $this->today(), 'recorded_by' => $this->auditFixtureUser->id,
                ...$changes,
            ]);
            foreach ($schools as $school) {
                $db->table(self::SCHOOLS)->insert(['assignment_id' => $id, 'school_id' => $school]);
            }
        });

        return $id;
    }

    private function allocation(Connection $db, string $entry, string $year, ?int $stage, ?int $individual, int $type): void
    {
        $class = (string) Str::uuid();
        $db->table('school_classes')->insert([
            'id' => $class, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'name' => 'Turma fictícia '.Str::random(8), 'stage' => 'Educação Infantil',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        $db->table('student_enrollments')->where('id', $entry)->update(['school_class_id' => $class, 'inep_stage_code' => $individual]);
        $db->table(EnrollmentAllocationHistory::TABLE)->insert([
            'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'school_class_id' => $class, 'inep_stage_code' => $individual,
            'class_inep_stage_code' => $stage, 'class_type' => $type, 'valid_from' => $this->today(),
            'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
            'source' => 'ingresso', 'reason' => 'Fixture fictícia',
        ]);
    }

    private function confirmations(Connection $db): Builder
    {
        return $db->table('audit_logs')->where('action', OrientacaoAlimentarService::AUDIT_TYPE.'.confirmed');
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
