<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassCouncil;
use App\Models\Tenant\ClassCouncilStudent;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentHealthAlert;
use App\Models\Tenant\StudentSpecialEducation;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TwoMunicipalityTestCase;

class CouncilMinutesTest extends TwoMunicipalityTestCase
{
    private const TEACHER = 'docente-ata@example.invalid';

    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 10:00:00'));
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            $otherYear = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-18', 'status' => 'planned',
            ]);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->where('number', 1)->sole();
            $second = AcademicPeriod::query()->where('school_year_id', $year->id)->where('number', 2)->sole();
            $otherPeriod = AcademicPeriod::query()->where('school_year_id', $otherYear->id)->where('number', 1)->sole();
            $class = $this->makeClass($year->id, self::ESCOLA_A1, 'Turma Fictícia Ata');
            $otherClass = $this->makeClass($year->id, self::ESCOLA_A1, 'Turma Fictícia Vizinha');
            $otherSchool = $this->makeClass($year->id, self::ESCOLA_A2, 'Turma Outra Escola');
            $entry = $this->enrollment($class, 'Aluno Fictício da Ata');
            $otherEntry = $this->enrollment($otherClass, 'Aluno Fictício de Outra Turma');
            $this->enrollment($class, 'Aluno Fora do Período', $second->starts_on->toDateString());
            $entry->student()->firstOrFail()->update(['race_color' => 'parda']);
            StudentSpecialEducation::query()->create(['student_id' => $entry->student_id, 'conditions' => ['cegueira']]);
            StudentHealthAlert::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $entry->student_id, 'kind' => 'allergy', 'severity' => 'critical',
                'alert_text' => 'ALERTA PRIVADO FICTÍCIO', 'care_instructions' => 'CUIDADO PRIVADO FICTÍCIO', 'created_by' => $this->auditFixtureUser->id,
            ]);
            $teacher = StaffMember::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'role' => 'teacher',
                'status' => 'active', 'full_name' => 'Docente Fictício', 'institutional_email' => self::TEACHER,
            ]);
            ClassTeacherAssignment::query()->create([
                'id' => Str::uuid()->toString(), 'staff_member_id' => $teacher->id, 'school_class_id' => $class->id,
                'starts_on' => '2027-02-01', 'is_main' => true,
            ]);
            $council = ClassCouncil::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'academic_period_id' => $period->id,
                'status' => 'completed', 'meeting_date' => '2027-04-15', 'participants' => 'Direção e docentes fictícios',
                'class_actions' => 'Planejamento coletivo fictício', 'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
            ]);
            ClassCouncilStudent::query()->create([
                'id' => Str::uuid()->toString(), 'class_council_id' => $council->id, 'student_enrollment_id' => $entry->id,
                'opinion' => 'Parecer pedagógico fictício', 'referral' => 'recovery', 'observation' => 'Observação reservada fictícia',
                'updated_by' => $this->auditFixtureUser->id,
            ]);
            $otherCouncil = ClassCouncil::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $otherClass->id, 'academic_period_id' => $period->id,
                'status' => 'in_progress', 'class_actions' => 'Encaminhamento de outra turma',
            ]);
            ClassCouncilStudent::query()->create([
                'id' => Str::uuid()->toString(), 'class_council_id' => $otherCouncil->id, 'student_enrollment_id' => $otherEntry->id,
                'opinion' => 'Parecer de outra turma', 'updated_by' => $this->auditFixtureUser->id,
            ]);

            return [
                'year' => $year->id, 'period' => $period->id, 'second' => $second->id, 'other_period' => $otherPeriod->id,
                'class' => $class->id, 'other_class' => $otherClass->id, 'other_school' => $otherSchool->id, 'council' => $council->id,
            ];
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_ata_direcao_exibe_somente_dados_do_conselho_e_audita_sem_emitir_documento(): void
    {
        $user = $this->login('school_director');
        $before = $this->tenant(fn (): array => $this->snapshot());
        $page = $this->get($this->councilUrl().'?periodo='.$this->ids['period'])->assertOk()
            ->assertSee('Imprimir ata')->assertSee($this->minutesUrl());
        $this->dumpPage('conselho_com_ata', $page);
        $page = $this->get($this->minutesUrl())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Ata do conselho de classe')->assertSee('Unidade A')->assertSee('Turma Fictícia Ata')
            ->assertSee('Ano letivo')->assertSee('2027')->assertSee('1º bimestre')->assertSee('Concluído')
            ->assertSee('15/04/2027')->assertSee('Direção e docentes fictícios')->assertSee('Planejamento coletivo fictício')
            ->assertSee('Aluno Fictício da Ata')->assertSee('Parecer pedagógico fictício')->assertSee('Recuperação paralela')
            ->assertSee('Observação reservada fictícia')->assertSee('Não constitui emissão oficial de documento');
        $this->assertPrivateFieldsAbsent($page);
        $this->dumpPage('ata_conselho_direcao', $page);
        $this->tenant(function () use ($before, $user): void {
            $this->assertSame($before, $this->snapshot());
            $log = AuditLog::query()->where('action', 'pedagogical.council.minutes.viewed')->sole();
            $this->assertSame($user->id, $log->user_id);
            $this->assertSame(ClassCouncil::class, $log->auditable_type);
            $this->assertSame($this->ids['council'], $log->auditable_id);
            $this->assertEquals([
                'school_id' => self::ESCOLA_A1, 'school_class_id' => $this->ids['class'], 'school_year_id' => $this->ids['year'],
                'academic_period_id' => $this->ids['period'], 'status' => 'completed',
            ], $log->after);
        });
    }

    public function test_permissoes_do_conselho_e_escopos_da_ata(): void
    {
        $this->login('teacher', self::TEACHER);
        $page = $this->get($this->minutesUrl())->assertOk()->assertSee('Parecer pedagógico fictício')
            ->assertSee('Recuperação paralela')->assertDontSee('Observação reservada fictícia');
        $this->assertPrivateFieldsAbsent($page);
        $this->dumpPage('ata_conselho_professor', $page);
        $this->get($this->minutesUrl($this->ids['other_class']))->assertForbidden();
        $this->get($this->minutesUrl($this->ids['other_school'], self::ESCOLA_A2))->assertForbidden();
        foreach (['teacher', 'school_secretary', 'municipal_manager'] as $role) {
            $this->login($role);
            $this->get($this->minutesUrl())->assertForbidden()->assertDontSee('Parecer pedagógico fictício');
        }

        $this->login('school_director');
        $this->get($this->minutesUrl($this->ids['other_school'], self::ESCOLA_A2))->assertForbidden();
        $this->get($this->minutesUrl($this->ids['class'], self::ESCOLA_A2))->assertNotFound();
        $this->get($this->minutesUrl(period: $this->ids['other_period']))->assertNotFound();
        $this->get($this->minutesUrl(period: Str::uuid()->toString()))->assertNotFound();
        $this->assertSame(1, $this->tenant(fn (): int => AuditLog::query()->where('action', 'pedagogical.council.minutes.viewed')->count()));
    }

    public function test_coordenacao_com_escopo_acessa_ata_com_mesma_visibilidade_e_auditoria_da_direcao(): void
    {
        $user = $this->login('school_coordinator');
        $before = $this->tenant(fn (): array => $this->snapshot());
        $this->get($this->councilUrl().'?periodo='.$this->ids['period'])->assertOk()
            ->assertSee('Imprimir ata')->assertSee($this->minutesUrl());
        $page = $this->get($this->minutesUrl())->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Ata do conselho de classe')->assertSee('Parecer pedagógico fictício')
            ->assertSee('Recuperação paralela')->assertSee('Observação reservada fictícia');
        $this->assertPrivateFieldsAbsent($page);
        $this->get($this->minutesUrl($this->ids['other_school'], self::ESCOLA_A2))->assertForbidden();
        $this->get($this->minutesUrl(period: $this->ids['other_period']))->assertNotFound();

        foreach ([[self::ESCOLA_A2], []] as $schools) {
            $this->login('school_coordinator', schools: $schools);
            $this->get($this->minutesUrl())->assertForbidden()->assertDontSee('Parecer pedagógico fictício');
        }

        $this->tenant(function () use ($before, $user): void {
            $this->assertSame($before, $this->snapshot());
            $log = AuditLog::query()->where('action', 'pedagogical.council.minutes.viewed')->sole();
            $this->assertSame($user->id, $log->user_id);
            $this->assertSame($this->ids['council'], $log->auditable_id);
            $this->assertSame(self::ESCOLA_A1, $log->after['school_id']);
        });
    }

    public function test_ata_sem_conselho_e_periodo_diferente_nao_criam_registro(): void
    {
        $this->login('school_director');
        $before = $this->tenant(fn (): array => $this->snapshot());
        $this->get($this->minutesUrl(period: $this->ids['second']))->assertOk()
            ->assertSee('Não iniciado')->assertSee('2º bimestre')->assertSee('Aluno Fora do Período')
            ->assertDontSee('Parecer pedagógico fictício')->assertDontSee('Observação reservada fictícia');
        $this->tenant(function () use ($before): void {
            $this->assertSame($before, $this->snapshot());
            $log = AuditLog::query()->where('action', 'pedagogical.council.minutes.viewed')->sole();
            $this->assertNull($log->auditable_id);
            $this->assertSame($this->ids['second'], $log->after['academic_period_id']);
            $this->assertSame('not_started', $log->after['status']);
        });
    }

    public function test_ata_longa_para_conferencia_de_impressao(): void
    {
        $this->tenant(function (): void {
            $class = SchoolClass::query()->findOrFail($this->ids['class']);
            foreach (range(1, 24) as $i) {
                $entry = $this->enrollment($class, 'Aluno Fictício Longo '.str_pad((string) $i, 2, '0', STR_PAD_LEFT));
                ClassCouncilStudent::query()->create([
                    'id' => Str::uuid()->toString(), 'class_council_id' => $this->ids['council'], 'student_enrollment_id' => $entry->id,
                    'opinion' => str_repeat('Parecer fictício de aprendizagem. ', 12), 'referral' => 'support',
                    'observation' => str_repeat('Observação pedagógica fictícia. ', 12), 'updated_by' => $this->auditFixtureUser->id,
                ]);
            }
        });
        $this->login('school_director');
        $page = $this->get($this->minutesUrl())->assertOk()->assertSee('Aluno Fictício Longo 01')->assertSee('Aluno Fictício Longo 24');
        $this->dumpPage('ata_conselho_longa', $page);
    }

    private function assertPrivateFieldsAbsent(TestResponse $page): void
    {
        foreach (['ALERTA PRIVADO FICTÍCIO', 'CUIDADO PRIVADO FICTÍCIO', 'Cegueira', 'cegueira', 'Parda', 'race_color',
            'Aluno Fictício de Outra Turma', 'Parecer de outra turma', 'Encaminhamento de outra turma', 'Aluno Fora do Período'] as $value) {
            $page->assertDontSee($value);
        }
    }

    private function makeClass(string $year, string $school, string $name): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => Str::uuid()->toString(), 'school_id' => $school, 'school_year_id' => $year,
            'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function enrollment(SchoolClass $class, string $name, string $start = '2027-02-01'): StudentEnrollment
    {
        $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => $name, 'birth_date' => '2019-03-01']);

        return StudentEnrollment::query()->create([
            'id' => Str::uuid()->toString(), 'student_id' => $student->id, 'school_id' => $class->school_id,
            'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id, 'status' => 'active', 'started_at' => $start,
        ]);
    }

    private function snapshot(): array
    {
        return [
            ClassCouncil::query()->orderBy('id')->get()->toJson(),
            ClassCouncilStudent::query()->orderBy('id')->get()->toJson(),
            IssuedDocument::query()->count(),
        ];
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, ?string $email = null, ?array $schools = null): User
    {
        $user = $this->criarUsuario($email ?? Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools ?? ($role === 'municipal_manager' ? [] : [self::ESCOLA_A1]));
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('astuti.two_factor.user_id', $user->id);

        return $user;
    }

    private function councilUrl(?string $class = null, string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/turmas/'.($class ?? $this->ids['class']).'/conselho-de-classe';
    }

    private function minutesUrl(?string $class = null, string $school = self::ESCOLA_A1, ?string $period = null): string
    {
        return $this->councilUrl($class, $school).'/ata/'.($period ?? $this->ids['period']);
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
