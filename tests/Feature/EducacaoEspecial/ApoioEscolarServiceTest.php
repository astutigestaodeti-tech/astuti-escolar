<?php

namespace Tests\Feature\EducacaoEspecial;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\ApoioEscolarService;
use App\EducacaoEspecial\EstadoEducacaoEspecialService;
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

final class ApoioEscolarServiceTest extends TwoMunicipalityTestCase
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

    public function test_necessidade_decisao_atribuicao_ausencia_substituicao_e_compartilhamento(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, , $year] = $this->fixture($db);
            [$staff, $replacement, $outside, $secondReplacement] = $this->staff($db);
            $s = app(ApoioEscolarService::class);
            $this->assertSame('necessidade_nao_registrada', $s->cobertura($request, $entry, '2027-03-01')['funcoes'][1]['situacao']);
            $need = $s->registrarNecessidade($request, $entry, 1, '2027-03-01', '2027-06-01');
            $this->assertSame($need, $s->registrarNecessidade($request, $entry, 1, '2027-03-01', '2027-06-01'));
            $this->refused(fn () => $s->registrarNecessidade($request, $entry, 1, '2027-04-01', '2027-07-01'), 'necessidade_sobreposta');
            $this->assertSame('decisao_pendente', $s->cobertura($request, $entry, '2027-03-01')['funcoes'][1]['situacao']);
            $pending = $s->decidir($request, $entry, $need, null, 1, '2027-03-01');
            $this->refused(fn () => $s->atribuir($request, $entry, $need, $pending, null, $staff, '2027-03-01', '2027-06-01'), 'decisao_de_apoio_exigida');
            $decision = $s->decidir($request, $entry, $need, $pending, 2, '2027-03-01');
            $this->assertSame('profissional_nao_atribuido', $s->cobertura($request, $entry, '2027-03-01')['funcoes'][1]['situacao']);
            $this->refused(fn () => $s->atribuir($request, $entry, $need, $decision, null, $outside, '2027-03-01', '2027-06-01'), 'profissional_indisponivel_na_escola');
            $assignment = $s->atribuir($request, $entry, $need, $decision, null, $staff, '2027-03-01', '2027-06-01');
            $need2 = $s->registrarNecessidade($request, $entry, 2, '2027-03-01', '2027-06-01');
            $decision2 = $s->decidir($request, $entry, $need2, null, 2, '2027-03-01');
            $assignment2 = $s->atribuir($request, $entry, $need2, $decision2, null, $staff, '2027-03-01', '2027-06-01');
            // Outro vínculo da própria escola, mesmo profissional no mesmo dia.
            $anotherStudent = Str::uuid()->toString();
            $anotherEntry = Str::uuid()->toString();
            $db->table('students')->insert(['id' => $anotherStudent, 'full_name' => 'Outro aluno fictício']);
            $db->table('student_enrollments')->insert([
                'id' => $anotherEntry, 'student_id' => $anotherStudent, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-15',
            ]);
            $anotherNeed = $s->registrarNecessidade($request, $anotherEntry, 1, '2027-03-01', '2027-06-01');
            $anotherDecision = $s->decidir($request, $anotherEntry, $anotherNeed, null, 2, '2027-03-01');
            $s->atribuir($request, $anotherEntry, $anotherNeed, $anotherDecision, null, $staff, '2027-03-01', '2027-06-01');
            $coverage = $s->cobertura($request, $entry, '2027-03-01');
            $this->assertFalse($coverage['prova_atendimento']);
            $this->assertSame('atribuicao_registrada_sem_ausencia_registrada', $coverage['funcoes'][1]['situacao']);
            $this->assertFalse($coverage['funcoes'][1]['pendencia']);
            $this->refused(fn () => $s->substituir($request, $entry, $need, $assignment, $replacement, '2027-03-01'), 'ausencia_registrada_exigida');
            $absence = $s->registrarAusencia($request, $entry, $need, $assignment, '2027-03-01');
            $this->assertSame($absence, $s->registrarAusencia($request, $entry, $need2, $assignment2, '2027-03-01'));
            $coverage = $s->cobertura($request, $entry, '2027-03-01');
            $this->assertTrue($coverage['funcoes'][1]['pendencia']);
            $this->assertSame('ausencia_sem_substituicao', $coverage['funcoes'][2]['situacao']);
            $this->assertSame('ausencia_sem_substituicao', $s->cobertura($request, $anotherEntry, '2027-03-01')['funcoes'][1]['situacao']);
            $this->refused(fn () => $s->substituir($request, $entry, $need, $assignment, $staff, '2027-03-01'), 'substituto_indisponivel');
            $this->refused(fn () => $s->substituir($request, $entry, $need, $assignment, $outside, '2027-03-01'), 'profissional_indisponivel_na_escola');
            $sub = $s->substituir($request, $entry, $need, $assignment, $replacement, '2027-03-01');
            $this->assertSame($sub, $s->substituir($request, $entry, $need, $assignment, $replacement, '2027-03-01'));
            $coverage = $s->cobertura($request, $entry, '2027-03-01');
            $this->assertSame('substituicao_registrada', $coverage['funcoes'][1]['situacao']);
            $this->assertSame('ausencia_sem_substituicao', $coverage['funcoes'][2]['situacao']);
            $this->assertSame('atribuicao_registrada_sem_ausencia_registrada', $s->cobertura($request, $entry, '2027-03-02')['funcoes'][1]['situacao']);
            $s->registrarAusencia($request, $entry, $need, $assignment, '2027-03-01', $replacement);
            $this->assertSame('substituto_indisponivel', $s->cobertura($request, $entry, '2027-03-01')['funcoes'][1]['situacao']);
            $this->refused(fn () => $s->substituir($request, $entry, $need, $assignment, $secondReplacement, '2027-03-01'), 'versao_desatualizada_refaca_consulta');
            $second = $s->substituir($request, $entry, $need, $assignment, $secondReplacement, '2027-03-01', $sub);
            $this->assertSame($second, $s->cobertura($request, $entry, '2027-03-01')['funcoes'][1]['substituicao_id']);
            $this->assertSame('substituicao_registrada', $s->cobertura($request, $entry, '2027-03-01')['funcoes'][1]['situacao']);
            $this->assertSame(2, $db->table(ApoioEscolarService::SUBSTITUTIONS)->count());
            $this->assertSame(0, $db->table(EstadoEducacaoEspecialService::TABLE)->count());
            $this->assertSame('active', $db->table('student_enrollments')->where('id', $entry)->value('status'));
            $logs = $db->table('audit_logs')->where('auditable_type', ApoioEscolarService::AUDIT_TYPE)->get();
            $this->assertSame(14, $logs->filter(fn ($log): bool => ! str_ends_with($log->action, '.viewed'))->count());
            foreach ($logs as $log) {
                $this->assertNull($log->before);
                $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                foreach (['student_id', 'staff_member_id', 'substitute_staff_member_id', 'decision_code', 'full_name', 'text', 'reason'] as $field) {
                    $this->assertArrayNotHasKey($field, $metadata);
                }
                $this->assertStringNotContainsString($staff, $log->after);
                $this->assertStringNotContainsString($replacement, $log->after);
            }
        });
    }

    public function test_versoes_escopo_datas_e_ausencia_de_ressurreicao_da_escala(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $fora = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $professor = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $secretaria = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $missing = $this->requestFor('municipal_manager', verified: false);
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($request, $fora, $professor, $secretaria, $missing, $expired): void {
            [$entry, , , $outside] = $this->fixture($db);
            [$staff] = $this->staff($db);
            $s = app(ApoioEscolarService::class);
            foreach ([$fora, $professor, $missing, $expired] as $denied) {
                $this->forbidden(fn () => $s->cobertura($denied, $entry, '2027-03-01'));
                $this->forbidden(fn () => $s->registrarNecessidade($denied, $entry, 1, '2027-03-01', '2027-06-01'));
            }
            $this->forbidden(fn () => $s->registrarNecessidade($request, $outside, 1, '2027-03-01', '2027-06-01'));
            $this->refused(fn () => $s->registrarNecessidade($request, $entry, 6, '2027-03-01', '2027-06-01'), 'funcao_invalida');
            $this->refused(fn () => $s->registrarNecessidade($request, $entry, 1, '2027-02-28', '2027-06-01'), 'inicio_retroativo_nao_permitido');
            $this->refused(fn () => $s->registrarNecessidade($request, $entry, 1, '2027-03-01', '2027-12-19'), 'periodo_fora_da_vigencia');
            $need = $s->registrarNecessidade($secretaria, $entry, 1, '2027-03-01', '2027-06-01');
            $d1 = $s->decidir($request, $entry, $need, null, 2, '2027-03-01');
            $a1 = $s->atribuir($request, $entry, $need, $d1, null, $staff, '2027-03-01', '2027-06-01');
            $original = $db->table(ApoioEscolarService::DECISIONS)->where('id', $d1)->sole();
            $this->refused(fn () => $s->registrarAusencia($request, $entry, $need, $a1, '2027-03-02'), 'dia_futuro');
            $d2 = $s->decidir($request, $entry, $need, $d1, 2, '2027-04-01');
            $this->refused(fn () => $s->decidir($request, $entry, $need, $d1, 3, '2027-04-02'), 'versao_desatualizada_refaca_consulta');
            $this->assertSame('profissional_nao_atribuido', $s->cobertura($request, $entry, '2027-04-01')['funcoes'][1]['situacao']);
            $a2 = $s->atribuir($request, $entry, $need, $d2, $a1, $staff, '2027-04-01', '2027-04-10');
            $this->assertSame('profissional_nao_atribuido', $s->cobertura($request, $entry, '2027-04-10')['funcoes'][1]['situacao']);
            $s->atribuir($request, $entry, $need, $d2, $a2, null, '2027-04-15', '2027-06-01');
            $this->assertSame('profissional_nao_atribuido', $s->cobertura($request, $entry, '2027-04-15')['funcoes'][1]['situacao']);
            $d3 = $s->decidir($request, $entry, $need, $d2, 3, '2027-05-01');
            $this->assertSame('apoio_nao_definido_na_decisao', $s->cobertura($request, $entry, '2027-05-01')['funcoes'][1]['situacao']);
            $this->assertSame($d3, $s->cobertura($request, $entry, '2027-05-01')['funcoes'][1]['decisao_id']);
            $this->assertSame('necessidade_nao_registrada', $s->cobertura($request, $entry, '2027-06-01')['funcoes'][1]['situacao']);
            $this->assertEquals($original, $db->table(ApoioEscolarService::DECISIONS)->where('id', $d1)->sole());
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-03-15']);
            $this->assertSame('vinculo_ou_ano_fora_do_recorte', $s->cobertura($request, $entry, '2027-03-15')['funcoes'][1]['situacao']);
            $this->refused(fn () => $s->registrarNecessidade($request, $entry, 3, '2027-03-01', '2027-06-01'), 'vinculo_inativo_ou_encerrado');
        });
    }

    public function test_dml_direto_escopo_imutabilidade_e_down_protegido(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, , $year] = $this->fixture($db);
            [$staff, , $outside] = $this->staff($db);
            $s = app(ApoioEscolarService::class);
            $need = $s->registrarNecessidade($request, $entry, 1, '2027-03-01', '2027-06-01');
            $row = [
                'id' => Str::uuid()->toString(), 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'function_code' => 3, 'valid_from' => '2027-03-01',
                'valid_until' => '2027-06-01', 'recorded_by' => $request->user()->id,
            ];
            $this->denied($db, fn () => $db->table(ApoioEscolarService::NEEDS)->insert([...$row, 'school_id' => self::ESCOLA_A2]), '23503');
            $this->denied($db, fn () => $db->table(ApoioEscolarService::NEEDS)->insert([...$row, 'function_code' => 6]), '23514');
            $this->denied($db, fn () => $db->table(ApoioEscolarService::NEEDS)->insert([...$row, 'function_code' => 1]), '23P01');
            $decision = $s->decidir($request, $entry, $need, null, 2, '2027-03-01');
            $draft = [
                'id' => Str::uuid()->toString(), 'need_id' => $need, 'decision_id' => $decision, 'revision' => 1,
                'previous_version_id' => null, 'staff_member_id' => $outside, 'valid_from' => '2027-03-01',
                'valid_until' => '2027-06-01', 'recorded_by' => $request->user()->id,
            ];
            $this->denied($db, fn () => $db->table(ApoioEscolarService::ASSIGNMENTS)->insert($draft), '23514');
            $assignment = $s->atribuir($request, $entry, $need, $decision, null, $staff, '2027-03-01', '2027-06-01');
            $this->denied($db, fn () => $db->table(ApoioEscolarService::ASSIGNMENTS)->insert([...$draft, 'staff_member_id' => $staff]), '23514');
            $this->denied($db, fn () => $db->table(ApoioEscolarService::DECISIONS)->where('id', $decision)->update(['decision_code' => 3]), '23514');
            $this->denied($db, fn () => $db->table(ApoioEscolarService::NEEDS)->where('id', $need)->delete(), '23514');
            $absence = $s->registrarAusencia($request, $entry, $need, $assignment, '2027-03-01');
            $this->denied($db, fn () => $db->table(ApoioEscolarService::SUBSTITUTIONS)->insert([
                'id' => Str::uuid()->toString(), 'assignment_id' => $assignment, 'absence_id' => $absence,
                'substitute_staff_member_id' => $staff, 'service_on' => '2027-03-01', 'revision' => 1,
                'previous_version_id' => null, 'recorded_by' => $request->user()->id,
            ]), '23514');
            $migration = require database_path('migrations/tenant/2026_12_09_000089_create_school_support_facts.php');
            $this->denied($db, fn () => $migration->down(), '23514');
        });
    }

    public function test_falha_de_auditoria_reverte_e_trava_propria_disputada(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $s = app(ApoioEscolarService::class);
            $need = $s->registrarNecessidade($request, $entry, 1, '2027-03-01', '2027-06-01');
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $s->decidir($request, $entry, $need, null, 2, '2027-03-01');
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $e) {
                $this->assertSame('Falha fictícia de auditoria', $e->getMessage());
            }
            $this->assertSame(0, $db->table(ApoioEscolarService::DECISIONS)->count());
            config()->set('database.connections.apoio_concurrent', $db->getConfig());
            DB::purge('apoio_concurrent');
            $second = DB::connection('apoio_concurrent');
            try {
                $second->beginTransaction();
                $this->assertFalse($second->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [ApoioEscolarService::LOCK_KEY])->acquired);
            } finally {
                $second->rollBack();
                DB::purge('apoio_concurrent');
            }
        });
    }

    private function staff(Connection $db): array
    {
        $ids = [];
        foreach ([self::ESCOLA_A1, self::ESCOLA_A1, self::ESCOLA_A2, self::ESCOLA_A1] as $school) {
            $id = Str::uuid()->toString();
            $db->table('staff_members')->insert([
                'id' => $id, 'school_id' => $school, 'full_name' => 'Profissional fictício '.Str::random(8),
                'role' => 'assistant', 'status' => 'active',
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
        $request = Request::create('/teste-apoio-escolar', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('apoio-escolar', new ArraySessionHandler(120)));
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
            $this->assertSame([$reason], $e->errors()['apoio_escolar']);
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
