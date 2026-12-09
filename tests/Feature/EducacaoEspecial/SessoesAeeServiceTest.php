<?php

namespace Tests\Feature\EducacaoEspecial;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\SessoesAeeService;
use App\Models\User;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TwoMunicipalityTestCase;

final class SessoesAeeServiceTest extends TwoMunicipalityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_agenda_resultado_presenca_cancelamento_e_revisao_independentes_do_diario(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            [$teacher, $otherTeacher] = $this->teachers($db);
            $service = app(SessoesAeeService::class);
            $before = $this->curricularSnapshot($db);
            $this->assertSame([], $service->consultar($request, $entry, '2027-03-01')['sessoes']);
            $offer = $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01');
            $this->assertSame($offer, $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01'));
            $afternoon = $service->registrarOferta($request, $entry, null, $teacher, 2, 1, 840, 900, '2027-03-01', '2027-06-01');
            $this->assertNotSame($offer, $afternoon);
            $day = $service->consultar($request, $entry, '2027-03-01');
            $this->assertCount(2, $day['sessoes']);
            $this->assertSame('resultado_nao_registrado', $day['sessoes'][0]['situacao']);
            $this->assertNull($day['sessoes'][0]['sessao']);
            $this->assertSame([], $service->consultar($request, $entry, '2027-03-02')['sessoes']);
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-08', 1, null, 1), 'dia_futuro');
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, null), 'resultado_sessao_invalido');
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 2, 1, 2), 'resultado_sessao_invalido');
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 2, 5, null), 'resultado_sessao_invalido');
            $note = 'Leu de 5 a 10 palavras e escolheu cartões.';
            $session = $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 1, $note);
            $this->assertSame($session, $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 1, $note));
            $original = $db->table(SessoesAeeService::SESSIONS)->where('id', $session)->sole();
            $cancelled = $service->registrarSessao($request, $entry, $afternoon, '2027-03-01', 2, 1, null);
            $day = $service->consultar($request, $entry, '2027-03-01');
            $this->assertSame('realizada', $day['sessoes'][0]['situacao']);
            $this->assertSame(1, $day['sessoes'][0]['sessao']['presence_code']);
            $this->assertSame($note, $day['sessoes'][0]['sessao']['pedagogical_note']);
            $this->assertSame('cancelada', $day['sessoes'][1]['situacao']);
            $this->assertSame($cancelled, $day['sessoes'][1]['sessao']['id']);
            $this->assertNull($day['sessoes'][1]['sessao']['presence_code']);
            $this->assertSame(1, $day['sessoes'][1]['sessao']['cancellation_code']);
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 2), 'versao_desatualizada_refaca_consulta');
            $revised = $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 2, null, $session);
            $this->assertNotSame($session, $revised);
            $this->assertEquals($original, $db->table(SessoesAeeService::SESSIONS)->where('id', $session)->sole());
            $this->assertSame(2, $service->consultar($request, $entry, '2027-03-01')['sessoes'][0]['sessao']['presence_code']);
            $this->refused(fn () => $service->registrarOferta($request, $entry, $offer, $otherTeacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01'), 'revisao_afeta_sessao_registrada');
            $newOffer = $service->registrarOferta($request, $entry, $offer, $otherTeacher, 2, 1, 600, 660, '2027-03-08', '2027-04-01');
            $this->assertSame($newOffer, $service->consultar($request, $entry, '2027-03-08')['sessoes'][0]['oferta']['id']);
            $this->assertSame($offer, $service->consultar($request, $entry, '2027-03-01')['sessoes'][0]['oferta']['id']);
            $this->assertCount(1, $service->consultar($request, $entry, '2027-04-05')['sessoes']);
            $this->refused(fn () => $service->encerrarOferta($request, $entry, $offer, '2027-03-15'), 'versao_desatualizada_refaca_consulta');
            $closed = $service->encerrarOferta($request, $entry, $newOffer, '2027-03-15');
            $this->assertFalse($db->table(SessoesAeeService::OFFERS)->where('id', $closed)->value('active'));
            $this->assertCount(1, $service->consultar($request, $entry, '2027-03-15')['sessoes']);
            $this->assertSame($before, $this->curricularSnapshot($db));
            $this->assertSame('active', $db->table('student_enrollments')->where('id', $entry)->value('status'));
            $logs = $db->table('audit_logs')->where('auditable_type', SessoesAeeService::AUDIT_TYPE)->get();
            $this->assertSame(7, $logs->filter(fn ($log): bool => ! str_ends_with($log->action, '.viewed'))->count());
            foreach ($logs as $log) {
                $this->assertNull($log->before);
                $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($entry, $metadata['enrollment_id']);
                foreach (['student_id', 'staff_member_id', 'pedagogical_note', 'outcome_code', 'cancellation_code', 'presence_code', 'full_name'] as $field) {
                    $this->assertArrayNotHasKey($field, $metadata);
                }
                $this->assertStringNotContainsString($teacher, $log->after);
                $this->assertStringNotContainsString($note, $log->after);
            }
        });
    }

    public function test_escopo_2fa_professor_periodos_e_filtro_compartilhado(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $outside = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $teacherRequest = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $missing = $this->requestFor('municipal_manager', verified: false);
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($request, $secretary, $outside, $teacherRequest, $missing, $expired): void {
            [$entry, , , $otherEntry] = $this->fixture($db);
            [$teacher, , $outsideTeacher, $assistant] = $this->teachers($db);
            $service = app(SessoesAeeService::class);
            foreach ([$outside, $teacherRequest, $missing, $expired] as $denied) {
                $this->forbidden(fn () => $service->consultar($denied, $entry, '2027-03-01'));
                $this->forbidden(fn () => $service->registrarOferta($denied, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01'));
            }
            $this->forbidden(fn () => $service->consultar($request, $otherEntry, '2027-03-01'));
            foreach ([$outsideTeacher, $assistant] as $invalid) {
                $this->refused(fn () => $service->registrarOferta($request, $entry, null, $invalid, 1, 1, 480, 540, '2027-03-01', '2027-06-01'), 'professor_indisponivel_na_escola');
            }
            $this->refused(fn () => $service->registrarOferta($request, $entry, null, $teacher, 3, 1, 480, 540, '2027-03-01', '2027-06-01'), 'agenda_invalida');
            $this->refused(fn () => $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 540, 480, '2027-03-01', '2027-06-01'), 'agenda_invalida');
            $this->refused(fn () => $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 480, 540, '2027-02-28', '2027-06-01'), 'inicio_retroativo_nao_permitido');
            $this->refused(fn () => $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-12-19'), 'periodo_fora_da_vigencia');
            $offer = $service->registrarOferta($secretary, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01');
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-02-28', 1, null, 1), 'oferta_nao_aplicavel');
            foreach (['CID F84.0', 'Diagnóstico fictício', 'Medicação 5 mg', 'Terapia de fala', 'F84.0'] as $clinical) {
                $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 1, $clinical), 'conteudo_clinico_nao_permitido');
            }
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 1, str_repeat('a', 251)), 'texto_pedagogico_invalido');
            $this->assertSame(0, $db->table(SessoesAeeService::SESSIONS)->count());
            $db->table('staff_members')->where('id', $teacher)->update(['status' => 'inactive']);
            $this->refused(fn () => $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 1), 'professor_indisponivel_na_escola');
            $service->registrarSessao($request, $entry, $offer, '2027-03-01', 2, 2, null);
            $this->assertSame('cancelada', $service->consultar($request, $entry, '2027-03-01')['sessoes'][0]['situacao']);
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-03-15']);
            $this->assertFalse($service->consultar($request, $entry, '2027-03-15')['disponivel']);
            $this->assertSame([], $service->consultar($request, $entry, '2027-03-15')['sessoes']);
            $this->refused(fn () => $service->encerrarOferta($request, $entry, $offer, '2027-03-02'), 'vinculo_inativo_ou_encerrado');
        });
    }

    public function test_check_sql_escopo_imutabilidade_e_down_protegido(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, , $year] = $this->fixture($db);
            [$teacher, , $outside] = $this->teachers($db);
            $service = app(SessoesAeeService::class);
            $id = Str::uuid()->toString();
            $row = [
                'id' => $id, 'offer_id' => $id, 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
                'revision' => 1, 'previous_version_id' => null, 'active' => true, 'staff_member_id' => $teacher,
                'function_code' => 1, 'space_code' => 1, 'weekday' => 1, 'start_minute' => 480, 'end_minute' => 540,
                'valid_from' => '2027-03-01', 'valid_until' => '2027-06-01', 'recorded_by' => $request->user()->id,
            ];
            $this->denied($db, fn () => $db->table(SessoesAeeService::OFFERS)->insert([...$row, 'school_id' => self::ESCOLA_A2]), '23503');
            $this->denied($db, fn () => $db->table(SessoesAeeService::OFFERS)->insert([...$row, 'staff_member_id' => $outside]), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::OFFERS)->insert([...$row, 'function_code' => 2]), '23514');
            $offer = $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01');
            $session = [
                'id' => Str::uuid()->toString(), 'offer_version_id' => $offer, 'offer_id' => $offer, 'session_on' => '2027-03-01',
                'revision' => 1, 'previous_version_id' => null, 'outcome_code' => 1, 'cancellation_code' => null,
                'presence_code' => 1, 'pedagogical_note' => 'Leu de 5 a 10 palavras.', 'recorded_by' => $request->user()->id,
            ];
            $this->denied($db, fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'session_on' => '2027-03-02']), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'presence_code' => null]), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'outcome_code' => 2, 'cancellation_code' => 4]), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'pedagogical_note' => 'CID F84.0']), '23514');
            $this->assertTrue($db->table(SessoesAeeService::SESSIONS)->insert($session));
            $this->denied($db, fn () => $db->table(SessoesAeeService::SESSIONS)->insert([...$session, 'id' => Str::uuid()->toString()]), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::SESSIONS)->where('id', $session['id'])->update(['presence_code' => 2]), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::OFFERS)->where('id', $offer)->delete(), '23514');
            $this->denied($db, fn () => $db->table(SessoesAeeService::OFFERS)->insert([...$row, 'offer_id' => $offer, 'revision' => 2, 'previous_version_id' => $offer]), '23514');
            $migration = require database_path('migrations/tenant/2026_12_09_000090_create_aee_session_facts.php');
            $this->denied($db, fn () => $migration->down(), '23514');
        });
    }

    public function test_rollback_da_auditoria_e_trava_propria(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            [$teacher] = $this->teachers($db);
            $service = app(SessoesAeeService::class);
            $offer = $service->registrarOferta($request, $entry, null, $teacher, 1, 1, 480, 540, '2027-03-01', '2027-06-01');
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $service->registrarSessao($request, $entry, $offer, '2027-03-01', 1, null, 1);
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $e) {
                $this->assertSame('Falha fictícia de auditoria', $e->getMessage());
            }
            $this->assertSame(0, $db->table(SessoesAeeService::SESSIONS)->count());
            config()->set('database.connections.aee_concurrent', $db->getConfig());
            DB::purge('aee_concurrent');
            $second = DB::connection('aee_concurrent');
            try {
                $second->beginTransaction();
                $this->assertFalse($second->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [SessoesAeeService::LOCK_KEY])->acquired);
            } finally {
                $second->rollBack();
                DB::purge('aee_concurrent');
            }
        });
    }

    private function curricularSnapshot(Connection $db): array
    {
        return (array) $db->selectOne(<<<'SQL'
            SELECT (SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text, '[]')) FROM attendance_sessions t) AS sessions,
                (SELECT md5(COALESCE(jsonb_agg(to_jsonb(t) ORDER BY to_jsonb(t)::text)::text, '[]')) FROM attendance_marks t) AS marks
            SQL);
    }

    private function teachers(Connection $db): array
    {
        $ids = [];
        foreach ([[self::ESCOLA_A1, 'teacher'], [self::ESCOLA_A1, 'teacher'], [self::ESCOLA_A2, 'teacher'], [self::ESCOLA_A1, 'assistant']] as [$school, $role]) {
            $id = Str::uuid()->toString();
            $db->table('staff_members')->insert([
                'id' => $id, 'school_id' => $school, 'full_name' => 'Professor fictício '.Str::random(8),
                'role' => $role, 'status' => 'active',
            ]);
            $ids[] = $id;
        }

        return $ids;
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
        $request = Request::create('/teste-sessao-aee', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('sessao-aee', new ArraySessionHandler(120)));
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

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $e) {
            $this->assertSame([$reason], $e->errors()['sessao_aee']);
        }
    }

    private function forbidden(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Operação não autorizada aceita.');
        } catch (AuthorizationException $e) {
            $this->assertFalse($e->hasStatus() && $e->status() !== 403);
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    private function denied(Connection $db, callable $operation, string $state): void
    {
        try {
            $db->transaction($operation);
            $this->fail('DML incompatível aceito.');
        } catch (QueryException $e) {
            $this->assertSame($state, $e->getCode());
        }
    }
}
