<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\AssessmentPolicy;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

final class AchadosHomologacaoTest extends TwoMunicipalityTestCase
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
            'formula' => 'weighted', 'weights' => ['1', '3', '1', '1'], 'rounding' => 'half', 'instruments' => '0',
        ])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function verifyInline(): void
    {
        $this->postJson(route('two-factor.verify'), ['retomada' => 1, 'code' => app(Totp::class)->at(self::SECRET, now()->timestamp)])
            ->assertOk()->assertJsonStructure(['csrf']);
    }

    public function test_politica_preserva_formulario_e_reenvio_com_codigo(): void
    {
        $this->login('municipal_manager', []);
        $url = '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/politica-avaliacao';
        $data = [
            'stage_group' => 'early', 'version' => '0', 'form' => 'numeric',
            'maximum' => '10', 'decimals' => '2', 'minimum' => '7.25', 'attendance_minimum' => '75',
            'formula' => 'weighted', 'weights' => ['1', '3', '1', '1'], 'rounding' => 'half', 'instruments' => '0',
        ];
        $this->travel(16)->minutes();
        $this->post($url, $data)->assertStatus(303)->assertRedirect($url.'?grupo=early')
            ->assertSessionHasInput('minimum', '7.25');
        $this->tenant(fn () => $this->assertSame(0, AssessmentPolicy::query()->count()));
        $this->get($url.'?grupo=early')->assertOk()->assertSee('Confirme o código do aplicativo para salvar')
            ->assertSee('data-retomada-replay', false)->assertSee('value="7.25"', false);
        $this->verifyInline();
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertSame(1, AssessmentPolicy::query()->count()));
        $this->travel(16)->minutes();
        $this->post($url, [...$data, 'password' => 'senha-ficticia-nao-preservar', 'code' => '123456',
            'token' => 'token-ficticio', 'weights' => ['1', '3', '1', '1', 'nested' => ['password' => 'segredo-aninhado']]])
            ->assertStatus(303)->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.code')
            ->assertSessionMissing('_old_input.token')->assertSessionMissing('_old_input.weights.nested.password');
        $this->get($url.'?grupo=early')->assertOk()->assertDontSee('senha-ficticia-nao-preservar')
            ->assertDontSee('token-ficticio')->assertDontSee('segredo-aninhado')->assertDontSee('data-retomada-replay', false);
    }

    public function test_pareceres_preservam_versao_e_progresso_agregado_sem_nome_de_aluno(): void
    {
        $this->enablePolicy();
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $url = $this->url();
        $period = $this->periodId();
        $data = ['periodo' => $period, 'matricula' => $this->enrollmentId, 'action' => 'author', 'policy_version' => '1',
            'revision' => '0', 'opinion' => 'Desenvolvimento pedagógico fictício.'];
        $this->travel(16)->minutes();
        $this->post($url, $data)->assertStatus(303)->assertRedirect($url.'?periodo='.$period)->assertSessionHasInput('opinion', $data['opinion']);
        $this->get($url.'?periodo='.$period)->assertOk()->assertSee('Confirme o código do aplicativo para salvar')
            ->assertSee($data['opinion'])->assertSee('data-retomada-replay', false);
        $this->verifyInline();
        $this->post($url, $data)->assertStatus(303)->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertSame(1, DescriptiveAssessment::query()->count()));
        $this->login('school_director');
        $select = route('school.opinions.index', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]);
        $this->get($select)->assertOk()->assertSee('Ano letivo 2027')->assertSee('1 de 2 com parecer')
            ->assertSee('Sem parecer nesta etapa')->assertDontSee('Alice Estudante Fictícia');
        $this->get($url.'?periodo='.$period)->assertOk()->assertSee('Consulta: o registro do parecer é feito pelo professor da turma');
    }

    public function test_notas_correcao_preserva_periodo_componente_e_valores(): void
    {
        $this->login('municipal_manager', []);
        $period = $this->periodId();
        $component = $this->tenant(fn (): string => CurricularComponent::query()->where('code', 'matematica')->sole()->id);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period.'/fechar', ['reason' => 'Fechamento fictício'])->assertRedirect();
        $this->login('school_director');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId.'/notas';
        $data = ['periodo' => $period, 'componente' => $component, 'grades' => [$this->enrollmentId => ['grade' => '8,5', 'absences' => '2']],
            'reason' => 'Ajuste fictício da avaliação'];
        $this->travel(16)->minutes();
        $this->post($url.'/corrigir', $data)->assertStatus(303)->assertRedirect($url.'?periodo='.$period.'&componente='.$component)
            ->assertSessionHasInput('grades.'.$this->enrollmentId.'.grade', '8,5');
        $this->get($url.'?periodo='.$period.'&componente='.$component)->assertOk()
            ->assertSee('Confirme o código do aplicativo para salvar')->assertSee('data-retomada-replay', false);
        $this->verifyInline();
        $this->post($url.'/corrigir', $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertSame(8.5, (float) GradeEntry::query()->sole()->grade));
    }

    public function test_atalhos_ano_vigente_e_escolha_quando_ha_dois_anos(): void
    {
        $this->login('municipal_manager', []);
        $this->get('/m/municipio-a/escolas')->assertOk()->assertSee('Política de avaliação')->assertSee('Matriz curricular')->assertSee('Períodos avaliativos');
        $url = '/m/municipio-a/avaliacoes/politica-avaliacao';
        $this->get($url)->assertRedirect('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/politica-avaliacao');
        $this->tenant(fn () => SchoolYear::query()->create(['id' => Str::uuid()->toString(), 'year' => 2028,
            'start_date' => '2028-02-01', 'end_date' => '2028-12-18', 'status' => 'active']));
        $this->get($url)->assertOk()->assertSee('Escolha o ano letivo')->assertSee('2028')->assertSee('2027');
    }
}
