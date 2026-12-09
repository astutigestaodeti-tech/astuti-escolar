<?php

namespace Tests\Feature\EducacaoEspecial;

use App\Audit\AuditTrail;
use App\EducacaoEspecial\EstadoEducacaoEspecialService;
use App\EducacaoEspecial\PlanoPedagogicoService;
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

final class PlanoPedagogicoServiceTest extends TwoMunicipalityTestCase
{
    private const TABLE = PlanoPedagogicoService::TABLE;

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

    public function test_cadeias_independentes_rascunho_revisao_vigencia_encerramento_e_auditoria(): void
    {
        $gestor = $this->requestFor('municipal_manager');
        $diretor = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($gestor, $diretor): void {
            [$entry, $year] = $this->fixture($db);
            $s = app(PlanoPedagogicoService::class);
            $this->assertSame(['cabeca' => null, 'vigente' => null, 'agendada' => null], $s->consultar($diretor, $entry, 2));
            $this->assertSame(0, $db->table(EstadoEducacaoEspecialService::TABLE)->count());
            $estudo = $s->salvarRascunho($diretor, $entry, 1, null, '2027-03-01', 30, $this->content());
            $estudoVigente = $s->tornarVigente($diretor, $entry, 1, $estudo);
            $draft = $s->salvarRascunho($gestor, $entry, 2, null, '2027-03-01', 30, $this->content());
            $this->assertSame($draft, $s->salvarRascunho($gestor, $entry, 2, $draft, '2027-03-01', 30, $this->content()));
            $original = $db->table(self::TABLE)->where('id', $draft)->sole();
            $active = $s->tornarVigente($diretor, $entry, 2, $draft);
            $this->assertSame($active, $s->tornarVigente($diretor, $entry, 2, $draft));
            $this->assertSame($active, $s->consultar($diretor, $entry, 2)['vigente']['id']);
            $this->assertSame('2027-03-31', $s->consultar($diretor, $entry, 2)['vigente']['review_due_on']);
            $this->assertFalse($s->consultar($diretor, $entry, 2)['vigente']['family_informed']);
            $revised = [...$this->content(), 'objectives' => 'Selecionar cartões para comunicar escolhas'];
            $next = $s->salvarRascunho($diretor, $entry, 2, $active, '2027-03-01', 45, $revised);
            $r = $s->consultar($diretor, $entry, 2);
            $this->assertSame($next, $r['cabeca']['id']);
            $this->assertSame($active, $r['vigente']['id']);
            $this->assertSame($this->content()['objectives'], $r['vigente']['objectives']);
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, $active, '2027-03-01', 30, $revised), 'versao_desatualizada_refaca_consulta');
            $newActive = $s->tornarVigente($diretor, $entry, 2, $next);
            $this->assertSame($newActive, $s->consultar($diretor, $entry, 2)['vigente']['id']);
            $this->assertSame($revised['objectives'], $s->consultar($diretor, $entry, 2)['vigente']['objectives']);
            $closed = $s->encerrar($diretor, $entry, 2, $newActive, '2027-03-01');
            $this->assertSame($closed, $s->encerrar($diretor, $entry, 2, $newActive, '2027-03-01'));
            $this->assertNull($s->consultar($diretor, $entry, 2)['vigente']);
            $this->assertSame($estudoVigente, $s->consultar($diretor, $entry, 1)['vigente']['id']);
            $this->assertEquals($original, $db->table(self::TABLE)->where('id', $draft)->sole());
            $this->assertSame(7, $db->table(self::TABLE)->count());
            $this->assertSame([1, 2, 3, 4, 5], $db->table(self::TABLE)->where('kind', 2)->orderBy('revision')->pluck('revision')->map(fn ($n): int => (int) $n)->all());
            $this->assertSame('active', $db->table('student_enrollments')->where('id', $entry)->value('status'));
            $this->assertSame(0, $db->table(EstadoEducacaoEspecialService::TABLE)->count());
            $audits = $db->table('audit_logs')->where('auditable_type', PlanoPedagogicoService::AUDIT_TYPE)->get();
            $this->assertSame(7, $audits->filter(fn ($log): bool => ! str_ends_with($log->action, '.viewed'))->count());
            foreach ($audits as $log) {
                $this->assertNull($log->before);
                $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame($entry, $metadata['enrollment_id']);
                $this->assertSame($year, $metadata['school_year_id']);
                $this->assertSame(self::ESCOLA_A1, $metadata['school_id']);
                foreach (['barriers', 'accessibility_resources', 'objectives', 'strategies', 'student_id', 'family_informed', 'aee_teacher_participated'] as $field) {
                    $this->assertArrayNotHasKey($field, $metadata);
                }
                $this->assertStringNotContainsString('cartões', $log->after);
            }
        });
    }

    public function test_autorizacao_2fa_validacao_e_regularizacao_da_origem(): void
    {
        $diretor = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $fora = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $professor = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $coordenador = $this->requestFor('school_coordinator', [self::ESCOLA_A1]);
        $secretaria = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $expired = $this->requestFor('municipal_manager');
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $missing = $this->requestFor('municipal_manager', verified: false);
        $this->tenant(function (Connection $db) use ($diretor, $fora, $professor, $coordenador, $secretaria, $expired, $missing): void {
            [$entry] = $this->fixture($db);
            $s = app(PlanoPedagogicoService::class);
            foreach ([$fora, $professor, $coordenador, $expired, $missing] as $denied) {
                $this->forbidden(fn () => $s->consultar($denied, $entry, 2));
                $this->forbidden(fn () => $s->salvarRascunho($denied, $entry, 2, null, '2027-03-01', 30, $this->content()));
            }
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 3, null, '2027-03-01', 30, $this->content()), 'tipo_plano_invalido');
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-02-28', 30, $this->content()), 'inicio_retroativo_nao_permitido');
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 0, $this->content()), 'periodicidade_invalida');
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-12-01', 30, $this->content()), 'inicio_ou_revisao_fora_da_vigencia');
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 30, [...$this->content(), 'cid' => 'F84.0']), 'campos_pedagogicos_invalidos');
            foreach (['CID F84.0', 'F84.0', 'diagnóstico registrado', 'Laudo informado', 'medicação diária', '5 mg', 'TEA', 'tratamento clínico'] as $text) {
                foreach (['barriers', 'accessibility_resources', 'objectives', 'strategies'] as $field) {
                    $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 30, [...$this->content(), $field => $text]), 'conteudo_clinico_nao_permitido');
                }
            }
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 30, [...$this->content(), 'family_informed' => 'Nome fictício']), 'participacao_invalida');
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 30, [...$this->content(), 'strategies' => str_repeat('a', 501)]), 'texto_pedagogico_invalido');
            $this->assertSame(0, $db->table(self::TABLE)->count());
            $draft = $s->salvarRascunho($secretaria, $entry, 2, null, '2027-03-01', 30, [...$this->content(), 'coordination_participated' => false]);
            $this->refused(fn () => $s->tornarVigente($diretor, $entry, 2, $draft), 'participacao_pedagogica_nao_registrada');
            // Texto comum com números ("a 10") não é código CID e passa no serviço e no CHECK.
            $draft = $s->salvarRascunho($diretor, $entry, 2, $draft, '2027-03-01', 30, [...$this->content(), 'objectives' => 'Ler de 5 a 10 palavras e de 2 em 2 semanas comunicar escolhas']);
            $this->forbidden(fn () => $s->tornarVigente($expired, $entry, 2, $draft));
            $this->forbidden(fn () => $s->tornarVigente($fora, $entry, 2, $draft));
            $active = $s->tornarVigente($diretor, $entry, 2, $draft);
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-03-01']);
            $this->assertNull($s->consultar($diretor, $entry, 2)['vigente']);
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, $active, '2027-03-01', 30, $this->content()), 'vinculo_inativo_ou_encerrado');
            $this->forbidden(fn () => $s->encerrar($fora, $entry, 2, $active, '2027-03-01'));
            $closed = $s->encerrar($diretor, $entry, 2, $active, '2027-03-01');
            $this->assertSame('closed', $db->table(self::TABLE)->where('id', $closed)->value('status'));
        });
    }

    public function test_publicacao_futura_preserva_vigencia_atual_e_monotonicidade(): void
    {
        $diretor = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($diretor): void {
            [$entry] = $this->fixture($db);
            $s = app(PlanoPedagogicoService::class);
            $draft = $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 30, $this->content());
            $current = $s->tornarVigente($diretor, $entry, 2, $draft);
            $draft = $s->salvarRascunho($diretor, $entry, 2, $current, '2027-03-02', 30, $this->content());
            $scheduled = $s->tornarVigente($diretor, $entry, 2, $draft);
            $this->assertSame($scheduled, $s->tornarVigente($diretor, $entry, 2, $draft));
            $r = $s->consultar($diretor, $entry, 2);
            $this->assertSame($current, $r['vigente']['id']);
            $this->assertSame($scheduled, $r['agendada']['id']);
            $this->refused(fn () => $s->salvarRascunho($diretor, $entry, 2, $scheduled, '2027-03-01', 30, $this->content()), 'inicio_ou_revisao_fora_da_vigencia');
            $draft = $s->salvarRascunho($diretor, $entry, 2, $scheduled, '2027-03-02', 30, [...$this->content(), 'objectives' => 'Objetivo fictício revisado']);
            $replacement = $s->tornarVigente($diretor, $entry, 2, $draft);
            $draft = $s->salvarRascunho($diretor, $entry, 2, $replacement, '2027-03-03', 30, $this->content());
            $later = $s->tornarVigente($diretor, $entry, 2, $draft);
            $this->assertSame($replacement, $s->consultar($diretor, $entry, 2)['agendada']['id']);
            $this->travel(1)->days();
            $diretor->session()->put('astuti.two_factor.verified_at', now()->getTimestamp());
            $r = $s->consultar($diretor, $entry, 2);
            $this->assertSame($replacement, $r['vigente']['id']);
            $this->assertSame($later, $r['agendada']['id']);
            $this->travel(1)->days();
            $diretor->session()->put('astuti.two_factor.verified_at', now()->getTimestamp());
            $r = $s->consultar($diretor, $entry, 2);
            $this->assertSame($later, $r['vigente']['id']);
            $this->assertNull($r['agendada']);
            $this->assertSame(8, $db->table(self::TABLE)->count());
        });
    }

    public function test_trigger_checks_escopo_imutabilidade_e_rollback_nao_destrutivo(): void
    {
        $diretor = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($diretor): void {
            [$entry, $year] = $this->fixture($db);
            $row = [
                'id' => (string) Str::uuid(), 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'kind' => 2, 'revision' => 1, 'previous_version_id' => null,
                'status' => 'draft', 'valid_from' => '2027-03-01', 'review_due_on' => '2027-03-31', 'review_interval_days' => 30,
                ...$this->content(), 'closed_on' => null, 'recorded_by' => $diretor->user()->id,
            ];
            $this->denied($db, fn () => $db->table(self::TABLE)->insert([...$row, 'school_id' => self::ESCOLA_A2]), '23503');
            foreach ([
                ['kind' => 3], ['status' => 'active'], ['revision' => 2], ['review_due_on' => '2027-04-01'],
                ['strategies' => 'CID F84.0'], ['objectives' => 'medicamento 10 mg'], ['barriers' => 'diagnóstico informado'],
                ['accessibility_resources' => 'Laudo recebido'], ['barriers' => str_repeat('a', 501)],
            ] as $change) {
                $this->denied($db, fn () => $db->table(self::TABLE)->insert([...$row, ...$change]), strlen($change['barriers'] ?? '') > 500 ? '22001' : '23514');
            }
            $db->table(self::TABLE)->insert([...$row, 'recorded_at' => '2000-01-01T00:00:00+00:00']);
            $original = $db->table(self::TABLE)->sole();
            $this->assertNotSame('2000', substr($original->recorded_at, 0, 4));
            $active = [...$row, 'id' => (string) Str::uuid(), 'previous_version_id' => $row['id'], 'revision' => 2, 'status' => 'active'];
            $this->denied($db, fn () => $db->table(self::TABLE)->insert([...$active, 'objectives' => 'Outro objetivo fictício']), '23514');
            $this->denied($db, fn () => $db->table(self::TABLE)->insert([...$active, 'revision' => 3]), '23514');
            $db->table(self::TABLE)->insert($active);
            $this->denied($db, fn () => $db->table(self::TABLE)->insert([...$active, 'id' => (string) Str::uuid()]), '23514');
            $this->denied($db, fn () => $db->table(self::TABLE)->where('id', $row['id'])->update(['objectives' => 'Outro objetivo fictício']), '23514');
            $this->denied($db, fn () => $db->table(self::TABLE)->where('id', $row['id'])->delete(), '23514');
            $this->assertEquals($original, $db->table(self::TABLE)->where('id', $row['id'])->sole());
            $migration = require database_path('migrations/tenant/2026_12_09_000088_create_special_education_pedagogical_versions.php');
            $this->denied($db, fn () => $migration->down(), '23514');
        });
    }

    public function test_falha_de_auditoria_reverte_nova_versao(): void
    {
        $diretor = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($diretor): void {
            [$entry] = $this->fixture($db);
            $s = app(PlanoPedagogicoService::class);
            $draft = $s->salvarRascunho($diretor, $entry, 2, null, '2027-03-01', 30, $this->content());
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $s->tornarVigente($diretor, $entry, 2, $draft);
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $e) {
                $this->assertSame('Falha fictícia de auditoria', $e->getMessage());
            }
            $this->assertSame(1, $db->table(self::TABLE)->count());
            $this->assertSame('draft', $db->table(self::TABLE)->sole()->status);
        });
    }

    public function test_trava_consultiva_propria_em_duas_conexoes(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $db = DB::connection('tenant');
            config()->set('database.connections.plano_pedagogico_concurrent', $db->getConfig());
            DB::purge('plano_pedagogico_concurrent');
            $other = DB::connection('plano_pedagogico_concurrent');
            $db->beginTransaction();
            try {
                $db->selectOne('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [PlanoPedagogicoService::LOCK_KEY]);
                $other->beginTransaction();
                $lock = $other->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [PlanoPedagogicoService::LOCK_KEY]);
                $this->assertFalse($lock->acquired);
                $other->rollBack();
                $db->rollBack();
                $other->beginTransaction();
                $this->assertTrue($other->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [PlanoPedagogicoService::LOCK_KEY])->acquired);
            } finally {
                if ($other->transactionLevel() > 0) {
                    $other->rollBack();
                }
                if ($db->transactionLevel() > 0) {
                    $db->rollBack();
                }
                DB::purge('plano_pedagogico_concurrent');
            }
        });
    }

    private function content(): array
    {
        return [
            'barriers' => 'Ruído no ambiente durante atividades',
            'accessibility_resources' => 'Cartões de comunicação e rotina visual',
            'objectives' => 'Comunicar escolhas em atividades coletivas',
            'strategies' => 'Apresentar alternativas visuais com tempo de resposta',
            'aee_teacher_participated' => true, 'regular_teacher_participated' => true,
            'coordination_participated' => true, 'family_informed' => false,
        ];
    }

    private function fixture(Connection $db): array
    {
        $year = (string) Str::uuid();
        $student = (string) Str::uuid();
        $entry = (string) Str::uuid();
        $db->table('school_years')->insert([
            'id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
        ]);
        $db->table('students')->insert(['id' => $student, 'full_name' => 'Aluno fictício '.Str::random(8)]);
        $db->table('student_enrollments')->insert([
            'id' => $entry, 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year, 'status' => 'active', 'started_at' => '2027-02-15',
        ]);

        return [$entry, $year];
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
        $request = Request::create('/teste-plano-pedagogico', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('plano-pedagogico', new ArraySessionHandler(120)));
        $request->attributes->set('astuti.municipality', $this->municipioA);
        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function refused(callable $operation, string $reason): void
    {
        try {
            $operation();
            $this->fail('Operação incompatível aceita.');
        } catch (ValidationException $e) {
            $this->assertSame([$reason], $e->errors()['plano_pedagogico']);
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
