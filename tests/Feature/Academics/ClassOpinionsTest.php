<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\DescriptiveAssessment;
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

final class ClassOpinionsTest extends TwoMunicipalityTestCase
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

    public function test_escopo_politica_autoria_versao_progresso_filtro_e_impressao(): void
    {
        $period = $this->periodId();
        $url = $this->url();
        $individual = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId.'/avaliacoes/'.$this->enrollmentId;
        $data = ['periodo' => $period, 'matricula' => $this->enrollmentId, 'action' => 'author', 'policy_version' => '0', 'revision' => '0', 'opinion' => 'Desenvolvimento fictício.'];
        $this->login('school_secretary');
        $this->get($url)->assertForbidden();
        $this->postJson($url, $data)->assertForbidden();
        $this->login('teacher');
        $this->get($url)->assertForbidden();
        $this->postJson($url, $data)->assertForbidden();
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($this->url($this->otherClassId))->assertForbidden();
        $this->get($this->url($this->infantClassId, self::ESCOLA_A2))->assertForbidden();
        $this->get($url)->assertOk()->assertSee('A política da etapa não prevê parecer descritivo.')->assertDontSee('Registrar nova versão do parecer');
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('action');
        $this->enablePolicy();
        // Reutiliza a conta docente já atribuída, com nova confirmação.
        $teacher = User::query()->where('email', 'professora@escola.invalid')->sole();
        $this->travel(31)->seconds();
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $data['policy_version'] = '1';
        $screen = $this->get($url.'?periodo='.$period)->assertOk()->assertSee('0 de 2 com parecer')
            ->assertSeeInOrder(['Alice Estudante Fictícia', 'Bruno Estudante Fictício']);
        $screen->assertSee('Pareceres por turma');
        $this->get(route('school.opinions.index', ['municipio' => 'municipio-a', 'escola' => self::ESCOLA_A1]))
            ->assertOk()->assertSee('3º Ano A')->assertDontSee('4º Ano A');
        $this->postJson($url, [...$data, 'opinion' => 'Diagnóstico CID F84.0'])->assertUnprocessable()->assertJsonValidationErrors('opinion');
        $this->postJson($individual, [...$data, 'opinion' => 'Diagnóstico CID F84.0'])->assertUnprocessable()->assertJsonValidationErrors('opinion');
        $this->postJson($url, [...$data, 'opinion' => str_repeat('a', 4001)])->assertUnprocessable()->assertJsonValidationErrors('opinion');
        // Recusa pela tela devolve o texto digitado ao mesmo aluno, sem gravar.
        $this->followingRedirects()->post($url, [...$data, 'opinion' => 'Texto fictício com CID F84.0 a corrigir'])->assertOk()
            ->assertSee('Texto fictício com CID F84.0 a corrigir')->assertSee('0 de 2 com parecer');
        $this->post($url, $data)->assertStatus(303)->assertRedirect($url.'?periodo='.$period.'#matricula-'.$this->enrollmentId)->assertSessionHasNoErrors();
        $this->get($individual.'?periodo='.$period)->assertOk()->assertSee('Desenvolvimento fictício.')->assertSee('Versão 1');
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->post($individual, [...$data, 'revision' => '1', 'opinion' => 'Avanço pedagógico fictício.'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'?periodo='.$period)->assertOk()->assertSee('1 de 2 com parecer')->assertSee('Avanço pedagógico fictício.')->assertSee('versão 2');
        $this->get($url.'?periodo='.$period.'&sem_parecer=1')->assertOk()->assertSee('1 de 2 com parecer')->assertSee('Bruno Estudante Fictício')->assertDontSee('Alice Estudante Fictícia');
        $print = $this->get($url.'?periodo='.$period.'&imprimir=1')->assertOk()
            ->assertSee('doc-timbre', false)->assertSee('Avanço pedagógico fictício.')->assertDontSee('Desenvolvimento fictício.')->assertDontSee('Bruno Estudante Fictício');
        $this->assertSame(1, substr_count($print->getContent(), '<article class="parecer-pagina">'));
        $this->tenant(function () use ($teacher): void {
            $records = DescriptiveAssessment::query()->orderBy('revision')->get();
            $this->assertCount(2, $records);
            $this->assertSame([1, 2], $records->pluck('revision')->all());
            $this->assertSame([$teacher->id], $records->pluck('author_id')->unique()->values()->all());
            $this->assertSame([$this->enrollmentId], $records->pluck('student_enrollment_id')->unique()->values()->all());
            $events = AuditLog::query()->where('action', 'academic.descriptive.authored')->get();
            $this->assertCount(2, $events);
            foreach ($events as $event) {
                $this->assertArrayNotHasKey('opinion', $event->after);
            }
        });
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period.'/fechar', ['reason' => 'Fechamento fictício'])->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_coordinator');
        $this->get($url.'?periodo='.$period)->assertOk()->assertSee('Período fechado')->assertSee('Registrar revisão da coordenação')->assertDontSee('Registrar nova versão do parecer');
        $review = [...$data, 'action' => 'review', 'revision' => '2'];
        $this->postJson($url, $review)->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->post($url, [...$review, 'reason' => 'Revisão pedagógica fictícia.'])->assertStatus(303)->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertNotNull(DescriptiveAssessment::query()->where('revision', 2)->sole()->reviewed_at));
    }

    public function test_infantil_sem_grade_numerica_tem_parecer(): void
    {
        $entry = $this->tenant(function (): string {
            SchoolClassCensus::query()->create(['school_class_id' => $this->infantClassId, 'inep_stage_code' => 1]);
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Criança Fictícia Infantil']);
            $entry = StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $this->yearId, 'school_class_id' => $this->infantClassId, 'status' => 'active',
            ]);
            $staff = StaffMember::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A2, 'full_name' => 'Docente Fictícia Infantil',
                'role' => 'teacher', 'institutional_email' => 'infantil@example.invalid', 'status' => 'active',
            ]);
            ClassTeacherAssignment::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $this->infantClassId, 'staff_member_id' => $staff->id,
                'subject' => 'Polivalente', 'is_main' => true, 'starts_on' => '2027-02-01',
            ]);

            return $entry->id;
        });
        $this->login('teacher', [self::ESCOLA_A2], 'infantil@example.invalid');
        $url = $this->url($this->infantClassId, self::ESCOLA_A2);
        $this->get($url)->assertOk()->assertSee('0 de 1 com parecer');
        $text = str_repeat('Participação nas atividades pedagógicas. ', 90);
        $this->post($url, ['periodo' => $this->periodId(), 'matricula' => $entry, 'action' => 'author', 'policy_version' => '0',
            'revision' => '0', 'opinion' => trim($text)])->assertStatus(303)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('1 de 1 com parecer');
    }
}
