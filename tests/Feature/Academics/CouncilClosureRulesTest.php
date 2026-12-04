<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassCouncil;
use App\Models\Tenant\ClassCouncilStudent;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\DevelopmentAdminAccess;
use App\Security\Totp;
use App\Support\EmailNormalizer;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TwoMunicipalityTestCase;

class CouncilClosureRulesTest extends TwoMunicipalityTestCase
{
    private const TEACHER = 'docente-fechamento@example.invalid';

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 10:00:00'));
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->where('number', 1)->sole();
            $class = SchoolClass::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'name' => '1º Ano Fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Estudante Fictício Conselho', 'birth_date' => '2019-03-01']);
            $enrollment = StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'active', 'started_at' => '2027-02-01',
            ]);
            $teacher = StaffMember::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'role' => 'teacher',
                'status' => 'active', 'full_name' => 'Docente Fictício', 'institutional_email' => self::TEACHER,
            ]);
            ClassTeacherAssignment::query()->create([
                'id' => Str::uuid()->toString(), 'staff_member_id' => $teacher->id, 'school_class_id' => $class->id, 'starts_on' => '2027-02-01', 'is_main' => true,
            ]);
            $component = CurricularComponent::query()->where('active', true)->orderBy('display_order')->firstOrFail();
            GradeEntry::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $enrollment->id, 'school_class_id' => $class->id,
                'academic_period_id' => $period->id, 'curricular_component_id' => $component->id, 'grade' => 8.5,
                'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
            ]);
            $session = AttendanceSession::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'attendance_date' => '2027-02-03',
                'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
            ]);
            AttendanceMark::query()->create([
                'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $student->id, 'status' => 'justified',
            ]);

            return ['year' => $year->id, 'period' => $period->id, 'class' => $class->id, 'enrollment' => $enrollment->id];
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_antes_do_fechamento_professor_registra_parecer_e_conclusao_exige_data_e_participantes(): void
    {
        $this->login('teacher', self::TEACHER);
        $this->post($this->url(), $this->basePayload() + [
            'students' => [$this->ids['enrollment'] => ['opinion' => 'Parecer fictício inicial']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertForbidden();

        $this->login('school_coordinator');
        $page = $this->get($this->url())->assertOk()->assertSee('Ano letivo 2027')->assertSee('1º bimestre')
            ->assertSee('Salvar conselho');
        $this->dumpPage('conselho_ano_aberto', $page);
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertStatus(422);
        $this->post($this->url(), $this->basePayload() + ['meeting_date' => '2027-04-15'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertStatus(422);
        $this->post($this->url(), $this->basePayload() + ['meeting_date' => null, 'participants' => 'Direção fictícia'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertStatus(422);
        $this->assertSame('in_progress', $this->tenant(fn () => ClassCouncil::query()->sole()->status));

        $this->post($this->url(), $this->meeting())->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->tenant(fn () => ClassCouncil::query()->sole()->status));
    }

    public function test_periodo_fechado_exige_direcao_motivo_e_segundo_fator_real(): void
    {
        $this->login('school_director');
        $this->post($this->url(), $this->meeting())->assertRedirect()->assertSessionHasNoErrors();
        $this->closePeriod();
        $before = $this->tenant(fn (): array => $this->academicSnapshot());
        $this->login('teacher', self::TEACHER);
        $page = $this->get($this->url())->assertOk()->assertSee('Consulta somente leitura')->assertDontSee('Salvar conselho');
        $this->dumpPage('conselho_professor_periodo_fechado', $page);
        $this->post($this->url(), $this->basePayload() + [
            'motivo' => 'Correção administrativa fictícia', 'students' => [$this->ids['enrollment'] => ['opinion' => 'Parecer indevido']],
        ])->assertForbidden();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertForbidden();

        $reason = 'Correção administrativa fictícia';
        foreach (['school_secretary', 'municipal_manager'] as $role) {
            $this->login($role);
            $this->get($this->url())->assertForbidden();
            $this->post($this->url(), $this->meeting() + ['motivo' => $reason])->assertForbidden();
            $this->post($this->url().'/situacao', $this->transition('complete', $reason))->assertForbidden();
        }

        $user = $this->login('school_director');
        $page = $this->get($this->url())->assertOk()->assertSee('Motivo da alteração após o fechamento')
            ->assertSee('Motivo da conclusão após o fechamento')->assertSee('Somente a direção e a coordenação podem alterar o conselho.');
        $this->dumpPage('conselho_direcao_periodo_fechado', $page);
        $this->post($this->url(), $this->meeting())->assertSessionHasErrors('motivo');
        $this->post($this->url(), $this->meeting() + ['motivo' => 'curto'])->assertSessionHasErrors('motivo');
        $this->post($this->url(), $this->meeting() + ['motivo' => str_repeat('a', 501)])->assertSessionHasErrors('motivo');
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertSessionHasErrors('motivo');

        $this->withSession(['astuti.two_factor' => [
            'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret), 'verified_at' => now()->getTimestamp() - 901,
        ]])->post($this->url(), $this->meeting() + ['motivo' => $reason])->assertForbidden();
        $this->post($this->url().'/situacao', $this->transition('complete', $reason))->assertForbidden();

        // Mesmo que a exceção de desenvolvimento permita entrar, a correção exige TOTP real.
        $admin = $this->criarUsuario(EmailNormalizer::fromLogin('admin'));
        $this->vincular($admin, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $admin->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->app->instance('env', 'local');
        $expires = now()->getTimestamp() + 3600;
        config([
            'app.env' => 'local', 'auth.development_admin.enabled' => true,
            'auth.development_admin.ip' => '8.8.8.8', 'auth.development_admin.expires_at' => (string) $expires,
        ]);
        $this->actingAs($admin)->withServerVariables(['HTTPS' => 'on', 'REMOTE_ADDR' => '8.8.8.8', 'HTTP_CF_CONNECTING_IP' => '8.8.8.8'])
            ->withSession(['astuti.two_factor' => null, DevelopmentAdminAccess::SESSION_KEY => [
                'user_id' => $admin->id, 'expires_at' => $expires, 'ip' => '8.8.8.8', 'started_at' => now()->getTimestamp(),
            ]]);
        $secureUrl = 'https://'.parse_url((string) config('app.url'), PHP_URL_HOST).$this->url();
        // Fora de "testing" o Laravel volta a exigir o token CSRF; aqui o alvo é só a guarda do 2FA real.
        $this->withoutMiddleware(PreventRequestForgery::class);
        $this->get($secureUrl)->assertOk();
        $this->post($secureUrl, $this->meeting() + ['motivo' => $reason])->assertForbidden();
        $this->post($secureUrl.'/situacao', $this->transition('complete', $reason))->assertForbidden();
        $this->app->instance('env', 'testing');
        config(['app.env' => 'testing', 'auth.development_admin.enabled' => false]);
        $this->withServerVariables(['HTTPS' => 'off', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_CF_CONNECTING_IP' => '127.0.0.1']);

        $this->assertSame('in_progress', $this->tenant(fn () => ClassCouncil::query()->sole()->status));
        $this->travel(2)->minutes();
        $this->verify($user);
        $this->post($this->url(), $this->basePayload() + [
            'motivo' => $reason, 'students' => [$this->ids['enrollment'] => ['opinion' => 'Parecer reservado fictício']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete', $reason))->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($reason, $user, $before): void {
            $this->assertSame($before, $this->academicSnapshot());
            $this->assertSame('completed', ClassCouncil::query()->sole()->status);
            foreach (['pedagogical.council.student.updated', 'pedagogical.council.completed'] as $action) {
                $log = AuditLog::query()->where('action', $action)->sole();
                $this->assertSame($reason, $log->after['change_reason']);
                $this->assertSame($user->id, $log->user_id);
                $this->assertStringNotContainsString('Parecer reservado fictício', json_encode($log->after));
            }
            $this->assertNotNull(AcademicPeriod::query()->findOrFail($this->ids['period'])->closed_at);
            $this->assertNull(ClassYearClosure::query()->findOrFail($this->ids['class'])->closed_at);
        });
    }

    public function test_turma_fechada_mesmo_reaberta_antes_exige_motivo_e_preserva_fontes_academicas(): void
    {
        $this->login('school_director');
        $this->post($this->url(), $this->meeting())->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertRedirect()->assertSessionHasNoErrors();
        $before = $this->tenant(function (): array {
            ClassYearClosure::query()->findOrFail($this->ids['class'])->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício da turma.',
                'reopened_at' => now()->subDay(), 'reopened_by' => $this->auditFixtureUser->id, 'reopen_reason' => 'Reabertura fictícia anterior.',
            ])->save();

            return $this->academicSnapshot();
        });
        $this->login('teacher', self::TEACHER);
        $this->post($this->url(), $this->basePayload())->assertForbidden();
        $this->login('school_director');
        $reason = 'Revisão administrativa fictícia';
        $this->post($this->url().'/situacao', $this->transition('reopen'))->assertSessionHasErrors('motivo');
        $this->post($this->url().'/situacao', $this->transition('reopen', $reason))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url(), $this->basePayload() + ['class_actions' => 'Encaminhamento fictício'])->assertSessionHasErrors('motivo');
        $this->post($this->url(), $this->basePayload() + ['motivo' => $reason, 'class_actions' => 'Encaminhamento fictício'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete', $reason))->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($before, $reason): void {
            $this->assertSame($before, $this->academicSnapshot());
            $this->assertSame('completed', ClassCouncil::query()->sole()->status);
            foreach (['pedagogical.council.updated', 'pedagogical.council.reopened'] as $action) {
                $this->assertSame($reason, AuditLog::query()->where('action', $action)->sole()->after['change_reason']);
            }
        });
    }

    public function test_ano_planejado_ou_concluido_nao_permite_gravacao_nem_transicao(): void
    {
        $this->login('school_director');
        $this->post($this->url(), $this->meeting())->assertRedirect()->assertSessionHasNoErrors();
        foreach (['planned', 'completed'] as $status) {
            $this->tenant(fn () => SchoolYear::query()->findOrFail($this->ids['year'])->update(['status' => $status]));
            $this->get($this->url())->assertOk()->assertSee('Consulta somente leitura')->assertDontSee('Salvar conselho')->assertDontSee('Concluir conselho');
            $this->post($this->url(), $this->meeting())->assertSessionHasErrors('periodo');
            $this->post($this->url().'/situacao', $this->transition('complete'))->assertSessionHasErrors('periodo');
        }
        $this->assertSame('in_progress', $this->tenant(fn () => ClassCouncil::query()->sole()->status));
    }

    public function test_coordenacao_corrige_reabre_e_conclui_apos_fechamento_com_motivo_e_segundo_fator_recente(): void
    {
        $user = $this->login('school_coordinator');
        $this->get($this->url())->assertOk()->assertSee('Salvar conselho')->assertSee('Observação opcional');
        $this->post($this->url(), $this->meeting())->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertRedirect()->assertSessionHasNoErrors();
        $this->closePeriod();
        $before = $this->tenant(function (): array {
            ClassYearClosure::query()->findOrFail($this->ids['class'])->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício da turma.',
            ])->save();

            return $this->academicSnapshot();
        });
        $reason = 'Correção administrativa da coordenação';
        $this->get($this->url())->assertOk()->assertSee('Somente a direção e a coordenação podem alterar o conselho.')
            ->assertSee('Reabrir conselho')->assertDontSee('Salvar conselho');
        $this->post($this->url().'/situacao', $this->transition('reopen'))->assertSessionHasErrors('motivo');
        $this->withSession(['astuti.two_factor' => [
            'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret), 'verified_at' => now()->getTimestamp() - 901,
        ]])->post($this->url().'/situacao', $this->transition('reopen', $reason))->assertForbidden();
        $this->assertSame('completed', $this->tenant(fn () => ClassCouncil::query()->sole()->status));

        $this->travel(2)->minutes();
        $this->verify($user);
        $this->post($this->url().'/situacao', $this->transition('reopen', $reason))->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->url())->assertOk()->assertSee('Motivo da alteração após o fechamento')
            ->assertSee('Motivo da conclusão após o fechamento')->assertSee('Salvar conselho');
        $payload = $this->basePayload() + [
            'students' => [$this->ids['enrollment'] => [
                'opinion' => 'Parecer fictício da coordenação', 'referral' => 'recovery', 'observation' => 'Observação fictícia da coordenação',
            ]],
        ];
        $this->post($this->url(), $payload)->assertSessionHasErrors('motivo');
        $this->post($this->url(), $payload + ['motivo' => 'curto'])->assertSessionHasErrors('motivo');
        $this->withSession(['astuti.two_factor' => [
            'user_id' => $user->id, 'secret_fingerprint' => hash('sha256', $user->two_factor_secret), 'verified_at' => now()->getTimestamp() - 901,
        ]])->post($this->url(), $payload + ['motivo' => $reason])->assertForbidden();
        $this->post($this->url().'/situacao', $this->transition('complete', $reason))->assertForbidden();
        $this->assertSame(0, $this->tenant(fn (): int => ClassCouncilStudent::query()->count()));

        $this->travel(2)->minutes();
        $this->verify($user);
        $this->post($this->url(), $payload + ['motivo' => $reason])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url().'/situacao', $this->transition('complete'))->assertSessionHasErrors('motivo');
        $this->post($this->url().'/situacao', $this->transition('complete', $reason))->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($before, $reason, $user): void {
            $this->assertSame($before, $this->academicSnapshot());
            $this->assertSame('completed', ClassCouncil::query()->sole()->status);
            $this->assertSame('Observação fictícia da coordenação', ClassCouncilStudent::query()->sole()->observation);
            foreach (['pedagogical.council.reopened', 'pedagogical.council.student.updated'] as $action) {
                $log = AuditLog::query()->where('action', $action)->sole();
                $this->assertSame($user->id, $log->user_id);
                $this->assertSame($reason, $log->after['change_reason']);
                $this->assertStringNotContainsString('Observação fictícia da coordenação', json_encode($log->after));
            }
            $log = AuditLog::query()->where('action', 'pedagogical.council.completed')->get()
                ->first(fn (AuditLog $entry): bool => ($entry->after['change_reason'] ?? null) === $reason);
            $this->assertNotNull($log);
            $this->assertSame($user->id, $log->user_id);
        });
    }

    public function test_coordenacao_sem_escopo_ou_de_outra_escola_nao_consulta_nem_grava_conselho(): void
    {
        foreach ([[self::ESCOLA_A2], []] as $schools) {
            $this->login('school_coordinator', schools: $schools);
            $this->get($this->url())->assertForbidden()->assertDontSee('Estudante Fictício Conselho');
            $this->post($this->url(), $this->meeting())->assertForbidden();
            $this->post($this->url().'/situacao', $this->transition('complete'))->assertForbidden();
        }
        $this->assertSame(0, $this->tenant(fn (): int => ClassCouncil::query()->count()));
    }

    private function academicSnapshot(): array
    {
        return [
            GradeEntry::query()->sole()->getRawOriginal(), AttendanceSession::query()->sole()->getRawOriginal(),
            AttendanceMark::query()->sole()->getRawOriginal(), AcademicPeriod::query()->findOrFail($this->ids['period'])->getRawOriginal(),
            ClassYearClosure::query()->findOrFail($this->ids['class'])->getRawOriginal(),
        ];
    }

    private function closePeriod(): void
    {
        $this->tenant(fn () => AcademicPeriod::query()->findOrFail($this->ids['period'])->forceFill([
            'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do período.',
        ])->save());
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, ?string $email = null, ?array $schools = null): User
    {
        $user = $this->criarUsuario($email ?? Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools ?? ($role === 'municipal_manager' ? [] : [self::ESCOLA_A1]));
        $user->forceFill(['two_factor_secret' => app(Totp::class)->generateSecret(), 'two_factor_confirmed_at' => now()])->save();
        $this->verify($user);

        return $user;
    }

    private function verify(User $user): void
    {
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at($user->two_factor_secret, now()->getTimestamp()),
        ])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('astuti.two_factor', [
                'user_id' => $user->id,
                'secret_fingerprint' => hash('sha256', $user->two_factor_secret),
                'verified_at' => now()->getTimestamp(),
            ]);
    }

    private function url(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->ids['class'].'/conselho-de-classe';
    }

    private function basePayload(): array
    {
        return ['school_year_id' => $this->ids['year'], 'periodo' => $this->ids['period']];
    }

    private function meeting(): array
    {
        return $this->basePayload() + ['meeting_date' => '2027-04-15', 'participants' => 'Direção e coordenação fictícias'];
    }

    private function transition(string $action, ?string $reason = null): array
    {
        return $this->basePayload() + ['acao' => $action] + ($reason === null ? [] : ['motivo' => $reason]);
    }

    private function dumpPage(string $name, TestResponse $response): void
    {
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        if ($dump !== null) {
            $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
            file_put_contents(rtrim($dump, '/').'/'.$name.'.html', preg_replace('/\\.(css|js)\\?v=\\d+/', '.$1', $html));
        }
    }
}
