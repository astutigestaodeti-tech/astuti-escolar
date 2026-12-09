<?php

namespace Tests\Feature\BuscaAtiva;

use App\Audit\AuditTrail;
use App\BuscaAtiva\EpisodiosBuscaAtivaService;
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

final class EpisodiosBuscaAtivaServiceTest extends TwoMunicipalityTestCase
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

    public function test_episodio_retorno_posterior_consecutivo_e_preservacao_do_legado(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($director, $secretary): void {
            [$entry, $student, $year] = $this->fixture($db);
            $class = $this->allocation($db, $entry, $year);
            $legacy = Str::uuid()->toString();
            $db->table('active_search_cases')->insert([
                'id' => $legacy, 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year, 'student_id' => $student, 'status' => 'open',
                'opened_at' => now(), 'updated_by' => $director->user()->id,
            ]);
            $before = $db->table('active_search_cases')->where('id', $legacy)->sole();
            $s = app(EpisodiosBuscaAtivaService::class);
            $episode = $s->abrir($director, $entry, $director->user()->id, 1, '2027-03-02');
            $this->refused(fn () => $s->abrir($director, $entry, $director->user()->id, 1, '2027-03-02'), 'episodio_em_andamento');
            $attempt = $s->registrarTransicao($director, $entry, $episode, 2, 2, '2027-03-02');
            $this->refused(fn () => $s->registrarTransicao($director, $entry, $episode, 3, 3, '2027-03-02'), 'versao_desatualizada_refaca_consulta');
            $contact = $s->registrarTransicao($secretary, $entry, $attempt, 3, 3, '2027-03-03');
            $this->forbidden(fn () => $s->registrarTransicao($secretary, $entry, $contact, 4, 4, '2027-03-03'));
            $referral = $s->registrarTransicao($director, $entry, $contact, 4, 4, '2027-03-03');
            $replacement = $s->substituirResponsavel($director, $entry, $referral, $secretary->user()->id, 5, '2027-03-04');
            $plan = $s->revisarAcao($secretary, $entry, $replacement, 5, '2027-03-05');
            $this->assertSame($plan, $s->revisarAcao($secretary, $entry, $plan, 5, '2027-03-05'));
            $this->assertSame(4, $s->consultar($director, $entry)['episodios'][0]['estado']);
            $this->refused(fn () => $s->encerrar($director, $entry, $plan, 1), 'retorno_deve_ser_registrado');
            // Três presenças anteriores/inclusive abertura não comprovam retorno.
            foreach (['2027-02-25', '2027-02-26', '2027-03-01'] as $day) {
                $this->mark($db, $class, $student, $day);
            }
            $this->refused(fn () => $s->registrarTransicao($director, $entry, $plan, 5, 7, '2027-03-05'), 'retorno_sem_evidencia');
            $this->advance($director, '2027-03-04');
            $this->mark($db, $class, $student, '2027-03-02');
            $this->mark($db, $class, $student, '2027-03-04');
            $this->refused(fn () => $s->registrarTransicao($director, $entry, $plan, 5, 7, '2027-03-05'), 'retorno_sem_evidencia');
            $middle = $this->mark($db, $class, $student, '2027-03-03', 'justified');
            $this->refused(fn () => $s->registrarTransicao($director, $entry, $plan, 5, 7, '2027-03-05'), 'retorno_sem_evidencia');
            $db->table('attendance_marks')->where('id', $middle)->update(['status' => 'present']);
            $returned = $s->registrarTransicao($director, $entry, $plan, 5, 7, '2027-03-05');
            $snapshot = $db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $returned)->sole();
            $proof = json_decode($snapshot->return_evidence, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['2027-03-02', '2027-03-03', '2027-03-04'], array_column($proof, 'day'));
            $this->assertSame($middle, $proof[1]['mark_id']);
            $db->table('attendance_marks')->where('id', $middle)->update(['status' => 'absent']);
            $this->refused(fn () => $s->encerrar($director, $entry, $returned, 1), 'retorno_sem_evidencia');
            $db->table('attendance_marks')->where('id', $middle)->update(['status' => 'present']);
            $closed = $s->encerrar($director, $entry, $returned, 1);
            $this->assertEquals($snapshot, $db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $returned)->sole());
            $history = $s->consultar($director, $entry)['episodios'][0];
            $this->assertTrue($history['resolucao_registrada']);
            $this->assertSame($closed, $history['cabeca_id']);
            $this->assertCount(8, $history['eventos']);
            $this->assertSame(['2027-03-02', '2027-03-03', '2027-03-04'], $history['eventos'][6]['datas_evidencia']);
            $this->assertStringNotContainsString($middle, json_encode($history, JSON_THROW_ON_ERROR));
            $next = $s->abrir($director, $entry, $director->user()->id, 1, '2027-03-05');
            $this->assertNotSame($episode, $next);
            $this->refused(fn () => $s->registrarTransicao($director, $entry, $next, 5, 7, '2027-03-05'), 'retorno_sem_evidencia');
            $this->assertEquals($before, $db->table('active_search_cases')->where('id', $legacy)->sole());
            $this->assertSame(0, $db->table('active_search_contacts')->count());
            $this->assertSame(0, $db->table('issued_documents')->where('active_search_case_id', $legacy)->count());
            $this->assertSame(6, $db->table('attendance_marks')->where('student_id', $student)->count());
            $logs = $db->table('audit_logs')->where('auditable_type', EpisodiosBuscaAtivaService::AUDIT_TYPE)->get();
            $this->assertSame(9, $logs->filter(fn ($log): bool => ! str_ends_with($log->action, '.viewed'))->count());
            foreach ($logs as $log) {
                $this->assertNull($log->before);
                $metadata = json_decode($log->after, true, flags: JSON_THROW_ON_ERROR);
                foreach (['student_id', 'responsible_user_id', 'return_evidence', 'closure_code', 'next_action_code', 'mark_id', 'full_name', 'address', 'phone'] as $key) {
                    $this->assertArrayNotHasKey($key, $metadata);
                }
                $this->assertStringNotContainsString($student, $log->after);
                $this->assertStringNotContainsString($middle, $log->after);
            }
        });
    }

    public function test_escopo_responsavel_prazo_e_transferencia_sem_resolucao(): void
    {
        $director = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $secretary = $this->requestFor('school_secretary', [self::ESCOLA_A1]);
        $outside = $this->requestFor('school_director', [self::ESCOLA_A2]);
        $teacher = $this->requestFor('teacher', [self::ESCOLA_A1]);
        $manager = $this->requestFor('municipal_manager');
        $missing = $this->requestFor('school_director', [self::ESCOLA_A1], false);
        $expired = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $expired->session()->put('astuti.two_factor.verified_at', now()->subSeconds(901)->getTimestamp());
        $this->tenant(function (Connection $db) use ($director, $secretary, $outside, $teacher, $manager, $missing, $expired): void {
            [$entry, , , $otherEntry] = $this->fixture($db);
            $s = app(EpisodiosBuscaAtivaService::class);
            foreach ([$outside, $teacher, $manager, $missing, $expired] as $denied) {
                $this->forbidden(fn () => $s->consultar($denied, $entry));
                $this->forbidden(fn () => $s->abrir($denied, $entry, $director->user()->id, 1, '2027-03-02'));
            }
            $this->forbidden(fn () => $s->consultar($director, $otherEntry));
            foreach ([$outside, $teacher, $manager] as $invalid) {
                $this->refused(fn () => $s->abrir($director, $entry, $invalid->user()->id, 1, '2027-03-02'), 'responsavel_indisponivel_na_escola');
            }
            $this->refused(fn () => $s->abrir($director, $entry, $director->user()->id, 8, '2027-03-02'), 'acao_invalida');
            $this->refused(fn () => $s->abrir($director, $entry, $director->user()->id, 1, '2027-03-01'), 'prazo_interno_invalido');
            $this->refused(fn () => $s->abrir($director, $entry, $director->user()->id, 1, '2027-04-01'), 'prazo_interno_invalido');
            $opening = $s->abrir($director, $entry, $director->user()->id, 1, '2027-03-02');
            $this->refused(fn () => $s->encerrar($director, $entry, $opening, 2), 'encerramento_sem_suporte_cadastral');
            $this->refused(fn () => $s->substituirResponsavel($director, $entry, $opening, $director->user()->id, 1, '2027-03-02'), 'responsavel_inalterado');
            // Responsável perdeu o escopo; não alterar o histórico.
            DB::connection('platform')->table('school_scopes')->whereIn('membership_id', DB::connection('platform')->table('memberships')
                ->where('user_id', $director->user()->id)->select('id'))->delete();
            $this->assertFalse($s->consultar($secretary, $entry)['episodios'][0]['responsavel_disponivel']);
            $this->refused(fn () => $s->registrarTransicao($secretary, $entry, $opening, 2, 2, '2027-03-02'), 'responsavel_indisponivel_na_escola');
            $new = $s->substituirResponsavel($secretary, $entry, $opening, $secretary->user()->id, 2, '2027-03-02');
            $this->advance($secretary, '2027-03-03');
            $this->assertTrue($s->consultar($secretary, $entry)['episodios'][0]['prazo_vencido']);
            $db->table('student_enrollments')->where('id', $entry)->update(['status' => 'transferred', 'ended_at' => '2027-03-03']);
            $this->refused(fn () => $s->registrarTransicao($secretary, $entry, $new, 5, 7, '2027-03-04'), 'vinculo_inativo_ou_encerrado');
            $this->refused(fn () => $s->encerrar($secretary, $entry, $new, 1), 'vinculo_inativo_ou_encerrado');
            $this->refused(fn () => $s->encerrar($secretary, $entry, $new, 3), 'encerramento_sem_suporte_cadastral');
            $closed = $s->encerrar($secretary, $entry, $new, 2);
            $history = $s->consultar($secretary, $entry);
            $this->assertTrue($history['transferido']);
            $this->assertTrue($history['episodios'][0]['encerrado']);
            $this->assertFalse($history['episodios'][0]['resolucao_registrada']);
            $this->assertSame($closed, $history['episodios'][0]['cabeca_id']);
            // A viagem no tempo venceu o 2FA desta requisição; renovar antes de consultar.
            app(TwoFactorSession::class)->markVerified($outside, $outside->user());
            $this->assertSame([], $s->consultar($outside, $otherEntry)['episodios']);
            $this->refused(fn () => $s->abrir($secretary, $entry, $secretary->user()->id, 1, '2027-03-04'), 'vinculo_inativo_ou_encerrado');
        });
    }

    public function test_check_sql_imutabilidade_prova_e_down(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry, $student, $year] = $this->fixture($db);
            $class = $this->allocation($db, $entry, $year);
            $s = app(EpisodiosBuscaAtivaService::class);
            $episode = $s->abrir($request, $entry, $request->user()->id, 1, '2027-03-02');
            $row = [
                'id' => Str::uuid()->toString(), 'episode_id' => $episode, 'enrollment_id' => $entry,
                'school_id' => self::ESCOLA_A1, 'school_year_id' => $year, 'revision' => 2, 'previous_version_id' => $episode,
                'event_code' => 5, 'event_on' => '2027-03-04', 'responsible_user_id' => $request->user()->id,
                'next_action_code' => 7, 'due_on' => '2027-03-05', 'closure_code' => null, 'recorded_by' => $request->user()->id,
            ];
            $this->denied($db, fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$row, 'school_id' => self::ESCOLA_A2]), '23503');
            $this->denied($db, fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$row, 'return_evidence' => '[{}, {}, {}]']), '23514');
            foreach (['2027-03-02', '2027-03-03', '2027-03-04'] as $day) {
                $this->mark($db, $class, $student, $day);
            }
            $this->denied($db, fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$row, 'responsible_user_id' => Str::uuid()->toString()]), '23514');
            $this->assertTrue($db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$row, 'return_evidence' => '[{}, {}, {}]']));
            $proof = json_decode($db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $row['id'])->value('return_evidence'), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame(['2027-03-02', '2027-03-03', '2027-03-04'], array_column($proof, 'day'));
            $this->denied($db, fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->insert([...$row, 'id' => Str::uuid()->toString()]), '23514');
            $this->denied($db, fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $episode)->update(['event_code' => 2]), '23514');
            $this->denied($db, fn () => $db->table(EpisodiosBuscaAtivaService::TABLE)->where('id', $episode)->delete(), '23514');
            $migration = require database_path('migrations/tenant/2026_12_09_000091_create_active_search_episode_events.php');
            $this->denied($db, fn () => $migration->down(), '23514');
        });
    }

    public function test_auditoria_atomica_e_trava_propria(): void
    {
        $request = $this->requestFor('school_director', [self::ESCOLA_A1]);
        $this->tenant(function (Connection $db) use ($request): void {
            [$entry] = $this->fixture($db);
            $s = app(EpisodiosBuscaAtivaService::class);
            $this->mock(AuditTrail::class, function ($mock): void {
                $mock->shouldReceive('record')->once()->andThrow(new RuntimeException('Falha fictícia de auditoria'));
            });
            try {
                $s->abrir($request, $entry, $request->user()->id, 1, '2027-03-02');
                $this->fail('Falha de auditoria ignorada.');
            } catch (RuntimeException $e) {
                $this->assertSame('Falha fictícia de auditoria', $e->getMessage());
            }
            $this->assertSame(0, $db->table(EpisodiosBuscaAtivaService::TABLE)->count());
            // A trava de um savepoint desfeito é liberada; conferir a trava de uma
            // gravação bem-sucedida, mantida até o fim da transação externa do teste.
            $this->app->forgetInstance(AuditTrail::class);
            $s = app(EpisodiosBuscaAtivaService::class);
            $s->abrir($request, $entry, $request->user()->id, 1, '2027-03-02');
            config()->set('database.connections.episodio_concurrent', $db->getConfig());
            DB::purge('episodio_concurrent');
            $second = DB::connection('episodio_concurrent');
            try {
                $second->beginTransaction();
                $this->assertFalse($second->selectOne('SELECT pg_try_advisory_xact_lock(CAST(? AS bigint)) AS acquired', [EpisodiosBuscaAtivaService::LOCK_KEY])->acquired);
            } finally {
                $second->rollBack();
                DB::purge('episodio_concurrent');
            }
        });
    }

    private function advance(Request $request, string $day): void
    {
        $this->travelTo(Carbon::parse($day.' 10:00:00', 'America/Sao_Paulo'));
        app(TwoFactorSession::class)->markVerified($request, $request->user());
    }

    private function allocation(Connection $db, string $entry, string $year): string
    {
        $class = Str::uuid()->toString();
        $db->table('school_classes')->insert([
            'id' => $class, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year, 'name' => 'Turma fictícia busca ativa',
            'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        $db->table('enrollment_class_allocations')->insert([
            'id' => Str::uuid()->toString(), 'enrollment_id' => $entry, 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year,
            'school_class_id' => $class, 'class_type' => 6, 'class_inep_stage_code' => 14, 'valid_from' => '2027-02-15',
            'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id, 'source' => 'ingresso', 'reason' => 'Fixture fictícia',
        ]);
        $db->table('school_calendar_days')->insert([
            'id' => Str::uuid()->toString(), 'school_year_id' => $year, 'school_id' => self::ESCOLA_A1,
            'date' => '2027-03-01', 'kind' => 'event', 'description' => 'Calendário fictício',
        ]);

        return $class;
    }

    private function mark(Connection $db, string $class, string $student, string $day, string $status = 'present'): string
    {
        $session = Str::uuid()->toString();
        $mark = Str::uuid()->toString();
        $db->table('attendance_sessions')->insert([
            'id' => $session, 'school_class_id' => $class, 'attendance_date' => $day, 'recorded_at' => now(),
            'recorded_by' => $this->auditFixtureUser->id,
        ]);
        $db->table('attendance_marks')->insert([
            'id' => $mark, 'attendance_session_id' => $session, 'student_id' => $student, 'status' => $status,
        ]);

        return $mark;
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
        $request = Request::create('/teste-episodio-busca-ativa', 'POST');
        $request->setUserResolver(fn (): User => $user);
        $request->setLaravelSession(new Store('episodio-busca-ativa', new ArraySessionHandler(120)));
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
            $this->assertSame([$reason], $e->errors()['episodio_busca_ativa']);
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
