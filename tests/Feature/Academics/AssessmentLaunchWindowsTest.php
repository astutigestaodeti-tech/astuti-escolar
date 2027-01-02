<?php

namespace Tests\Feature\Academics;

use App\Academics\AssessmentLaunchWindows;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class AssessmentLaunchWindowsTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $yearId;

    private string $classId;

    private string $otherClassId;

    private string $infantClassId;

    private string $studentId;

    private string $enrollmentId;

    private string $secondEnrollmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 09:00:00'));

        [$this->yearId, $this->classId, $this->otherClassId, $this->infantClassId,
            $this->studentId, $this->enrollmentId, $this->secondEnrollmentId] = $this->tenant(function (): array {
                $year = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2027,
                    'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
                ]);
                $fundamental = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                    'name' => '3º Ano A', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                $other = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                    'name' => '4º Ano A', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Tarde', 'status' => 'active',
                ]);
                $infant = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A2, 'school_year_id' => $year->id,
                    'name' => 'Maternal I', 'stage' => 'Educação Infantil', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);

                $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Alice Estudante Fictícia']);
                $second = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Bruno Estudante Fictício']);
                $enrollment = StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                    'school_class_id' => $fundamental->id, 'status' => 'active',
                ]);
                $secondEnrollment = StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $second->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                    'school_class_id' => $fundamental->id, 'status' => 'active',
                ]);

                $staff = StaffMember::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                    'full_name' => 'Professora de Teste Fictícia', 'role' => 'teacher',
                    'institutional_email' => 'professora@escola.invalid', 'status' => 'active',
                ]);
                ClassTeacherAssignment::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $fundamental->id,
                    'staff_member_id' => $staff->id, 'subject' => 'Matemática',
                    'is_main' => true, 'starts_on' => '2027-02-01',
                ]);

                return [
                    $year->id, $fundamental->id, $other->id, $infant->id,
                    $student->id, $enrollment->id, $secondEnrollment->id,
                ];
            });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1], ?string $email = null): User
    {
        $user = $this->criarUsuario($email ?? (string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();

        return $user;
    }

    private function url(?string $class = null, string $school = self::ESCOLA_A1): string
    {
        return route('school.classes.opinions.index', ['municipio' => 'municipio-a', 'escola' => $school, 'turma' => $class ?? $this->classId]);
    }

    private function periodId(): string
    {
        return $this->tenant(fn (): string => AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->sole()->id);
    }

    private function enablePolicy(): void
    {
        $this->tenant(fn () => SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]));
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/politica-avaliacao', [
            'stage_group' => 'early', 'version' => '0', 'form' => 'numeric_opinion',
            'maximum' => '10', 'decimals' => '2', 'minimum' => '6', 'attendance_minimum' => '75',
            'formula' => 'weighted', 'weights' => ['1', '3', '1', '1'], 'rounding' => 'half', 'instruments' => '1', 'parallel_recovery' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function configUrl(): string
    {
        return '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/janelas';
    }

    private function payload(array $overrides = []): array
    {
        return [...['periodo' => $this->periodId(), 'opens_on' => '2027-02-01', 'closes_on' => '2027-04-18',
            'revision' => 0, 'reason' => 'Alteração administrativa fictícia'], ...$overrides];
    }

    private function publish(array $overrides = []): void
    {
        $this->post($this->configUrl(), $this->payload($overrides))->assertStatus(303)->assertSessionHasNoErrors();
    }

    public function test_precedencia_datas_fuso_historico_auditoria_e_permissoes(): void
    {
        $this->login('municipal_manager', []);
        $this->get($this->configUrl())->assertOk()->assertSee('Quadro da rede');
        $this->publish(['closes_on' => '2027-04-14']);
        $this->publish(['etapa' => 'early', 'closes_on' => '2027-04-15']);
        $this->publish(['escola' => self::ESCOLA_A1, 'closes_on' => '2027-04-16']);
        $this->publish(['escola' => self::ESCOLA_A1, 'etapa' => 'early', 'closes_on' => '2027-04-17']);
        $periodId = $this->periodId();
        $this->tenant(function () use ($periodId): void {
            $period = AcademicPeriod::query()->findOrFail($periodId);
            $service = app(AssessmentLaunchWindows::class);
            $this->assertStringContainsString('17/04', $service->resolve($period, self::ESCOLA_A1, 'early')['label']);
            $this->assertStringContainsString('16/04', $service->resolve($period, self::ESCOLA_A1, 'late')['label']);
            $this->assertStringContainsString('15/04', $service->resolve($period, self::ESCOLA_A2, 'early')['label']);
            $this->assertTrue($service->resolve($period, self::ESCOLA_A2, 'late')['closed']);
            $this->assertTrue($service->resolve($period, self::ESCOLA_A1, 'early')['warning']);
            $this->travelTo(Carbon::parse('2027-04-18 02:59:59', 'UTC'));
            $this->assertFalse($service->resolve($period, self::ESCOLA_A1, 'early')['closed']);
            $this->travelTo(Carbon::parse('2027-04-18 03:00:00', 'UTC'));
            $this->assertTrue($service->resolve($period, self::ESCOLA_A1, 'early')['closed']);
            $this->travelTo(Carbon::parse('2027-04-15 09:00:31'));
        });
        $manager = User::query()->findOrFail(auth()->id());
        $this->actingAs($manager)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->publish(['escola' => self::ESCOLA_A1, 'etapa' => 'early', 'revision' => 1]);
        $this->postJson($this->configUrl(), $this->payload(['escola' => self::ESCOLA_A1, 'etapa' => 'early', 'revision' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->postJson($this->configUrl(), $this->payload(['opens_on' => '2027-01-31', 'revision' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('opens_on');
        $this->tenant(function (): void {
            $this->assertSame(5, DB::connection('tenant')->table(AssessmentLaunchWindows::TABLE)->count());
            $event = AuditLog::query()->where('action', 'academic.launch_window.versioned')->whereRaw("after->>'revision' = '2'")->sole();
            $this->assertSame(2, $event->after['revision']);
            $this->assertArrayNotHasKey('reason', $event->after);
            $this->assertSame('2027-04-18', $event->after['closes_on']);
        });
        $this->login('school_director');
        $this->get($this->configUrl())->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/avaliacoes/anos/'.$this->yearId.'/janelas')->assertOk()->assertDontSee('Registrar nova versão da janela');
        $this->postJson($this->configUrl(), $this->payload())->assertForbidden();
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->postJson($this->configUrl(), $this->payload())->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/avaliacoes/anos/'.$this->yearId.'/janelas')->assertForbidden();
        $this->postJson('/m/municipio-b/avaliacoes/anos/'.$this->yearId.'/janelas', $this->payload())->assertForbidden();
    }

    public function test_sem_janela_nao_ha_lancamento_antes_de_o_ano_comecar(): void
    {
        // Auditoria de 02/01/2027 (AU-043): sem janela configurada, o servidor
        // aceitava notas do 1º bimestre antes do início das aulas.
        $this->enablePolicy();
        [$period, $starts] = $this->tenant(function (): array {
            $first = AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->sole();

            return [$first->id, $first->starts_on->toDateString()];
        });
        $this->travelTo(Carbon::parse($starts.' 09:00:00')->subDays(30));
        $component = $this->tenant(fn (): string => CurricularComponent::query()->where('code', 'matematica')->sole()->id);
        $grade = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId.'/notas';
        $gradeData = ['periodo' => $period, 'componente' => $component, 'grades' => [$this->enrollmentId => ['grade' => '8']]];
        $this->login('school_director');
        $this->get($grade.'?periodo='.$period.'&componente='.$component)->assertOk()
            ->assertSee('Lançamento bloqueado: as aulas do ano letivo começam em '.Carbon::parse($starts)->format('d/m/Y'));
        $this->postJson($grade, $gradeData)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->postJson($grade.'/corrigir', [...$gradeData, 'reason' => 'Tentativa fictícia antes das aulas'])
            ->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame(0, $this->tenant(fn (): int => GradeEntry::query()->count()));
    }

    public function test_lancamentos_compartilham_janela_e_fechamento_manual(): void
    {
        $this->enablePolicy();
        $period = $this->periodId();
        $this->publish(['escola' => self::ESCOLA_A1, 'etapa' => 'early', 'closes_on' => '2027-04-14']);
        $grade = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId.'/notas';
        $individual = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId.'/avaliacoes/'.$this->enrollmentId;
        [$component, $policy] = $this->tenant(fn (): array => [
            CurricularComponent::query()->where('code', 'matematica')->sole()->id,
            DB::connection('tenant')->table('assessment_policies')->where('school_year_id', $this->yearId)->where('stage_group', 'early')->value('id'),
        ]);
        $gradeData = ['periodo' => $period, 'componente' => $component, 'grades' => [$this->enrollmentId => ['grade' => '8']]];
        $opinion = ['periodo' => $period, 'matricula' => $this->enrollmentId, 'action' => 'author', 'policy_version' => 1, 'revision' => 0, 'opinion' => 'Parecer pedagógico fictício.'];
        $supplemental = ['periodo' => $period, 'componente' => $component, 'matricula' => $this->enrollmentId,
            'policy_id' => $policy, 'kind' => 'instrument_definition', 'name' => 'Atividade fictícia', 'weight' => '1', 'data' => '2027-04-10'];
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($grade.'?periodo='.$period.'&componente='.$component)->assertOk()->assertSee('Lançamento encerrado em 14/04');
        $this->postJson($grade, $gradeData)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->postJson($grade.'/complementares', $supplemental)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->postJson($this->url(), $opinion)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->postJson($individual, $opinion)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->login('school_director');
        $this->postJson($grade.'/corrigir', $gradeData)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($grade.'/corrigir', [...$gradeData, 'reason' => 'Correção fictícia autorizada'])->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($grade.'/complementares', $supplemental)->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->post($grade.'/complementares', [...$supplemental, 'motivo' => 'Correção fictícia autorizada'])->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(16)->minutes();
        $this->postJson($grade.'/corrigir', [...$gradeData, 'reason' => 'Correção fictícia sem confirmação recente'])->assertForbidden();
        $this->login('municipal_manager', []);
        $this->publish(['escola' => self::ESCOLA_A1, 'etapa' => 'early', 'revision' => 1]);
        $this->travel(31)->seconds();
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->get($this->url().'?periodo='.$period)->assertOk()->assertSee('Lançamento aberto até 18/04')->assertSee('Prazo termina em até 3 dias');
        $this->post($grade, $gradeData)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url(), $opinion)->assertStatus(303)->assertSessionHasNoErrors();
        $this->getJson('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/navegacao/contadores')->assertOk()->assertJsonPath('janelas', 1);
        $this->login('municipal_manager', []);
        $this->getJson('/m/municipio-a/navegacao/contadores')->assertOk()->assertJsonPath('janelas', 1);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period.'/fechar', ['reason' => 'Fechamento manual fictício'])->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(31)->seconds();
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->postJson($grade, $gradeData)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->postJson($individual, [...$opinion, 'revision' => 1])->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->getJson('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/navegacao/contadores')->assertOk()->assertJsonMissingPath('janelas');
        $this->login('school_coordinator');
        $review = [...$opinion, 'action' => 'review', 'revision' => 1];
        $this->postJson($this->url(), $review)->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->post($this->url(), [...$review, 'reason' => 'Revisão pedagógica fictícia'])->assertStatus(303)->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertNotNull(DescriptiveAssessment::query()->sole()->reviewed_at));
    }

    public function test_trigger_protege_historico_e_serializa_insercao_em_outra_conexao(): void
    {
        $actor = $this->login('municipal_manager', []);
        $period = $this->periodId();
        $this->publish();
        $this->tenant(function () use ($actor, $period): void {
            $db = DB::connection('tenant');
            $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
            config()->set('database.connections.janelas_concorrencia', $db->getConfig());
            $other = DB::connection('janelas_concorrencia');
            $db->beginTransaction();
            try {
                $db->select('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [AssessmentLaunchWindows::LOCK]);
                $other->statement("SET lock_timeout = '150ms'");
                try {
                    $other->table(AssessmentLaunchWindows::TABLE)->insert([
                        'id' => Str::uuid()->toString(), 'school_year_id' => $this->yearId, 'academic_period_id' => $period,
                        'school_id' => self::ESCOLA_A1, 'revision' => 1, 'opens_on' => '2027-04-10', 'closes_on' => '2027-04-20',
                        'recorded_by' => $actor->id, 'reason' => 'Janela concorrente fictícia',
                    ]);
                    $this->fail('Inserção não esperou a trava própria.');
                } catch (QueryException $exception) {
                    $this->assertSame('55P03', $exception->errorInfo[0]);
                }
            } finally {
                $db->rollBack();
                DB::purge('janelas_concorrencia');
            }
            $this->assertSame(1, $db->table(AssessmentLaunchWindows::TABLE)->count());
            try {
                $db->table(AssessmentLaunchWindows::TABLE)->update(['closes_on' => '2027-05-01']);
                $this->fail('Histórico alterado.');
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->errorInfo[0]);
            }
        });
    }
}
