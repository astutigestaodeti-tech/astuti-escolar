<?php

namespace Tests\Feature\Academics;

use App\Academics\ClassDiary;
use App\Academics\ClassDiaryReport;
use App\Academics\CouncilRoster;
use App\Academics\ReportCard;
use App\Academics\YearEndResults;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AcademicYearParameter;
use App\Models\Tenant\AssessmentAttempt;
use App\Models\Tenant\AssessmentInstrument;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\ExternalAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\ReportCardSnapshot;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\User;
use App\Security\Totp;
use App\Services\EnrollmentMovementService;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class GradesAndReportCardTest extends TwoMunicipalityTestCase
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

    private function gradeUrl(?string $class = null, string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/turmas/'.($class ?? $this->classId).'/notas';
    }

    private function reportUrl(string $studentId, string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/alunos/'.$studentId.'/boletim';
    }

    private function periodId(int $number = 1): string
    {
        return $this->tenant(fn (): string => (string) AcademicPeriod::query()
            ->where('school_year_id', $this->yearId)->where('number', $number)->sole()->id);
    }

    private function componentId(string $code = 'matematica'): string
    {
        return $this->tenant(fn (): string => (string) CurricularComponent::query()->where('code', $code)->sole()->id);
    }

    private function payload(array $values = []): array
    {
        return [
            'periodo' => $this->periodId(),
            'componente' => $this->componentId(),
            'grades' => [
                $this->enrollmentId => ['grade' => '8,5', 'absences' => '2'],
                $this->secondEnrollmentId => ['grade' => '7.0', 'absences' => ''],
                ...$values,
            ],
        ];
    }

    private function policyUrl(): string
    {
        return '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/politica-avaliacao';
    }

    private function policyPayload(array $changes = []): array
    {
        return [
            'stage_group' => 'early', 'version' => '0', 'form' => 'numeric',
            'maximum' => '10', 'decimals' => '2', 'minimum' => '6',
            'attendance_minimum' => '75', 'formula' => 'weighted',
            'weights' => ['1', '3', '1', '1'], 'rounding' => 'half',
            'instruments' => '0', ...$changes,
        ];
    }

    public function test_tela_publicacoes_abre_sem_politica_nem_periodo_fechado(): void
    {
        $this->login('school_director');
        $url = $this->diaryUrl().'/publicacoes-boletim';
        $this->withoutExceptionHandling();
        $this->get($url)->assertOk()->assertSee('Ainda não publicado.')->assertDontSee('Publicar boletins da turma');
        $this->withExceptionHandling();
        $this->postJson($url, ['periodo' => $this->periodId(), 'version' => '0'])
            ->assertUnprocessable()->assertJsonValidationErrors('periodo');
    }

    public function test_publicacao_congela_periodo_e_correcao_preserva_versoes_e_decisao(): void
    {
        $period = $this->periodId();
        $component = $this->componentId();
        $url = $this->diaryUrl().'/publicacoes-boletim';
        $report = $this->reportUrl($this->studentId);
        $payload = ['periodo' => $period, 'version' => '0'];
        $this->tenant(fn () => SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]));
        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload([
            'form' => 'numeric_opinion', 'parallel_recovery' => '1', 'formula' => 'arithmetic', 'rounding' => 'none',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, $payload)->assertForbidden();
        $director = $this->login('school_director');
        $this->post($this->gradeUrl(), $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->gradeUrl(), [...$this->payload(), 'periodo' => $this->periodId(2)])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($report)->assertOk()->assertSee('Prévia (não publicada)');
        $this->postJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period.'/fechar', ['reason' => 'Fechamento fictício'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_secretary');
        $this->postJson($url, $payload)->assertForbidden();
        $this->login('school_coordinator');
        $this->postJson($url, $payload)->assertForbidden();
        $this->login('teacher');
        $this->get($report)->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();
        $this->travel(16)->minutes();
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->travel(16)->minutes();
        $this->postJson($url, $payload)->assertForbidden();
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($report)->assertOk()->assertSee('Boletim publicado · versão 1')->assertSee('Versão vigente');
        $old = $this->tenant(function () use ($director, $component): array {
            $publication = ReportCardPublication::query()->sole();
            $this->assertSame($director->id, $publication->published_by);
            $this->assertNotNull($publication->sealed_at);
            $this->assertSame(2, $publication->snapshots()->count());
            $snapshot = $publication->snapshots()->where('student_enrollment_id', $this->enrollmentId)->sole()->content;
            $this->assertCount(1, $snapshot['periods']);
            $this->assertSame(['8,50'], collect($snapshot['rows'])->firstWhere('component', CurricularComponent::query()->findOrFail($component)->name)['marks']);
            $this->assertArrayNotHasKey('cpf', $snapshot);
            $this->assertArrayNotHasKey('birth_date', $snapshot);
            $this->assertArrayNotHasKey('student_id', $snapshot);
            $this->assertArrayNotHasKey('content', AuditLog::query()->where('action', 'academic.report_card.published')->sole()->after);

            return $snapshot;
        });
        $resultUrl = $this->diaryUrl().'/resultado-final';
        $this->post($resultUrl.'/confirmar', ['all' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $before = $this->tenant(fn (): array => StudentFinalResult::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->only(['result', 'confirmed_at', 'confirmed_by']));
        $this->post($this->gradeUrl().'/corrigir', [
            ...$this->payload([$this->enrollmentId => ['grade' => '9,0', 'absences' => '2']]),
            'reason' => 'Correção fictícia da nota',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($before, $period, $component): void {
            $grade = GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)
                ->where('academic_period_id', $period)->where('curricular_component_id', $component)->sole();
            $this->assertSame('9.0', $grade->grade);
            $result = StudentFinalResult::query()->where('student_enrollment_id', $this->enrollmentId)->sole();
            $this->assertTrue($result->assessment_needs_review);
            $this->assertEquals($before, $result->only(['result', 'confirmed_at', 'confirmed_by']));
            $this->assertFalse(StudentFinalResult::query()->where('student_enrollment_id', $this->secondEnrollmentId)->sole()->assessment_needs_review);
            $class = SchoolClass::query()->findOrFail($this->classId);
            $row = app(YearEndResults::class)->forClass($class)['records']->firstWhere('enrollment.id', $this->enrollmentId);
            $this->assertTrue($row['needsReview']);
        });
        $this->get($resultUrl)->assertOk()->assertSee('A revisar: notas, recuperação ou política alteradas');
        $this->get($report)->assertOk()->assertSee('8,50')->assertDontSee('9,00');
        $this->get($report.'?periodo='.$period.'&previa=1')->assertOk()->assertSee('9,00')->assertSee('Prévia (não publicada)');
        $this->postJson($url, [...$payload, 'version' => '1'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->post($url, [...$payload, 'version' => '1', 'reason' => 'Correção fictícia publicada'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($report)->assertOk()->assertSee('Boletim publicado · versão 2')->assertSee('9,00');
        // Conferência antes de publicar e impressão em lote da turma.
        $this->get($url)->assertOk()->assertSee('Conferir os boletins antes de publicar')->assertSee('Imprimir os boletins desta versão');
        $review = $this->get($url.'/conferir?periodo='.$period)->assertOk()->assertSee('Conferir boletins antes de publicar')
            ->assertSee('Nada é gravado nesta tela')->assertSee('Total: 2 alunos')->getContent();
        $this->assertStringContainsString('2 boletins com pendência', $review);
        $this->assertStringContainsString('Sem chamada', $review);
        [$v1, $v2] = $this->tenant(fn (): array => ReportCardPublication::query()->orderBy('version')->pluck('id')->all());
        $batch = $this->get($url.'/'.$v2.'/imprimir')->assertOk()->assertSee('Boletins da turma')->assertSee('2 alunos')
            ->assertSee('(vigente)')->assertSee('9,00')->assertSee('Imprimir / salvar PDF A4')->getContent();
        $this->assertSame(2, substr_count($batch, 'class="boletim-lote-pagina"'));
        $this->get($url.'/'.$v1.'/imprimir')->assertOk()->assertSee('(substituída)')->assertSee('8,50');
        $this->assertSame(2, $this->tenant(fn (): int => AuditLog::query()->where('action', 'academic.report_card.batch_printed')->count()));
        $this->get($url.'/'.Str::uuid().'/imprimir')->assertNotFound();
        $this->login('school_secretary');
        $this->get($url.'/'.$v2.'/imprimir')->assertForbidden();
        $this->get($url.'/conferir?periodo='.$period)->assertForbidden();
        $director = $this->login('school_director');
        $this->get($report.'?periodo='.$period.'&versao=1')->assertOk()->assertSee('Versão substituída')->assertSee('8,50');
        $this->postJson($url, [...$payload, 'version' => '1', 'reason' => 'Versão antiga repetida'])->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->tenant(function () use ($old): void {
            $snapshot = ReportCardPublication::query()->where('version', 1)->sole()->snapshots()->where('student_enrollment_id', $this->enrollmentId)->sole();
            $this->assertSame($old, $snapshot->content);
            $this->assertSame(4, ReportCardSnapshot::query()->count());
        });
        $decision = $this->tenant(fn (): string => StudentFinalResult::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->result);
        $this->post($resultUrl.'/confirmar', ['enrollment' => $this->enrollmentId, 'result' => $decision, 'reason' => 'Conferência individual fictícia'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($this->tenant(fn (): bool => StudentFinalResult::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->assessment_needs_review));
        $policyId = $this->tenant(fn (): string => AssessmentPolicy::query()->where('stage_group', 'early')->sole()->id);
        $this->post($this->gradeUrl().'/complementares', [
            'periodo' => $period, 'componente' => $component, 'matricula' => $this->enrollmentId, 'policy_id' => $policyId,
            'data' => '2027-04-10', 'kind' => 'parallel', 'grade' => '10,00', 'revision' => '0', 'motivo' => 'Recuperação fictícia após conferência',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($this->tenant(fn (): bool => StudentFinalResult::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->assessment_needs_review));
        $this->get($report)->assertOk()->assertSee('Boletim publicado · versão 2')->assertSee('9,00');

        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($report.'?periodo='.$period.'&versao=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($url)->assertForbidden();
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->get($report.'?periodo='.$period.'&versao=1')->assertForbidden();
        $this->postJson($url, [...$payload, 'version' => '2', 'reason' => 'Tentativa fora do escopo'])->assertForbidden();
        $this->assertSame(2, $this->tenant(fn (): int => ReportCardPublication::query()->count()));
    }

    public function test_parecer_autoria_revisao_escopo_e_boletim_por_etapa(): void
    {
        $this->tenant(fn () => SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]));
        $period = $this->periodId();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId.'/avaliacoes/'.$this->enrollmentId;
        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload(['form' => 'numeric_opinion']))->assertRedirect()->assertSessionHasNoErrors();
        $data = ['periodo' => $period, 'policy_version' => '1', 'action' => 'author', 'revision' => '0', 'opinion' => 'Parecer pedagógico fictício.'];
        $this->login('school_secretary');
        $this->get($url)->assertOk()->assertDontSee('Registrar nova versão');
        $this->postJson($url, $data)->assertForbidden();
        $this->login('teacher');
        $this->get($url)->assertForbidden();
        $this->postJson($url, $data)->assertForbidden();
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->postJson($url, [...$data, 'opinion' => str_repeat('a', 4001)])->assertUnprocessable()->assertJsonValidationErrors('opinion');
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->reportUrl($this->studentId))->assertOk()->assertSee('Parecer pedagógico fictício.');
        $this->login('school_coordinator');
        $this->postJson($url, [...$data, 'revision' => '1'])->assertForbidden();
        $this->post($url, ['periodo' => $period, 'policy_version' => '1', 'action' => 'review', 'revision' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($teacher): void {
            $record = DescriptiveAssessment::query()->sole();
            $this->assertSame($teacher->id, $record->author_id);
            $this->assertNotNull($record->reviewed_at);
            $this->assertNotSame($teacher->id, $record->reviewed_by);
            $this->assertSame('Parecer pedagógico fictício.', $record->opinion);
            $this->assertArrayNotHasKey('opinion', AuditLog::query()->where('action', 'academic.descriptive.authored')->sole()->after);
        });
        $this->login('school_secretary');
        $this->get($this->reportUrl($this->studentId))->assertOk()->assertSee('Revisado pela coordenação');
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period.'/fechar', ['reason' => 'Fechamento fictício'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(31)->seconds();
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->postJson($url, [...$data, 'revision' => '1', 'opinion' => 'Alteração indevida'])->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame(1, $this->tenant(fn (): int => DescriptiveAssessment::query()->count()));
    }

    public function test_boletim_infantil_descritivo_sem_notas_e_sem_retencao(): void
    {
        [$student, $entry] = $this->tenant(function (): array {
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

            return [$student->id, $entry->id];
        });
        $this->login('teacher', [self::ESCOLA_A2], 'infantil@example.invalid');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$student.'/avaliacoes/'.$entry;
        $this->post($url, ['periodo' => $this->periodId(), 'action' => 'author', 'policy_version' => '0', 'revision' => '0', 'opinion' => 'Desenvolvimento fictício.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->reportUrl($student, self::ESCOLA_A2))->assertOk()->assertSee('Desenvolvimento fictício.')->assertDontSee('Média de referência');
        $this->get($this->gradeUrl($this->infantClassId, self::ESCOLA_A2))->assertNotFound();
        $this->tenant(function (): void {
            $row = app(YearEndResults::class)->forClass(SchoolClass::query()->findOrFail($this->infantClassId))['records']->sole();
            $this->assertSame('aprovado', $row['suggestion']);
            $this->assertSame([], $row['averages']);
        });
    }

    public function test_transferencias_preservam_proveniencia_sem_copiar_ou_converter_notas(): void
    {
        $period = $this->periodId();
        $component = $this->componentId();
        $this->login('school_director');
        $this->post($this->gradeUrl(), $this->payload([$this->enrollmentId => ['grade' => '8,0']]))->assertRedirect()->assertSessionHasNoErrors();
        $version = $this->tenant(fn (): string => (string) StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')->findOrFail($this->enrollmentId)->row_token);
        $this->tenant(fn () => app(EnrollmentMovementService::class)->transfer(StudentEnrollment::query()->findOrFail($this->enrollmentId), $version, self::ESCOLA_A2, '2027-04-12'));
        $destination = $this->tenant(function (): string {
            $class = SchoolClass::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A2, 'school_year_id' => $this->yearId,
                'name' => 'Destino fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
            ]);
            $entry = StudentEnrollment::query()->where('student_id', $this->studentId)->where('school_id', self::ESCOLA_A2)->sole();
            $entry->update(['school_class_id' => $class->id]);
            $this->assertSame(0, GradeEntry::query()->where('student_enrollment_id', $entry->id)->count());

            return $entry->id;
        });
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$this->studentId.'/avaliacoes/'.$destination;
        $report = $this->reportUrl($this->studentId, self::ESCOLA_A2);
        $this->get($report)->assertForbidden();
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($report)->assertOk()->assertSee('Notas recebidas em transferência')->assertSee('3º Ano A')->assertSee('8,0');
        $intake = ['periodo' => $period, 'policy_version' => '0', 'action' => 'intake', 'component' => $component,
            'source_school' => 'Escola externa fictícia', 'source_document' => 'DOC-FICTICIO-001', 'source_grade' => '16', 'source_scale' => '0 a 20'];
        $this->post($url, $intake)->assertRedirect()->assertSessionHasNoErrors();
        $external = $this->tenant(fn (): string => ExternalAssessment::query()->sole()->id);
        $decision = ['periodo' => $period, 'policy_version' => '0', 'action' => 'equivalence', 'revision' => '0', 'external_id' => $external,
            'equivalent_grade' => '7,0', 'reason' => 'Decisão pedagógica fictícia'];
        $this->postJson($url, $decision)->assertForbidden();
        $this->get($report)->assertOk()->assertSee('DOC-FICTICIO-001')->assertSee('16 (0 a 20)')->assertSee('Equivalência pendente');
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->postJson($url, [...$decision, 'equivalent_grade' => '16'])->assertUnprocessable()->assertJsonValidationErrors('equivalent_grade');
        $this->post($url, $decision)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($report)->assertOk()->assertSee('Equivalência decidida pela direção: 7,0');
        $this->tenant(function () use ($destination): void {
            $original = ExternalAssessment::query()->sole();
            $this->assertSame('16', $original->source_grade);
            $this->assertSame('0 a 20', $original->source_scale);
            $this->assertSame('7,0', $original->equivalences()->sole()->equivalent_grade);
            $this->assertSame(0, GradeEntry::query()->where('student_enrollment_id', $destination)->count());
        });
    }

    public function test_instrumentos_e_recuperacao_preservam_original_e_compartilham_gabarito(): void
    {
        $this->tenant(fn () => SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]));
        $period1 = $this->periodId();
        $component = $this->componentId();
        $url = $this->gradeUrl().'/complementares';
        $scope = ['periodo' => $period1, 'componente' => $component, 'matricula' => $this->enrollmentId];
        $this->login('school_director');
        $this->post($this->gradeUrl(), $this->payload([$this->enrollmentId => ['grade' => '5,0']]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('não habilita');
        $manager = $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload([
            'instruments' => '1', 'parallel_recovery' => '1', 'final_recovery' => '1',
            'recovery_rule' => 'highest', 'formula' => 'arithmetic', 'rounding' => 'none',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $policyId = $this->tenant(fn (): string => AssessmentPolicy::query()->where('stage_group', 'early')->sole()->id);
        $scope += ['policy_id' => $policyId, 'data' => '2027-04-10'];
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('Cadastrar instrumento');
        $this->post($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Prova fictícia', 'weight' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Trabalho fictício', 'weight' => '3'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $instruments = $this->tenant(fn (): array => AssessmentInstrument::query()->pluck('id', 'name')->all());
        $record = fn (array $fields) => $this->post($url, [...$scope, ...$fields])->assertRedirect()->assertSessionHasNoErrors();
        $gabarito = function () use ($component, $period1): array {
            return $this->tenant(function () use ($component, $period1): array {
                $class = SchoolClass::query()->findOrFail($this->classId);
                $entry = StudentEnrollment::query()->findOrFail($this->enrollmentId);
                $card = app(ReportCard::class)->build(School::query()->findOrFail(self::ESCOLA_A1), $class->schoolYear, $entry);
                $result = app(YearEndResults::class)->forClass($class)['records']->keyBy('enrollment.id');
                $council = collect(app(CouncilRoster::class)->forPeriod($class, AcademicPeriod::query()->findOrFail($period1), null))->keyBy('enrollment.id');
                $row = $card['rows']->firstWhere('component.id', $component);

                return [$row['marks'][$period1], $row['mean'], $result[$this->enrollmentId]['averages'][$component], $council[$this->enrollmentId]['periodGrades'][$component], $result[$this->secondEnrollmentId]['averages'][$component]];
            });
        };
        $this->assertSame([5.0, 5.0, 5.0, '5,00', 7.0], $gabarito());
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Prova fictícia'], 'grade' => '0,00', 'revision' => '0']);
        $this->assertSame([0.0, 0.0, 0.0, '0', 7.0], $gabarito());
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Trabalho fictício'], 'grade' => '8,00', 'revision' => '0']);
        $this->assertSame([6.0, 6.0, 6.0, '6', 7.0], $gabarito());
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Trabalho fictício'], 'grade' => '', 'revision' => '1']);
        $this->assertSame([0.0, 0.0, 0.0, '0', 7.0], $gabarito());
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Trabalho fictício'], 'grade' => '8,00', 'revision' => '2']);
        $this->assertSame([6.0, 6.0, 6.0, '6', 7.0], $gabarito());
        $record(['kind' => 'parallel', 'grade' => '4,00', 'revision' => '0']);
        $this->assertSame([6.0, 6.0, 6.0, '6', 7.0], $gabarito());
        $record(['kind' => 'parallel', 'grade' => '9,00', 'revision' => '1']);
        $this->assertSame([9.0, 9.0, 9.0, '9', 7.0], $gabarito());
        $this->postJson($url, [...$scope, 'kind' => 'parallel', 'grade' => '10,00', 'revision' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->assertSame(6, $this->tenant(fn (): int => AssessmentAttempt::query()->count()));
        $this->assertSame('5.0', $this->tenant(fn (): string => GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->grade));

        $this->travel(31)->seconds();
        $this->actingAs($manager);
        // Nova sessão de 2FA após trocar de perfil.
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($this->policyUrl(), $this->policyPayload([
            'version' => '1', 'instruments' => '1', 'parallel_recovery' => '1', 'final_recovery' => '1',
            'recovery_rule' => 'average', 'formula' => 'arithmetic', 'rounding' => 'none',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $scope['policy_id'] = $this->tenant(fn (): string => AssessmentPolicy::query()->where('stage_group', 'early')->where('version', 2)->sole()->id);
        $this->assertSame([7.5, 7.5, 7.5, '7,5', 7.0], $gabarito());
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/parametros-notas', ['secretary_can_record_grades' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_secretary');
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertDontSee('Registrar recuperação paralela');
        $this->postJson($url, [...$scope, 'kind' => 'parallel', 'grade' => '8,00', 'revision' => '2'])->assertForbidden();
        $this->login('teacher');
        $this->get($url.'?'.http_build_query($scope))->assertForbidden();
        $this->postJson($url, [...$scope, 'kind' => 'parallel', 'grade' => '8,00', 'revision' => '2'])->assertForbidden();
        $this->travel(31)->seconds();
        $this->actingAs($manager);
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $close = '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/';
        $this->post($close.$period1.'/fechar', ['reason' => 'Fechamento fictício'])->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(31)->seconds();
        $this->actingAs($teacher);
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->postJson($url, [...$scope, 'kind' => 'parallel', 'grade' => '8,00', 'revision' => '2'])->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $director = $this->login('school_director');
        $this->postJson($url, [...$scope, 'kind' => 'parallel', 'grade' => '8,00', 'revision' => '2'])->assertUnprocessable()->assertJsonValidationErrors('motivo');
        $this->travel(16)->minutes();
        $correction = [...$scope, 'kind' => 'parallel', 'grade' => '8,00', 'revision' => '2', 'motivo' => 'Correção fictícia conferida'];
        $this->postJson($url, $correction)->assertForbidden();
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($url, $correction)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([7.0, 7.0, 7.0, '7', 7.0], $gabarito());
        $this->assertSame('Correção fictícia conferida', $this->tenant(fn (): string => AssessmentAttempt::query()->where('kind', 'parallel')->where('revision', 3)->sole()->reason));

        $this->travelTo(Carbon::parse('2027-12-10 09:00:00'));
        $period4 = $this->periodId(4);
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->post($url, [...$scope, 'periodo' => $period4, 'data' => '2027-12-10', 'kind' => 'final', 'grade' => '9,00', 'revision' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([7.0, 7.0, 7.0, '7', 7.0], $gabarito());
        $this->actingAs($manager)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        foreach ([2, 3, 4] as $number) {
            $this->post($close.$this->periodId($number).'/fechar', ['reason' => 'Fechamento fictício'])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame([7.0, 8.0, 8.0, '7', 7.0], $gabarito());
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $this->tenant(fn () => ClassYearClosure::query()->findOrFail($this->classId)->forceFill([
            'closed_at' => now(), 'closed_by' => $director->id, 'close_reason' => 'Encerramento fictício',
        ])->save());
        $this->postJson($url, [...$scope, 'periodo' => $period4, 'data' => '2027-12-10', 'kind' => 'final', 'grade' => '10,00', 'revision' => '1', 'motivo' => 'Correção fictícia depois do fechamento'])
            ->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame(8, $this->tenant(fn (): int => AssessmentAttempt::query()->count()));
    }

    public function test_instrumento_tem_tipo_e_inativo_sai_da_media_sem_apagar_notas(): void
    {
        $this->tenant(fn () => SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]));
        $period1 = $this->periodId();
        $component = $this->componentId();
        $url = $this->gradeUrl().'/complementares';
        $scope = ['periodo' => $period1, 'componente' => $component, 'matricula' => $this->enrollmentId];
        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload([
            'instruments' => '1', 'parallel_recovery' => '0', 'final_recovery' => '0',
            'recovery_rule' => 'highest', 'formula' => 'arithmetic', 'rounding' => 'none',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $scope += ['policy_id' => $this->tenant(fn (): string => AssessmentPolicy::query()->where('stage_group', 'early')->sole()->id), 'data' => '2027-04-10'];
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('Tipo da avaliação')->assertSee('Apresentação');
        $this->post($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Prova fictícia', 'weight' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Seminário fictício', 'weight' => '3', 'tipo' => 'apresentacao'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Inválido', 'weight' => '1', 'tipo' => 'rifa'])
            ->assertUnprocessable()->assertJsonValidationErrors('tipo');
        $instruments = $this->tenant(fn () => AssessmentInstrument::query()->get()->keyBy('name'));
        $this->assertSame('prova', $instruments['Prova fictícia']->instrument_type);
        $this->assertSame('apresentacao', $instruments['Seminário fictício']->instrument_type);
        $this->assertTrue($instruments['Prova fictícia']->active);
        $record = fn (array $fields) => $this->post($url, [...$scope, ...$fields])->assertRedirect()->assertSessionHasNoErrors();
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Prova fictícia']->id, 'grade' => '0,00', 'revision' => '0']);
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Seminário fictício']->id, 'grade' => '8,00', 'revision' => '0']);
        $mean = fn (): float => $this->tenant(function () use ($component, $period1): float {
            $class = SchoolClass::query()->findOrFail($this->classId);
            $card = app(ReportCard::class)->build(School::query()->findOrFail(self::ESCOLA_A1), $class->schoolYear, StudentEnrollment::query()->findOrFail($this->enrollmentId));

            return $card['rows']->firstWhere('component.id', $component)['marks'][$period1];
        });
        $this->assertSame(6.0, $mean());

        $definition = [...$scope, 'kind' => 'instrument_definition', 'instrument_id' => $instruments['Prova fictícia']->id, 'name' => 'Prova fictícia', 'weight' => '1'];
        $this->post($url, [...$definition, 'ativo' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(8.0, $mean());
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('Inativa, fora da média')->assertSee('Apresentação');
        $this->assertSame(2, $this->tenant(fn (): int => AssessmentAttempt::query()->count()));
        // Editar sem informar a situação mantém inativo; reativar volta para a média.
        $this->post($url, $definition)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(8.0, $mean());
        $this->post($url, [...$definition, 'ativo' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(6.0, $mean());

        // Situação do aluno na avaliação: quem não compareceu fica sem nota e fora da média dele.
        $prova = ['kind' => 'instrument', 'instrument_id' => $instruments['Prova fictícia']->id];
        $this->postJson($url, [...$scope, ...$prova, 'grade' => '3,00', 'situacao' => 'nao_compareceu', 'revision' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('grade');
        $this->postJson($url, [...$scope, ...$prova, 'grade' => '', 'situacao' => 'faltou', 'revision' => '1'])
            ->assertUnprocessable()->assertJsonValidationErrors('situacao');
        $record([...$prova, 'grade' => '', 'situacao' => 'nao_compareceu', 'revision' => '1']);
        $this->assertSame(8.0, $mean());
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('Não compareceu (fora da média)')->assertSee('Situação do aluno');
        $record([...$prova, 'grade' => '', 'situacao' => 'dispensado', 'revision' => '2']);
        $this->assertSame(8.0, $mean());
        $record([...$prova, 'grade' => '4,00', 'situacao' => 'normal', 'revision' => '3']);
        $this->assertSame(7.0, $mean());
        $this->assertSame(['normal', 'nao_compareceu', 'dispensado', 'normal'], $this->tenant(fn (): array => AssessmentAttempt::query()
            ->where('assessment_instrument_id', $instruments['Prova fictícia']->id)->orderBy('revision')->pluck('student_status')->all()));
    }

    public function test_recuperacao_de_cada_avaliacao_parcial_guarda_original_e_vale_como_segunda_chamada(): void
    {
        $this->tenant(fn () => SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]));
        $period1 = $this->periodId();
        $component = $this->componentId();
        $url = $this->gradeUrl().'/complementares';
        $scope = ['periodo' => $period1, 'componente' => $component, 'matricula' => $this->enrollmentId];
        $this->login('municipal_manager', []);
        $base = ['parallel_recovery' => '0', 'final_recovery' => '0', 'formula' => 'arithmetic', 'rounding' => 'none'];
        // Sem instrumentos não há avaliação parcial para recuperar.
        $this->postJson($this->policyUrl(), $this->policyPayload([...$base, 'instruments' => '0', 'partial_recovery' => '1', 'recovery_rule' => 'highest']))
            ->assertUnprocessable()->assertJsonValidationErrors('partial_recovery');
        $this->post($this->policyUrl(), $this->policyPayload([...$base, 'instruments' => '1', 'partial_recovery' => '1', 'recovery_rule' => 'highest']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->policyUrl().'?grupo=early')->assertOk()->assertSee('Recuperação de cada avaliação parcial');
        $policyId = fn (): string => $this->tenant(fn (): string => AssessmentPolicy::query()->where('stage_group', 'early')->orderByDesc('version')->first()->id);
        $currentId = $policyId();
        $this->assertTrue($this->tenant(fn (): bool => AssessmentPolicy::query()->findOrFail($currentId)->partial_recovery));
        $scope += ['policy_id' => $currentId, 'data' => '2027-04-10'];

        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->post($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Prova fictícia', 'weight' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, [...$scope, 'kind' => 'instrument_definition', 'name' => 'Trabalho fictício', 'weight' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $instruments = $this->tenant(fn () => AssessmentInstrument::query()->get()->keyBy('name'));
        $record = fn (array $fields) => $this->post($url, [...$scope, ...$fields])->assertRedirect()->assertSessionHasNoErrors();
        $prova = ['instrument_id' => $instruments['Prova fictícia']->id];
        $record(['kind' => 'instrument', ...$prova, 'grade' => '4,00', 'revision' => '0']);
        $record(['kind' => 'instrument', 'instrument_id' => $instruments['Trabalho fictício']->id, 'grade' => '8,00', 'revision' => '0']);
        $mean = fn (): float => $this->tenant(function () use ($component, $period1): float {
            $class = SchoolClass::query()->findOrFail($this->classId);
            $card = app(ReportCard::class)->build(School::query()->findOrFail(self::ESCOLA_A1), $class->schoolYear, StudentEnrollment::query()->findOrFail($this->enrollmentId));

            return $card['rows']->firstWhere('component.id', $component)['marks'][$period1];
        });
        $this->assertSame(6.0, $mean());
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('Recuperação desta avaliação')->assertSee('Registrar recuperação da avaliação');

        // A recuperação não pode ser antes da avaliação; a nota original fica guardada.
        $this->postJson($url, [...$scope, 'kind' => 'instrument_recovery', ...$prova, 'grade' => '9,00', 'revision' => '0', 'data' => '2027-04-09'])
            ->assertUnprocessable()->assertJsonValidationErrors('data');
        $this->postJson($url, [...$scope, 'kind' => 'instrument_recovery', 'grade' => '9,00', 'revision' => '0', 'data' => '2027-04-12'])
            ->assertUnprocessable()->assertJsonValidationErrors('instrument_id');
        $record(['kind' => 'instrument_recovery', ...$prova, 'grade' => '7,00', 'revision' => '0', 'data' => '2027-04-12']);
        $this->assertSame(7.5, $mean());
        $this->get($url.'?'.http_build_query($scope))->assertOk()->assertSee('Recuperação de Prova fictícia')->assertSee('Vale na média: 7');
        // Nota menor na recuperação: vale a maior.
        $record(['kind' => 'instrument_recovery', ...$prova, 'grade' => '2,00', 'revision' => '1', 'data' => '2027-04-12']);
        $this->assertSame(6.0, $mean());
        $record(['kind' => 'instrument_recovery', ...$prova, 'grade' => '9,00', 'revision' => '2', 'data' => '2027-04-12']);
        $this->assertSame(8.5, $mean());
        $this->assertSame('4.00', $this->tenant(fn () => AssessmentAttempt::query()->where('target_key', 'instrument:'.$instruments['Prova fictícia']->id)->sole()->grade));

        // Quem não compareceu fica com a nota da recuperação (segunda chamada).
        $record(['kind' => 'instrument', ...$prova, 'grade' => '', 'situacao' => 'nao_compareceu', 'revision' => '1']);
        $this->assertSame(8.5, $mean());
        // Dispensado não tem recuperação: a avaliação sai da média dele.
        $record(['kind' => 'instrument', ...$prova, 'grade' => '', 'situacao' => 'dispensado', 'revision' => '2']);
        $this->assertSame(8.0, $mean());
        $this->postJson($url, [...$scope, 'kind' => 'instrument_recovery', ...$prova, 'grade' => '5,00', 'revision' => '3', 'data' => '2027-04-12'])
            ->assertUnprocessable()->assertJsonValidationErrors('kind');
        // Só o trabalho ainda mostra a recuperação; a prova do aluno dispensado não.
        $this->assertSame(1, substr_count($this->get($url.'?'.http_build_query($scope))->assertOk()->getContent(), 'Registrar recuperação da avaliação'));

        // Regra da média: (4 + 9) / 2 = 6,5 na prova, média do período 7,25.
        $record(['kind' => 'instrument', ...$prova, 'grade' => '4,00', 'situacao' => 'normal', 'revision' => '3']);
        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload([...$base, 'version' => '1', 'instruments' => '1', 'partial_recovery' => '1', 'recovery_rule' => 'average']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(7.25, $mean());
        // Desligada na política: a recuperação fica no histórico e sai do cálculo.
        $this->post($this->policyUrl(), $this->policyPayload([...$base, 'version' => '2', 'instruments' => '1', 'partial_recovery' => '0', 'recovery_rule' => 'average']))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(6.0, $mean());
        $this->assertSame(3, $this->tenant(fn (): int => AssessmentAttempt::query()->where('kind', 'instrument_recovery')->count()));
        // O banco também recusa recuperação de avaliação com a política desligada.
        $blocked = $policyId();
        $this->tenant(function () use ($instruments, $blocked, $period1, $component): void {
            $this->expectException(QueryException::class);
            AssessmentAttempt::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->classId, 'student_enrollment_id' => $this->enrollmentId,
                'academic_period_id' => $period1, 'curricular_component_id' => $component, 'assessment_policy_id' => $blocked,
                'assessment_instrument_id' => $instruments['Prova fictícia']->id, 'stage_group' => 'early', 'kind' => 'instrument_recovery',
                'target_key' => 'recovery:'.$instruments['Prova fictícia']->id, 'revision' => 4, 'assessment_date' => '2027-04-12',
                'grade' => '5.00', 'recorded_by' => (string) Str::uuid(), 'created_at' => now(),
            ]);
        });
    }

    public function test_politica_por_inep_calculo_unico_e_versoes_congeladas(): void
    {
        $this->tenant(function (): void {
            // O nome da turma não é fonte de política. O código multi usa a matrícula.
            SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 22]);
            StudentEnrollment::query()->findOrFail($this->enrollmentId)->update(['inep_stage_code' => 16]);
            StudentEnrollment::query()->findOrFail($this->secondEnrollmentId)->update(['inep_stage_code' => 19]);
        });
        $period1 = $this->periodId();
        $period2 = $this->periodId(2);
        $component = $this->componentId();
        $this->login('school_director');
        $this->get($this->policyUrl())->assertForbidden();
        $this->postJson($this->policyUrl(), $this->policyPayload())->assertForbidden();
        $this->post($this->gradeUrl(), $this->payload([
            $this->enrollmentId => ['grade' => '2,0'], $this->secondEnrollmentId => ['grade' => '4,0'],
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->gradeUrl(), [...$this->payload([
            $this->enrollmentId => ['grade' => '9,1'], $this->secondEnrollmentId => ['grade' => '8,0'],
        ]), 'periodo' => $period2])->assertRedirect()->assertSessionHasNoErrors();

        $gabarito = function () use ($component, $period1): array {
            return $this->tenant(function () use ($component, $period1): array {
                $class = SchoolClass::query()->findOrFail($this->classId);
                $entry = StudentEnrollment::query()->findOrFail($this->enrollmentId);
                $card = app(ReportCard::class)->build(School::query()->findOrFail(self::ESCOLA_A1), $class->schoolYear, $entry);
                $result = app(YearEndResults::class)->forClass($class)['records']->keyBy('enrollment.id');
                $council = collect(app(CouncilRoster::class)->forPeriod($class, AcademicPeriod::query()->findOrFail($period1), null))->keyBy('enrollment.id');

                return [
                    $card['rows']->firstWhere('component.id', $component)['mean'],
                    $result[$this->enrollmentId]['averages'][$component],
                    $result[$this->secondEnrollmentId]['averages'][$component],
                    $council[$this->enrollmentId]['periodGrades'][$component],
                    $result[$this->enrollmentId]['needsReview'],
                ];
            });
        };
        // Gabarito legado: média parcial aritmética (2 + 9,1)/2 = 5,55 -> 5,6.
        $this->assertSame([5.6, 5.6, 6.0, '2.0', false], $gabarito());
        $this->post($this->diaryUrl().'/resultado-final/confirmar', [
            'enrollment' => $this->enrollmentId, 'result' => 'retido',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $beforeResult = $this->tenant(fn (): array => StudentFinalResult::query()->sole()->getAttributes());
        $manager = $this->login('municipal_manager', []);
        $this->get($this->policyUrl())->assertOk()->assertSee('Política compatível');
        $this->postJson($this->policyUrl(), $this->policyPayload(['weights' => ['1', '3']]))->assertUnprocessable()->assertJsonValidationErrors('weights');
        $this->postJson($this->policyUrl(), $this->policyPayload(['minimum' => '11']))->assertUnprocessable()->assertJsonValidationErrors('minimum');
        $this->postJson($this->policyUrl(), $this->policyPayload(['maximum' => '100']))->assertUnprocessable()->assertJsonValidationErrors('maximum');
        $this->post($this->policyUrl(), $this->policyPayload())->assertRedirect()->assertSessionHasNoErrors();
        // (2 + 9,1*3)/4 = 7,325; somente a média final arredonda.
        $this->assertSame([7.325, 7.325, 6.0, '2,00', true], $gabarito());
        $this->assertSame($beforeResult, $this->tenant(fn (): array => StudentFinalResult::query()->sole()->getAttributes()));

        $this->postJson($this->policyUrl(), $this->policyPayload())->assertUnprocessable()->assertJsonValidationErrors('version');
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period1.'/fechar', [
            'reason' => 'Fechamento fictício da avaliação',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->policyUrl())->assertOk()->assertSee('Congelada');
        $revision = $this->policyPayload(['version' => '1', 'weights' => ['3', '1', '1', '1']]);
        $this->postJson($this->policyUrl(), $revision)->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson($this->policyUrl(), $revision + ['reason' => 'Revisão fictícia de pesos'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->travel(16)->minutes();
        $revision += ['reason' => 'Revisão fictícia de pesos', 'recalculate' => '1'];
        $this->postJson($this->policyUrl(), $revision)->assertForbidden();
        $this->actingAs($manager)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->post($this->policyUrl(), $revision)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $versions = AssessmentPolicy::query()->where('school_year_id', $this->yearId)->where('stage_group', 'early')->orderBy('version')->get();
            $this->assertSame([1, 2], $versions->pluck('version')->all());
            $this->assertFalse($versions[0]->recalculated);
            $this->assertTrue($versions[1]->recalculated);
            $this->assertSame([1, 3, 1, 1], array_map('intval', $versions[0]->weights));
            $this->assertSame('Revisão fictícia de pesos', $versions[1]->reason);
            $this->assertSame(2, AuditLog::query()->where('action', 'academic.assessment_policy.versioned')->count());
        });
        $this->assertSame([3.775, 3.775, 6.0, '2,00', true], $gabarito());
        foreach ([2, 3, 4] as $number) {
            $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$this->periodId($number).'/fechar', [
                'reason' => 'Fechamento fictício da avaliação',
            ])->assertRedirect()->assertSessionHasNoErrors();
        }
        $this->assertSame([4.0, 4.0, 6.0, '2,00', true], $gabarito());
        $this->login('school_director');
        $this->get($this->diaryUrl().'/resultado-final')->assertOk()->assertSee('A revisar');
        $this->post($this->diaryUrl().'/resultado-final/confirmar', [
            'enrollment' => $this->enrollmentId, 'result' => 'retido',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([4.0, 4.0, 6.0, '2,00', false], $gabarito());
    }

    public function test_escala_centesimos_conceitos_e_parecer_validam_entrada_sem_converter(): void
    {
        $this->tenant(function (): void {
            SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 22]);
            StudentEnrollment::query()->findOrFail($this->enrollmentId)->update(['inep_stage_code' => 16]);
            StudentEnrollment::query()->findOrFail($this->secondEnrollmentId)->update(['inep_stage_code' => 19]);
        });
        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload([
            'maximum' => '100', 'minimum' => '60', 'formula' => 'arithmetic', 'rounding' => 'none',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $concept = $this->policyPayload(['stage_group' => 'late', 'form' => 'concept']);
        $this->postJson($this->policyUrl(), $concept + ['concepts_text' => "A\na"])->assertUnprocessable()->assertJsonValidationErrors('concepts_text');
        $this->post($this->policyUrl(), $concept + ['concepts_text' => "Em desenvolvimento\nConsolidado"])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $this->assertSame(['Em desenvolvimento', 'Consolidado'], AssessmentPolicy::query()->where('stage_group', 'late')->sole()->concepts);
        });
        $this->login('school_director');
        $this->get($this->gradeUrl())->assertOk()->assertSee('0 a 100')->assertSee('Conceito');
        $before = $this->diarySnapshot();
        $this->postJson($this->gradeUrl(), $this->payload([
            $this->enrollmentId => ['grade' => '85,125'], $this->secondEnrollmentId => ['grade' => ''],
        ]))->assertUnprocessable()->assertJsonValidationErrors('grades.'.$this->enrollmentId.'.grade');
        $this->postJson($this->gradeUrl(), $this->payload([
            $this->enrollmentId => ['grade' => '85,12'], $this->secondEnrollmentId => ['grade' => '8,0'],
        ]))->assertUnprocessable()->assertJsonValidationErrors('grades.'.$this->secondEnrollmentId.'.grade');
        $this->assertSame($before, $this->diarySnapshot());
        $this->post($this->gradeUrl(), $this->payload([
            $this->enrollmentId => ['grade' => '85,12'], $this->secondEnrollmentId => ['grade' => '', 'absences' => ''],
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('85.12', $this->tenant(fn (): string => GradeEntry::query()->sole()->grade));
        $this->get($this->reportUrl($this->studentId))->assertOk()->assertSee('85,12');
        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload(['stage_group' => 'infant', 'form' => 'opinion']))->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->policyUrl().'?grupo=infant')->assertOk()->assertSee('Parecer');
    }

    public function test_ano_tem_quatro_bimestres_e_oito_componentes_iniciais(): void
    {
        $this->tenant(function (): void {
            $periods = AcademicPeriod::query()->where('school_year_id', $this->yearId)->orderBy('number')->get();
            $this->assertCount(4, $periods);
            $this->assertSame([1, 2, 3, 4], $periods->pluck('number')->all());
            $this->assertTrue($periods->every(fn (AcademicPeriod $item): bool => $item->kind === 'bimestre'));
            $this->assertSame('2027-02-01', $periods->first()->starts_on->format('Y-m-d'));
            $this->assertSame('2027-12-18', $periods->last()->ends_on->format('Y-m-d'));
            $this->assertSame(8, CurricularComponent::query()->count());
            $english = CurricularComponent::query()->where('code', 'lingua-inglesa')->sole();
            $this->assertTrue($english->is_optional);
        });
    }

    public function test_lancamento_em_lote_aceita_virgula_ponto_e_audita_apenas_alteracoes(): void
    {
        $this->login('school_director');
        $this->get($this->gradeUrl())->assertOk()->assertSee('Notas da turma')
            ->assertSee('Alice Estudante Fictícia')->assertSee('Bruno Estudante Fictício');
        $this->post($this->gradeUrl(), $this->payload())->assertRedirect();

        $results = $this->tenant(fn (): array => [
            GradeEntry::query()->orderBy('grade')->pluck('grade')->all(),
            GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->absences,
            AuditLog::query()->where('action', 'academic.grade.created')->count(),
        ]);
        $this->assertSame(['7.0', '8.5'], $results[0]);
        $this->assertSame(2, $results[1]);
        $this->assertSame(2, $results[2]);

        $this->post($this->gradeUrl(), $this->payload())->assertRedirect();
        $this->assertSame(2, $this->tenant(fn (): int => AuditLog::query()->where('action', 'academic.grade.created')->count()));
        $this->assertSame(0, $this->tenant(fn (): int => AuditLog::query()->where('action', 'academic.grade.updated')->count()));

        $changed = $this->payload();
        $changed['grades'][$this->enrollmentId]['grade'] = '9,5';
        $this->post($this->gradeUrl(), $changed)->assertRedirect();
        $this->tenant(function (): void {
            $audit = AuditLog::query()->where('action', 'academic.grade.updated')->sole();
            $this->assertSame('8.5', $audit->before['grade']);
            $this->assertSame('9.5', $audit->after['grade']);
            $this->assertSame(2, $audit->after['absences']);
        });

        $invalid = $this->payload();
        $invalid['grades'][$this->enrollmentId]['grade'] = '10,5';
        $this->post($this->gradeUrl(), $invalid)
            ->assertSessionHasErrors('grades.'.$this->enrollmentId.'.grade');
    }

    public function test_professor_precisa_vinculo_teacher_e_email_do_servidor_atribuido(): void
    {
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($this->gradeUrl())->assertOk()->assertSee('Salvar alterações');
        $this->post($this->gradeUrl(), $this->payload())->assertRedirect();
        $this->get($this->gradeUrl($this->otherClassId))->assertForbidden();
        $this->post($this->gradeUrl($this->otherClassId), $this->payload())->assertForbidden();

        $this->login('teacher', [self::ESCOLA_A1], 'outra@escola.invalid');
        $this->get($this->gradeUrl())->assertForbidden();
        $this->post($this->gradeUrl(), $this->payload())->assertForbidden();
        $this->post($this->gradeUrl($this->otherClassId), $this->payload())->assertForbidden();

        $this->login('teacher', [self::ESCOLA_A2], 'terceira@escola.invalid');
        $this->get($this->gradeUrl())->assertForbidden();
        $this->post($this->gradeUrl(), $this->payload())->assertForbidden();
    }

    public function test_leitura_nominal_e_atalhos_respeitam_turma_e_perfis(): void
    {
        $periodId = $this->periodId();
        $componentId = $this->componentId();
        $otherStudent = $this->tenant(function () use ($periodId, $componentId): string {
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Estudante de Outra Turma Fictício']);
            $enrollment = StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $student->id,
                'school_id' => self::ESCOLA_A1, 'school_year_id' => $this->yearId,
                'school_class_id' => $this->otherClassId, 'status' => 'active',
            ]);
            GradeEntry::query()->create([
                'id' => Str::uuid()->toString(), 'student_enrollment_id' => $enrollment->id,
                'school_class_id' => $this->otherClassId, 'academic_period_id' => $periodId,
                'curricular_component_id' => $componentId, 'grade' => '9.9',
                'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
            ]);

            return $student->id;
        });
        $otherClassUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->otherClassId;
        $studentUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/';
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($this->gradeUrl())->assertOk()->assertSee('Alice Estudante Fictícia');
        $this->get($this->reportUrl($this->studentId))->assertOk()->assertSee('Matemática')->assertSee('Língua Portuguesa');
        $this->get($this->diaryUrl())->assertOk()->assertSee('Notas por período');
        $this->get($studentUrl.$this->studentId)->assertOk()->assertSee('Abrir boletim');
        $this->get($this->gradeUrl($this->otherClassId))->assertForbidden()->assertDontSee('Estudante de Outra Turma Fictício');
        $this->get($this->reportUrl($otherStudent))->assertForbidden()->assertDontSee('Estudante de Outra Turma Fictício');
        // Plano 2: professor sem atribuição não abre turma alheia, nem para consultar.
        $this->get($otherClassUrl)->assertForbidden();
        $this->get($otherClassUrl.'/diario')->assertForbidden();
        $this->get($studentUrl.$otherStudent)->assertForbidden();

        foreach (['school_director', 'school_secretary', 'municipal_manager', 'school_coordinator'] as $role) {
            $this->login($role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            $this->get($this->gradeUrl($this->otherClassId))->assertOk()->assertSee('Estudante de Outra Turma Fictício');
            $this->get($this->reportUrl($otherStudent))->assertOk()->assertSee('9,9');
            if ($role !== 'school_coordinator') {
                $this->get($otherClassUrl)->assertOk()->assertSee('Notas por período');
                $this->get($studentUrl.$otherStudent)->assertOk()->assertSee('Abrir boletim');
            }
        }

        // A coordenação isolada recebe acesso específico, não acesso geral à ficha ou ao conselho.
        $this->get($studentUrl.$otherStudent)->assertForbidden();
        $this->get($otherClassUrl.'/conselho-de-classe')->assertOk();
        foreach (['school_coordinator', 'school_secretary', 'school_director', 'teacher'] as $role) {
            $this->login($role, [self::ESCOLA_A2]);
            $this->get($this->gradeUrl())->assertForbidden();
            $this->get($this->reportUrl($this->studentId))->assertForbidden();
        }

        $mixed = $this->login('teacher');
        $this->get($this->gradeUrl())->assertForbidden();
        $this->vincular($mixed, $this->municipioA, 'school_secretary', [self::ESCOLA_A1]);
        $this->get($this->gradeUrl())->assertOk()->assertDontSee('Salvar alterações');
        $this->get($this->reportUrl($this->studentId))->assertOk();
        $this->post($this->gradeUrl(), $this->payload())->assertForbidden();
    }

    public function test_zero_e_ausencia_de_lancamento_no_banco_na_media_e_no_boletim(): void
    {
        $this->login('school_director');
        $payload = $this->payload([
            $this->enrollmentId => ['grade' => '0,0', 'absences' => '0'],
            $this->secondEnrollmentId => ['grade' => '', 'absences' => ''],
        ]);
        $this->post($this->gradeUrl(), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $entry = GradeEntry::query()->sole();
            $this->assertSame($this->enrollmentId, $entry->student_enrollment_id);
            $this->assertSame('0.0', $entry->grade);
            $this->assertSame(0, $entry->absences);
        });
        $second = $this->payload([
            $this->enrollmentId => ['grade' => '8,0', 'absences' => ''],
            $this->secondEnrollmentId => ['grade' => '', 'absences' => '1'],
        ]);
        $second['periodo'] = $this->periodId(2);
        $this->post($this->gradeUrl(), $second)->assertRedirect()->assertSessionHasNoErrors();
        $secondStudent = $this->tenant(function (): string {
            $entry = GradeEntry::query()->where('student_enrollment_id', $this->secondEnrollmentId)->sole();
            $this->assertNull($entry->grade);
            $this->assertSame(1, $entry->absences);

            return StudentEnrollment::query()->findOrFail($this->secondEnrollmentId)->student_id;
        });
        $response = $this->get($this->reportUrl($this->studentId))->assertOk()
            ->assertSee('>0,0</td>', false)->assertSee('>4,0</td>', false)->assertSee('>-</td>', false);
        $row = $response->viewData('data')['rows']->first(fn ($row) => $row['component']->code === 'matematica');
        $this->assertSame(0.0, $row['marks'][$this->periodId()]);
        $this->assertSame(8.0, $row['marks'][$this->periodId(2)]);
        $this->assertNull($row['marks'][$this->periodId(3)]);
        $this->assertSame(4.0, $row['mean']);
        $response = $this->get($this->reportUrl($secondStudent))->assertOk()->assertSee('Sem lançamento');
        $row = $response->viewData('data')['rows']->first(fn ($row) => $row['component']->code === 'matematica');
        $this->assertNull($row['mean']);
        $this->assertNull($row['marks'][$this->periodId(2)]);
        $payload['grades'][$this->enrollmentId]['grade'] = '';
        $this->post($this->gradeUrl(), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($payload): void {
            $entry = GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)
                ->where('academic_period_id', $payload['periodo'])->sole();
            $this->assertNull($entry->grade);
            $this->assertSame(0, $entry->absences);
            $audit = AuditLog::query()->where('action', 'academic.grade.updated')->sole();
            $this->assertSame('0.0', $audit->before['grade']);
            $this->assertNull($audit->after['grade']);
        });
        $response = $this->get($this->reportUrl($this->studentId))->assertOk();
        $row = $response->viewData('data')['rows']->first(fn ($row) => $row['component']->code === 'matematica');
        $this->assertSame(8.0, $row['mean']);
    }

    public function test_lancamento_recusa_periodo_componente_e_matricula_alheios_sem_gravacao_parcial(): void
    {
        [$foreignPeriod, $foreignEnrollment] = $this->tenant(function (): array {
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => 2028,
                'start_date' => '2028-02-01', 'end_date' => '2028-12-18', 'status' => 'planned',
            ]);
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Matrícula Alheia Fictícia']);
            $enrollment = StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $student->id,
                'school_id' => self::ESCOLA_A1, 'school_year_id' => $this->yearId,
                'school_class_id' => $this->otherClassId, 'status' => 'active',
            ]);

            return [AcademicPeriod::query()->where('school_year_id', $year->id)->where('number', 1)->sole()->id, $enrollment->id];
        });
        $this->login('school_director');
        $before = $this->diarySnapshot();
        $this->get($this->gradeUrl().'?periodo='.$foreignPeriod)->assertNotFound();
        $this->postJson($this->gradeUrl(), [...$this->payload(), 'periodo' => $foreignPeriod])->assertNotFound();
        $this->postJson($this->gradeUrl(), [...$this->payload(), 'componente' => Str::uuid()->toString()])->assertNotFound();
        $this->postJson($this->gradeUrl(), $this->payload([$foreignEnrollment => ['grade' => '8,0']]))
            ->assertUnprocessable()->assertJsonValidationErrors('grades');
        foreach (['-1', '10,1', '8,55', 'ABC'] as $invalid) {
            $this->postJson($this->gradeUrl(), $this->payload([$this->enrollmentId => ['grade' => $invalid]]))
                ->assertUnprocessable()->assertJsonValidationErrors('grades.'.$this->enrollmentId.'.grade');
        }
        $this->assertSame($before, $this->diarySnapshot());

        $this->post($this->gradeUrl(), $this->payload([$this->enrollmentId => ['grade' => '10,0']]))
            ->assertRedirect()->assertSessionHasNoErrors();
        $component = $this->componentId();
        $original = $this->tenant(fn (): array => CurricularComponent::query()->findOrFail($component)->getRawOriginal());
        $this->assertTrue((bool) $original['active']);

        try {
            $this->login('municipal_manager', []);
            $this->post('/m/municipio-a/avaliacoes/componentes/'.$component.'/situacao', ['active' => '0'])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertFalse($this->tenant(fn (): bool => CurricularComponent::query()->findOrFail($component)->active));
            $this->login('school_director');
            $before = $this->diarySnapshot();
            $this->get($this->gradeUrl().'?componente='.$component)->assertNotFound();
            $this->postJson($this->gradeUrl(), $this->payload())->assertNotFound();
            $this->assertSame($before, $this->diarySnapshot());
            $this->get($this->reportUrl($this->studentId))->assertOk()->assertSee('Matemática')->assertSee('10,0');
        } finally {
            // O catálogo curricular é compartilhado entre os cenários nos bancos *_test.
            // Restaurar inclusive em caso de falha, sem alterar as regras de produção.
            $this->tenant(fn () => DB::connection('tenant')->table('curricular_components')
                ->where('id', $component)->update(['active' => $original['active'], 'updated_at' => $original['updated_at']]));
        }

        $this->assertTrue($this->tenant(fn (): bool => CurricularComponent::query()->findOrFail($component)->active));
    }

    public function test_direcao_lanca_gestao_so_consulta_e_turma_infantil_nao_tem_notas(): void
    {
        $this->login('school_director');
        $this->post($this->gradeUrl(), $this->payload())->assertRedirect();

        $this->get($this->gradeUrl($this->infantClassId, self::ESCOLA_A2))->assertForbidden();

        $this->login('municipal_manager', []);
        $this->get($this->gradeUrl())->assertOk()->assertDontSee('Salvar alterações');
        $this->post($this->gradeUrl(), $this->payload())->assertForbidden();
        $this->get($this->gradeUrl($this->infantClassId, self::ESCOLA_A2))->assertNotFound();

        $infant = $this->tenant(function (): string {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Criança Infantil Fictícia']);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A2,
                'student_id' => $student->id, 'school_year_id' => $this->yearId,
                'school_class_id' => $this->infantClassId, 'status' => 'active',
            ]);

            return $student->id;
        });
        $this->get($this->reportUrl($infant, self::ESCOLA_A2))->assertNotFound();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/alunos/'.$infant)->assertOk()
            ->assertDontSee('Abrir boletim');
    }

    public function test_boletim_media_frequencia_anual_e_periodos_abertos(): void
    {
        $this->tenant(function (): void {
            $math = CurricularComponent::query()->where('code', 'matematica')->sole();
            $science = CurricularComponent::query()->where('code', 'ciencias')->sole();
            $periods = AcademicPeriod::query()->where('school_year_id', $this->yearId)
                ->orderBy('number')->get();

            foreach ([
                [$math->id, $periods[0]->id, '8.0'],
                [$math->id, $periods[1]->id, '4.0'],
                [$science->id, $periods[0]->id, '5.0'],
            ] as [$component, $period, $grade]) {
                GradeEntry::query()->create([
                    'id' => (string) Str::uuid(), 'student_enrollment_id' => $this->enrollmentId,
                    'school_class_id' => $this->classId, 'academic_period_id' => $period,
                    'curricular_component_id' => $component, 'grade' => $grade,
                    'recorded_by' => $this->auditFixtureUser->id,
                    'updated_by' => $this->auditFixtureUser->id,
                ]);
            }

            foreach (['2027-04-01' => 'present', '2027-04-02' => 'absent', '2027-04-03' => 'justified'] as $day => $status) {
                $session = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $this->classId,
                    'attendance_date' => $day, 'recorded_by' => $this->auditFixtureUser->id,
                    'recorded_at' => now(),
                ]);
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $this->studentId, 'status' => $status,
                ]);
            }
        });

        $this->login('school_secretary');
        $response = $this->get($this->reportUrl($this->studentId))->assertOk()
            ->assertSee('Boletim parcial')
            ->assertSee('33,3%')
            ->assertSee('6,0')
            ->assertSee('Abaixo da média')
            ->assertSee('Períodos ainda abertos')
            ->assertSee('documento-imprimir.js'); // padrão único (#516), autorizado pelo programador-chefe

        $view = $response->viewData('data');
        $mathRow = $view['rows']->first(fn ($row) => $row['component']->code === 'matematica');
        $this->assertSame(6.0, $mathRow['mean']);
        $this->assertSame(33.3, $view['frequency']);
        $this->assertCount(4, $view['openPeriods']);

        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId)
            ->assertOk()->assertSee('Abrir boletim');

        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($this->reportUrl($this->studentId))->assertForbidden();
    }

    public function test_falta_justificada_conta_como_a_politica_manda_no_boletim(): void
    {
        $this->tenant(function (): void {
            SchoolClassCensus::query()->create(['school_class_id' => $this->classId, 'inep_stage_code' => 16]);
            foreach (['2027-04-01' => 'present', '2027-04-02' => 'absent', '2027-04-03' => 'justified'] as $day => $status) {
                $session = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $this->classId,
                    'attendance_date' => $day, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
                ]);
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $this->studentId, 'status' => $status,
                ]);
            }
        });
        $frequency = function (): array {
            $this->login('school_secretary');
            $response = $this->get($this->reportUrl($this->studentId))->assertOk();

            return [$response->viewData('data')['frequency'], $response->getContent()];
        };
        // Padrão de antes: a justificada conta como falta.
        [$value, $html] = $frequency();
        $this->assertSame(33.3, $value);
        $this->assertStringContainsString('1 presença em 3 registros; 1 falta justificada contada como falta', $html);

        $this->login('municipal_manager', []);
        $this->get($this->policyUrl().'?grupo=early')->assertOk()->assertSee('Falta justificada na frequência')->assertSee('Fica fora da conta');
        $this->postJson($this->policyUrl(), $this->policyPayload(['justified_absences' => 'desconta']))
            ->assertUnprocessable()->assertJsonValidationErrors('justified_absences');
        $this->post($this->policyUrl(), $this->policyPayload(['justified_absences' => 'presence']))->assertRedirect()->assertSessionHasNoErrors();
        [$value, $html] = $frequency();
        $this->assertSame(66.7, $value);
        $this->assertStringContainsString('1 presença e 1 falta justificada contada como presença, em 3 registros', $html);

        $this->login('municipal_manager', []);
        $this->post($this->policyUrl(), $this->policyPayload(['version' => '1', 'justified_absences' => 'excluded']))->assertRedirect()->assertSessionHasNoErrors();
        [$value, $html] = $frequency();
        $this->assertSame(50.0, $value);
        $this->assertStringContainsString('1 presença em 2 registros; 1 falta justificada fora da conta', $html);
        // As chamadas não mudam: a regra só muda a conta.
        $this->assertSame(['present', 'absent', 'justified'], $this->tenant(fn (): array => AttendanceMark::query()
            ->where('student_id', $this->studentId)->join('attendance_sessions as s', 's.id', '=', 'attendance_marks.attendance_session_id')
            ->orderBy('s.attendance_date')->pluck('attendance_marks.status')->all()));
    }

    public function test_fechar_periodo_exige_2fa_recente_e_professor_nao_corrige(): void
    {
        $periodId = $this->periodId();
        $url = '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$periodId.'/fechar';
        $this->login('municipal_manager', []);

        $this->post($url, ['reason' => ''])->assertSessionHasErrors('reason');
        $this->post($url, ['reason' => 'Lançamentos do período conferidos em teste.'])->assertRedirect();

        $this->tenant(function () use ($periodId): void {
            $this->assertNotNull(AcademicPeriod::query()->findOrFail($periodId)->closed_at);
            $this->assertSame(1, AuditLog::query()->where('action', 'academic.period.closed')->count());
        });
        // AU-044: a turma mostra a situação de cada bimestre e o caminho de cada papel.
        $turma = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId;
        $this->get($turma)->assertOk()->assertSee('Bimestres da turma')->assertSee('Fechado em '.now()->format('d/m/Y'))
            ->assertSee('Fechar bimestres da rede')->assertSee('A publicação do boletim fica com a direção da escola.');

        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($this->gradeUrl())->assertOk()->assertSee('professores só consultam');
        $this->post($this->gradeUrl(), $this->payload())->assertSessionHasErrors('periodo');
        $this->post($this->gradeUrl().'/corrigir', $this->payload() + ['reason' => 'Correção de teste.'])
            ->assertForbidden();

        $manager = $this->login('school_director');
        $this->get($turma)->assertOk()->assertSee('Bimestres da turma')->assertSee('Publicar boletim da turma')
            ->assertSee('Para fechar um bimestre, fale com a Secretaria de Educação.')->assertDontSee('Fechar bimestres da rede');
        $before = $this->diarySnapshot();
        foreach (['', '   ', 'curto'] as $reason) {
            $this->postJson($this->gradeUrl().'/corrigir', $this->payload() + ['reason' => $reason])
                ->assertUnprocessable()->assertJsonValidationErrors('reason');
        }
        $this->assertSame($before, $this->diarySnapshot());
        $this->travelTo(now()->addMinutes(20));
        $change = $this->payload() + ['reason' => 'Correção com justificativa após fechamento.'];
        // Retomada (#513, autorizada pelo programador-chefe): volta à tela de notas com o código na própria página.
        $retomada = $this->post($this->gradeUrl().'/corrigir', $change)->assertStatus(303);
        $this->assertStringContainsString($this->gradeUrl().'?periodo=', $retomada->headers->get('Location'));

        $this->actingAs($manager)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->post($this->gradeUrl().'/corrigir', $change)->assertRedirect();
        $this->tenant(function (): void {
            $entry = GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)->sole();
            $this->assertSame('8.5', $entry->grade);
            $audit = AuditLog::query()->where('action', 'academic.grade.created')->firstOrFail();
            $this->assertSame('Correção com justificativa após fechamento.', $audit->after['change_reason']);
        });
    }

    public function test_correcao_de_notas_respeita_periodo_e_ano_fechado_ate_reabertura(): void
    {
        $payload = $this->payload();
        $correction = $this->payload([$this->enrollmentId => ['grade' => '9,0']]) + ['reason' => 'Correção fictícia conferida'];
        $this->login('school_director');
        $this->post($this->gradeUrl(), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $before = $this->diarySnapshot();
        $this->postJson($this->gradeUrl().'/corrigir', $correction)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame($before, $this->diarySnapshot());
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$payload['periodo'].'/fechar', [
            'reason' => 'Período fictício conferido',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(fn () => ClassYearClosure::query()->findOrFail($this->classId)->forceFill([
            'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Ano fictício encerrado',
        ])->save());
        $this->login('school_director');
        $before = $this->diarySnapshot();
        $this->get($this->gradeUrl())->assertOk()->assertSee('Ano letivo encerrado')->assertDontSee('Corrigir notas com justificativa');
        $this->postJson($this->gradeUrl().'/corrigir', $correction)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->postJson($this->gradeUrl(), $payload)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame($before, $this->diarySnapshot());
        $this->login('municipal_manager', []);
        $this->post($this->diaryUrl().'/resultado-final/reabrir', ['reason' => 'Reabertura fictícia autorizada'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_director');
        $this->post($this->gradeUrl().'/corrigir', $correction)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $this->assertSame('9.0', GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->grade);
            $this->assertSame('Correção fictícia conferida', AuditLog::query()->where('action', 'academic.grade.updated')
                ->where('auditable_id', GradeEntry::query()->where('student_enrollment_id', $this->enrollmentId)->sole()->id)->sole()->after['change_reason']);
        });
    }

    public function test_municipio_define_trimestres_componentes_e_periodo_fechado_nao_muda(): void
    {
        $this->login('school_secretary');
        $config = '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos';
        $this->get($config)->assertForbidden();

        $this->login('municipal_manager', []);
        $this->get($config)->assertOk()->assertSee('Quatro bimestres');
        $this->get($config.'?formato=trimestre')->assertOk()->assertSee('Três trimestres');

        $this->post($config, [
            'kind' => 'trimestre',
            'periods' => [
                1 => ['starts_on' => '2027-02-01', 'ends_on' => '2027-05-31'],
                2 => ['starts_on' => '2027-06-01', 'ends_on' => '2027-09-30'],
                3 => ['starts_on' => '2027-10-01', 'ends_on' => '2027-12-18'],
            ],
        ])->assertRedirect();
        $this->tenant(function (): void {
            $periods = AcademicPeriod::query()->where('school_year_id', $this->yearId)->orderBy('number')->get();
            $this->assertCount(3, $periods);
            $this->assertTrue($periods->every(fn (AcademicPeriod $item): bool => $item->kind === 'trimestre'));
        });

        $this->get('/m/municipio-a/avaliacoes/componentes')->assertOk()->assertSee('Língua Portuguesa')
            ->assertSee('Língua Inglesa');

        $id = $this->periodId();
        $this->post($config.'/'.$id.'/fechar', ['reason' => 'Trimestre concluído em teste.'])->assertRedirect();
        $this->post($config, [
            'kind' => 'trimestre',
            'periods' => [
                1 => ['starts_on' => '2027-02-02', 'ends_on' => '2027-05-31'],
                2 => ['starts_on' => '2027-06-01', 'ends_on' => '2027-09-30'],
                3 => ['starts_on' => '2027-10-01', 'ends_on' => '2027-12-18'],
            ],
        ])->assertSessionHasErrors('periods');
    }

    private function diaryUrl(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId;
    }

    private function diarySnapshot(): array
    {
        return $this->tenant(function (): array {
            $tables = ['attendance_sessions', 'attendance_marks', 'lesson_records', 'grade_entries', 'academic_year_parameters', 'audit_logs'];

            return array_map(fn (string $table): string => hash('sha256', DB::connection('tenant')->table($table)->orderBy('id')->get()->toJson()), $tables);
        });
    }

    private function diaryPayloads(?string $date = null, int $version = 0, string $grade = '8,5'): array
    {
        $date ??= today()->toDateString();
        $secondStudent = $this->tenant(fn (): string => StudentEnrollment::query()->findOrFail($this->secondEnrollmentId)->student_id);

        return [
            '/chamada' => ['data' => $date, 'presencas' => [
                $this->studentId => ['situacao' => 'absent'],
                $secondStudent => ['situacao' => 'present'],
            ]],
            '/conteudo-da-aula' => ['data' => $date, 'componente' => $this->componentId(), 'conteudo' => 'Conteúdo pedagógico fictício', 'versao' => $version],
            '/notas' => $this->payload([$this->enrollmentId => ['grade' => $grade, 'absences' => '2']]),
        ];
    }

    private function assertDiaryWritesForbidden(array $payloads): void
    {
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->postJson($this->diaryUrl().$suffix, $payload)->assertForbidden();
            $this->assertSame($before, $this->diarySnapshot(), $suffix);
        }
    }

    public function test_diario_escopo_comum_dos_tres_lancamentos_e_segundo_fator(): void
    {
        $payloads = $this->diaryPayloads();
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($this->diaryUrl().'/chamada')->assertOk()->assertSee('Salvar chamada')->assertSee('Salvar conteúdo');
        $this->get($this->diaryUrl().'/notas')->assertOk()->assertSee('Salvar alterações');
        $this->get($this->diaryUrl().'/conteudos-ministrados')->assertOk();
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->diarySnapshot(), $suffix);
        }
        $this->tenant(function (): void {
            $this->assertSame(1, AttendanceSession::query()->count());
            $this->assertSame(2, AttendanceMark::query()->count());
            $this->assertSame(1, LessonRecord::query()->count());
            $this->assertSame(2, GradeEntry::query()->count());
        });

        foreach (['teacher', 'school_secretary', 'municipal_manager'] as $role) {
            $this->login($role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            if ($role === 'teacher') {
                // Plano 2: professor sem atribuição não abre turma alheia, nem para consultar.
                foreach (['/chamada', '/notas', '/conteudos-ministrados'] as $suffix) {
                    $this->get($this->diaryUrl().$suffix)->assertForbidden();
                }
                $this->assertDiaryWritesForbidden($payloads);

                continue;
            }
            $this->get($this->diaryUrl().'/chamada')->assertOk()->assertDontSee('Salvar chamada');
            if ($role === 'teacher') {
                $this->get($this->diaryUrl().'/notas')->assertForbidden();
                $this->get($this->diaryUrl().'/conteudos-ministrados')->assertForbidden();
            } else {
                $this->get($this->diaryUrl().'/notas')->assertOk()->assertDontSee('Salvar alterações');
                $this->get($this->diaryUrl().'/conteudos-ministrados')->assertOk();
            }
            $this->assertDiaryWritesForbidden($payloads);
        }
        $this->login('teacher', [self::ESCOLA_A2]);
        foreach (['/chamada', '/notas', '/conteudos-ministrados'] as $suffix) {
            $this->get($this->diaryUrl().$suffix)->assertForbidden();
        }
        $this->assertDiaryWritesForbidden($payloads);

        // Conta da direção sem 2FA cadastrado, para distinguir a exigência
        // de gravação da proteção de login para conta já cadastrada.
        $unverified = $this->criarUsuario('direcao-sem-2fa@example.invalid');
        $this->vincular($unverified, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $this->actingAs($unverified);
        $this->get($this->diaryUrl().'/chamada')->assertOk();
        $this->assertDiaryWritesForbidden($payloads);

        $this->login('school_director');
        $payloads = $this->diaryPayloads(version: 1, grade: '9,5');
        $payloads['/chamada']['presencas'][$this->studentId]['situacao'] = 'present';
        $payloads['/conteudo-da-aula']['conteudo'] = 'Conteúdo fictício revisado pela direção';
        $payloads['/conteudo-da-aula']['motivo'] = 'Conferência pedagógica fictícia';
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->diarySnapshot(), $suffix);
        }
    }

    public function test_diario_reavalia_atribuicao_na_mesma_sessao_e_substituto_assume(): void
    {
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->get($this->diaryUrl().'/chamada')->assertOk()->assertSee('Salvar chamada');
        $this->get($this->diaryUrl().'/notas')->assertOk()->assertSee('Salvar alterações');
        $payloads = $this->diaryPayloads();
        $session = session()->all();

        $assignment = $this->tenant(fn (): string => ClassTeacherAssignment::query()->sole()->id);
        $replacement = $this->tenant(fn (): string => StaffMember::query()->create([
            'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1,
            'full_name' => 'Docente Substituto Fictício', 'role' => 'teacher',
            'status' => 'active', 'institutional_email' => 'substituto@example.invalid',
        ])->id);
        $this->login('school_director');
        $this->post($this->diaryUrl().'/professores/'.$assignment.'/encerrar', [
            'ends_on' => '2027-04-14',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->diaryUrl().'/professores', [
            'staff_member_id' => $replacement, 'starts_on' => '2027-04-15', 'is_main' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Restaura a sessão já confirmada do primeiro docente, sem novo login.
        $this->withSession($session)->actingAs($teacher);
        $this->get($this->gradeUrl())->assertForbidden();
        $this->get($this->reportUrl($this->studentId))->assertForbidden();
        // Plano 2: encerrada a atribuição, o professor deixa de abrir a turma e os alunos dela.
        $this->get($this->diaryUrl())->assertForbidden();
        $this->get($this->diaryUrl().'/diario')->assertForbidden();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId)->assertForbidden();
        $this->assertDiaryWritesForbidden($payloads);
        $past = $this->diaryPayloads('2027-04-14')['/conteudo-da-aula'] + ['motivo' => 'Aula fictícia antes da substituição'];
        $this->assertDiaryWritesForbidden(['/conteudo-da-aula' => $past]);

        $this->login('teacher', [self::ESCOLA_A1], 'substituto@example.invalid');
        $this->get($this->gradeUrl())->assertOk();
        $this->get($this->reportUrl($this->studentId))->assertOk();
        $this->assertDiaryWritesForbidden(['/conteudo-da-aula' => $past]);
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->diarySnapshot(), $suffix);
        }
    }

    public function test_diario_atribuicao_com_inicio_e_fim_inclusivos_e_data_da_aula(): void
    {
        $this->tenant(fn () => ClassTeacherAssignment::query()->sole()->update([
            'starts_on' => '2027-04-16', 'ends_on' => '2027-04-18',
        ]));
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->assertDiaryWritesForbidden($this->diaryPayloads());

        foreach (['2027-04-16', '2027-04-18'] as $date) {
            $this->travelTo(Carbon::parse($date.' 09:00:00'));
            $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
            $payloads = $this->diaryPayloads(grade: $date === '2027-04-16' ? '8,0' : '9,0');
            $beforeStart = $this->diaryPayloads('2027-04-15')['/conteudo-da-aula'] + ['motivo' => 'Aula fictícia anterior à atribuição'];
            $this->assertDiaryWritesForbidden(['/conteudo-da-aula' => $beforeStart]);
            foreach ($payloads as $suffix => $payload) {
                $before = $this->diarySnapshot();
                $this->post($this->diaryUrl().$suffix, $payload)->assertRedirect()->assertSessionHasNoErrors();
                $this->assertNotSame($before, $this->diarySnapshot(), $suffix);
            }
        }
        $this->travelTo(Carbon::parse('2027-04-19 09:00:00'));
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->assertDiaryWritesForbidden($this->diaryPayloads());
        $withinPast = $this->diaryPayloads('2027-04-18', version: 1)['/conteudo-da-aula'] + ['motivo' => 'Correção fictícia após encerramento'];
        $this->assertDiaryWritesForbidden(['/conteudo-da-aula' => $withinPast]);
        $this->login('school_director');
        $withinPast['conteudo'] = 'Correção fictícia pela direção';
        $before = $this->diarySnapshot();
        $this->post($this->diaryUrl().'/conteudo-da-aula', $withinPast)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame($before, $this->diarySnapshot());
    }

    public function test_diario_recusa_datas_fora_do_ano_e_aceita_os_limites_inclusivos(): void
    {
        foreach (['2027-01-31', '2027-02-01', '2027-12-18', '2027-12-19'] as $date) {
            $this->travelTo(Carbon::parse($date.' 09:00:00'));
            $this->login('school_director');
            $payloads = $this->diaryPayloads();
            $payloads['/conteudo-da-aula']['motivo'] = 'Conferência fictícia do calendário';
            $valid = in_array($date, ['2027-02-01', '2027-12-18'], true);
            foreach (['/chamada', '/conteudo-da-aula'] as $suffix) {
                $before = $this->diarySnapshot();
                $response = $this->post($this->diaryUrl().$suffix, $payloads[$suffix])->assertRedirect();
                if ($valid) {
                    $response->assertSessionHasNoErrors();
                    $this->assertNotSame($before, $this->diarySnapshot());
                } else {
                    $response->assertSessionHasErrors('data', null, $suffix === '/chamada' ? 'default' : 'lesson');
                    $this->assertSame($before, $this->diarySnapshot());
                }
            }
        }

        // Mesmo com sessões antigas inconsistentes no banco, o POST de
        // correção não pode alterar uma chamada fora dos limites do ano.
        $this->travelTo(Carbon::parse('2027-12-20 09:00:00'));
        $this->login('school_director');
        foreach (['2027-01-31', '2027-12-19'] as $date) {
            $this->tenant(fn () => AttendanceSession::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $this->classId,
                'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
            ]));
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().'/chamada/corrigir', $this->diaryPayloads($date)['/chamada'] + [
                'motivo' => 'Conferência fictícia fora do ano',
            ])->assertSessionHasErrors('data');
            $this->assertSame($before, $this->diarySnapshot());
        }
    }

    public function test_diario_periodo_fechado_exige_direcao_motivo_e_segundo_fator_recente(): void
    {
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $payloads = $this->diaryPayloads();
        foreach (['/chamada', '/conteudo-da-aula'] as $suffix) {
            $this->post($this->diaryUrl().$suffix, $payloads[$suffix])->assertRedirect()->assertSessionHasNoErrors();
        }
        $teacherSession = session()->all();
        $period = $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $this->yearId)
            ->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())->sole());
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$period->id.'/fechar', [
            'reason' => 'Fechamento fictício do período',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $payloads['/chamada']['presencas'][$this->studentId]['situacao'] = 'present';
        $payloads['/conteudo-da-aula']['conteudo'] = 'Conteúdo fictício corrigido';
        $payloads['/conteudo-da-aula']['versao'] = 1;
        unset($payloads['/notas']);
        $this->withSession($teacherSession)->actingAs($teacher);
        $this->get($this->diaryUrl().'/chamada')->assertOk()->assertSee('Período fechado')
            ->assertDontSee('Salvar chamada')->assertDontSee('Salvar conteúdo');
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload + ['motivo' => 'Tentativa fictícia de correção'])
                ->assertSessionHasErrors('periodo', null, $suffix === '/chamada' ? 'default' : 'lesson');
            $this->assertSame($before, $this->diarySnapshot());
        }

        $director = $this->login('school_director');
        $this->get($this->diaryUrl().'/chamada')->assertOk()->assertSee('Motivo da correção')->assertSee('Salvar chamada')->assertSee('Salvar conteúdo');
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload)
                ->assertSessionHasErrors('motivo', null, $suffix === '/chamada' ? 'default' : 'lesson');
            $this->assertSame($before, $this->diarySnapshot());
        }
        $this->travel(16)->minutes();
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload + ['motivo' => 'Correção fictícia justificada'])->assertForbidden();
            $this->assertSame($before, $this->diarySnapshot());
        }
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        foreach ($payloads as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload + ['motivo' => 'Correção fictícia justificada'])
                ->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->diarySnapshot());
        }
        $this->tenant(function (): void {
            $this->assertSame('Correção fictícia justificada', AttendanceSession::query()->sole()->correction_reason);
            $this->assertSame('Correção fictícia justificada', LessonRecord::query()->sole()->correction_reason);
            $this->assertSame('[REDACTED]', AuditLog::query()->where('action', 'attendance_session.corrected')->sole()->after['correction_reason']);
        });

        // Dia anterior do período fechado conserva a via histórica; período
        // vizinho aberto aceita o professor com atribuição ainda vigente.
        $this->travelTo(Carbon::parse($period->ends_on->copy()->addDay()->toDateString().' 09:00:00'));
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        foreach (['/chamada', '/conteudo-da-aula'] as $suffix) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $this->diaryPayloads()[$suffix])->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->diarySnapshot());
        }
        $this->login('school_director');
        $historical = $payloads['/chamada'];
        $historical['presencas'][$this->studentId]['situacao'] = 'absent';
        $before = $this->diarySnapshot();
        $this->post($this->diaryUrl().'/chamada/corrigir', $historical + ['motivo' => 'Correção histórica fictícia'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame($before, $this->diarySnapshot());
    }

    public function test_diario_ano_fechado_recusa_chamada_normal_e_historica_e_reabertura_permite_correcao(): void
    {
        $this->login('school_director');
        $past = $this->diaryPayloads()['/chamada'];
        $this->post($this->diaryUrl().'/chamada', $past)->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(1)->days();
        $this->login('school_director');
        $this->post($this->diaryUrl().'/resultado-final/confirmar', ['all' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            AcademicPeriod::query()->where('school_year_id', $this->yearId)->get()
                ->each(fn (AcademicPeriod $period) => $period->forceFill([
                    'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                    'close_reason' => 'Período fictício conferido',
                ])->save());
        });
        $this->post($this->diaryUrl().'/resultado-final/fechar', [
            'reason' => 'Ano encerrado fictício',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $today = $this->diaryPayloads();
        $past['presencas'][$this->studentId]['situacao'] = 'present';
        $writes = [
            '/chamada' => $today['/chamada'] + ['motivo' => 'Correção fictícia de chamada atual'],
            '/chamada/corrigir' => $past + ['motivo' => 'Correção histórica fictícia'],
            '/conteudo-da-aula' => $today['/conteudo-da-aula'] + ['motivo' => 'Correção fictícia de conteúdo'],
        ];
        $this->get($this->diaryUrl().'/chamada')->assertOk()->assertSee('Ano letivo encerrado')
            ->assertDontSee('Salvar chamada')->assertDontSee('Salvar conteúdo');
        foreach ($writes as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $lesson = $suffix === '/conteudo-da-aula';
            $this->post($this->diaryUrl().$suffix, $payload)->assertSessionHasErrors($lesson ? 'conteudo' : 'data', null, $lesson ? 'lesson' : 'default');
            $this->assertSame($before, $this->diarySnapshot());
        }
        $this->login('municipal_manager', []);
        $this->post($this->diaryUrl().'/resultado-final/reabrir', [
            'reason' => 'Reabertura fictícia autorizada',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_director');
        $before = $this->diarySnapshot();
        $this->post($this->diaryUrl().'/chamada', $today['/chamada'])->assertSessionHasErrors('motivo');
        $this->assertSame($before, $this->diarySnapshot());
        foreach ($writes as $suffix => $payload) {
            $before = $this->diarySnapshot();
            $this->post($this->diaryUrl().$suffix, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNotSame($before, $this->diarySnapshot());
        }
    }

    private function gradeParametersUrl(?string $year = null): string
    {
        return '/m/municipio-a/avaliacoes/anos/'.($year ?? $this->yearId).'/parametros-notas';
    }

    public function test_secretaria_lanca_notas_somente_quando_autorizada_no_ano_e_periodo_aberto(): void
    {
        $secretary = $this->login('school_secretary');
        $session = session()->all();
        $payload = $this->payload();
        $this->get($this->gradeUrl())->assertOk()->assertDontSee('Salvar alterações');
        $this->get($this->reportUrl($this->studentId))->assertOk();
        $this->assertDiaryWritesForbidden(['/notas' => $payload]);
        $this->assertSame(0, $this->tenant(fn (): int => AcademicYearParameter::query()->count()));

        $manager = $this->login('municipal_manager', []);
        $this->post($this->gradeParametersUrl(), ['secretary_can_record_grades' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $managerSession = session()->all();

        [$otherYear, $otherClass, $otherPeriod, $otherEnrollment] = $this->tenant(function (): array {
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2028,
                'start_date' => '2028-02-01', 'end_date' => '2028-12-18', 'status' => 'planned',
            ]);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'name' => 'Turma Fictícia de Outro Ano', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            $enrollment = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $this->studentId,
                'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'school_class_id' => $class->id, 'status' => 'active',
            ]);

            return [$year->id, $class->id, AcademicPeriod::query()->where('school_year_id', $year->id)->where('number', 1)->sole()->id, $enrollment->id];
        });
        $this->assertFalse($this->tenant(fn (): bool => AcademicYearParameter::secretaryCanRecordGrades($otherYear)));
        $this->withSession($session)->actingAs($secretary);
        $this->get($this->gradeUrl())->assertOk()->assertSee('Salvar alterações');
        $this->post($this->gradeUrl(), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($secretary): void {
            $this->assertSame(2, GradeEntry::query()->count());
            $this->assertSame([$secretary->id], GradeEntry::query()->distinct()->pluck('recorded_by')->all());
            $events = AuditLog::query()->where('action', 'academic.grade.created')->get();
            $this->assertCount(2, $events);
            foreach ($events as $event) {
                $this->assertSame($secretary->id, $event->user_id);
                $this->assertSame('school_secretary', $event->role);
            }
        });
        $otherPayload = ['periodo' => $otherPeriod, 'componente' => $this->componentId(), 'grades' => [
            $otherEnrollment => ['grade' => '9,0'],
        ]];
        $this->get($this->gradeUrl($otherClass))->assertOk()->assertDontSee('Salvar alterações');
        $before = $this->diarySnapshot();
        $this->postJson($this->gradeUrl($otherClass), $otherPayload)->assertForbidden();
        $this->assertSame($before, $this->diarySnapshot());

        $writes = $this->diaryPayloads();
        unset($writes['/notas']);
        $this->assertDiaryWritesForbidden($writes);

        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->assertDiaryWritesForbidden(['/notas' => $payload]);

        $this->withSession($managerSession)->actingAs($manager);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$this->periodId().'/fechar', [
            'reason' => 'Fechamento fictício conferido',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->withSession($session)->actingAs($secretary);
        $this->get($this->gradeUrl())->assertOk()->assertDontSee('Salvar alterações')->assertSee('Período fechado');
        $changed = $this->payload([$this->enrollmentId => ['grade' => '9,5']]);
        $before = $this->diarySnapshot();
        $this->postJson($this->gradeUrl(), $changed)->assertUnprocessable()->assertJsonValidationErrors('periodo');
        $this->assertSame($before, $this->diarySnapshot());
        $this->postJson($this->gradeUrl().'/corrigir', $changed + ['reason' => 'Motivo fictício de correção'])->assertForbidden();
        $this->assertSame($before, $this->diarySnapshot());

        // A mesma sessão já aberta perde o direito de gravar após desligar.
        $this->withSession($managerSession)->actingAs($manager);
        $this->post($this->gradeParametersUrl(), ['secretary_can_record_grades' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->withSession($session)->actingAs($secretary);
        $this->assertDiaryWritesForbidden(['/notas' => [...$payload, 'periodo' => $this->periodId(2)]]);
        $this->get($this->gradeUrl())->assertOk()->assertDontSee('Salvar alterações');
        $this->get($this->reportUrl($this->studentId))->assertOk();
    }

    public function test_so_gestao_municipal_com_2fa_recente_altera_opcao_de_notas_e_audita_transicoes(): void
    {
        $url = $this->gradeParametersUrl();
        $enable = ['secretary_can_record_grades' => '1'];
        foreach (['school_director', 'school_secretary', 'teacher'] as $role) {
            $this->login($role);
            $before = $this->diarySnapshot();
            $this->postJson($url, $enable)->assertForbidden();
            $this->assertSame($before, $this->diarySnapshot());
        }
        $user = $this->login('municipal_manager', []);
        $before = $this->diarySnapshot();
        $this->postJson($url, ['secretary_can_record_grades' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('secretary_can_record_grades');
        $this->assertSame($before, $this->diarySnapshot());
        $this->postJson($url, ['secretary_can_record_grades' => '0'])->assertRedirect();
        $this->assertSame($before, $this->diarySnapshot());
        $this->travel(16)->minutes();
        $this->postJson($url, $enable)->assertForbidden();
        $this->assertSame($before, $this->diarySnapshot());
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->post($url, $enable)->assertRedirect()->assertSessionHasNoErrors();
        $before = $this->diarySnapshot();
        $this->post($url, $enable)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($before, $this->diarySnapshot());
        $this->post($url, ['secretary_can_record_grades' => '0'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($user): void {
            $parameter = AcademicYearParameter::query()->sole();
            $this->assertFalse($parameter->secretary_can_record_grades);
            $this->assertSame($user->id, $parameter->updated_by);
            $this->assertSame($this->yearId, $parameter->school_year_id);
            $events = AuditLog::query()->where('action', 'academic.grade_parameters.updated')->get();
            $this->assertCount(2, $events);
            foreach ($events as $event) {
                $this->assertSame($user->id, $event->user_id);
                $this->assertSame('municipal_manager', $event->role);
                $this->assertSame($parameter->id, $event->auditable_id);
                $this->assertSame(AcademicYearParameter::class, $event->auditable_type);
                $this->assertSame($this->yearId, $event->before['school_year_id']);
                $this->assertSame($this->yearId, $event->after['school_year_id']);
                $this->assertSame($user->id, $event->after['updated_by']);
                $this->assertCount(2, $event->before);
                $this->assertCount(3, $event->after);
                $this->assertNotSame($event->before['secretary_can_record_grades'], $event->after['secretary_can_record_grades']);
            }
            $this->assertCount(1, $events->filter(fn (AuditLog $event): bool => $event->before['secretary_can_record_grades'] === false && $event->after['secretary_can_record_grades'] === true));
            $this->assertCount(1, $events->filter(fn (AuditLog $event): bool => $event->before['secretary_can_record_grades'] === true && $event->after['secretary_can_record_grades'] === false));
        });
    }

    private function addDiaryDay(string $date, array $students, bool $content = true): void
    {
        $session = AttendanceSession::query()->create([
            'id' => Str::uuid()->toString(), 'school_class_id' => $this->classId,
            'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ]);
        foreach ($students as $index => $student) {
            AttendanceMark::query()->create([
                'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                'student_id' => $student, 'status' => $index === 0 ? 'present' : 'justified',
                'observation' => 'Observação fictícia privada',
            ]);
        }
        if ($content) {
            foreach (CurricularComponent::query()->whereIn('code', ['matematica', 'lingua-portuguesa'])->pluck('id') as $component) {
                LessonRecord::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $this->classId, 'lesson_date' => $date,
                    'curricular_component_id' => $component, 'content' => 'Texto fictício privado do conteúdo', 'bncc_codes' => [],
                    'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id, 'version' => 1,
                ]);
            }
        }
    }

    public function test_diario_da_turma_resumo_calendario_permissoes_e_fechamentos(): void
    {
        $this->travelTo(Carbon::parse('2027-02-05 09:00:00'));
        $this->tenant(function (): void {
            $this->addDiaryDay('2027-02-01', [$this->studentId, StudentEnrollment::query()->findOrFail($this->secondEnrollmentId)->student_id]);
            $this->addDiaryDay('2027-02-02', [$this->studentId], false);
            foreach ([['2027-02-03', 'holiday', null], ['2027-02-06', 'extra_school_day', self::ESCOLA_A1]] as [$date, $kind, $school]) {
                SchoolCalendarDay::query()->create([
                    'id' => Str::uuid()->toString(), 'school_year_id' => $this->yearId, 'school_id' => $school,
                    'date' => $date, 'kind' => $kind, 'description' => 'Calendário fictício',
                ]);
            }
        });
        $url = $this->diaryUrl().'/diario?periodo='.$this->periodId();
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $before = $this->diarySnapshot();
        $response = $this->get($url)->assertOk()->assertSee('Diário da turma')->assertSee('Registrar ou corrigir chamada de hoje')->assertSee('Registrar ou corrigir conteúdo de hoje')
            ->assertSee('Lançar notas do período')->assertSee('Relatório de conteúdos')
            ->assertSee('1 presente, 1 falta')->assertSee('diario-pendente')->assertSee('Fevereiro 2027')->assertSee('Relatório A4 do diário')->assertDontSee('Alice Estudante Fictícia')
            ->assertDontSee('Observação fictícia privada')->assertDontSee('Texto fictício privado do conteúdo');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $data = $response->viewData('data');
        $this->assertSame(2, $data['summary']['attendance']);
        $this->assertSame(1, $data['summary']['content']);
        $this->assertSame(2, $data['summary']['pending']);
        $rows = collect($data['rows'])->keyBy('date');
        $this->assertFalse($rows->has('2027-02-03'));
        $this->assertSame('Pendente', $rows['2027-02-02']['status']);
        $this->assertSame('Pendente', $rows['2027-02-04']['status']);
        $this->assertSame('Em andamento', $rows['2027-02-05']['status']);
        $this->assertSame('Previsto', $rows['2027-02-06']['status']);
        $this->assertSame([], $rows['2027-02-01']['components']);
        $this->assertSame($before, $this->diarySnapshot());

        // A mesma presença de conteúdo, numa turma dos anos finais, mostra os componentes.
        $this->tenant(fn () => SchoolClass::query()->findOrFail($this->classId)->update(['name' => '6º Ano A', 'stage' => 'Ensino Fundamental - Anos Finais']));
        $response = $this->get($url)->assertOk();
        $components = collect($response->viewData('data')['rows'])->firstWhere('date', '2027-02-01')['components'];
        $this->assertCount(2, $components);
        $this->assertContains('Matemática', $components);
        $this->assertContains('Língua Portuguesa', $components);

        foreach (['teacher', 'school_secretary', 'municipal_manager', 'school_director'] as $role) {
            $this->login($role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            if ($role === 'teacher') {
                // Plano 2: professor sem atribuição não abre turma alheia, nem para consultar.
                $this->get($url)->assertForbidden();

                continue;
            }
            $response = $this->get($url)->assertOk();
            if ($role === 'teacher') {
                $response->assertDontSee('Dias com conteúdo registrado')->assertDontSee('Relatório de conteúdos')->assertDontSee('Conteúdo registrado')->assertDontSee('Consultar notas do período');
                $this->assertArrayNotHasKey('content', $response->viewData('data')['summary']);
                $this->assertSame(1, $response->viewData('data')['summary']['pending']);
            } else {
                $response->assertSee('Dias com conteúdo registrado')->assertSee('Relatório de conteúdos');
            }
            if ($role === 'school_director') {
                $response->assertSee('Registrar ou corrigir chamada de hoje')->assertSee('Registrar ou corrigir conteúdo de hoje')->assertSee('Lançar notas do período');
            } else {
                $response->assertDontSee('Registrar ou corrigir chamada de hoje')->assertDontSee('Registrar ou corrigir conteúdo de hoje')->assertDontSee('Lançar notas do período');
            }
        }
        $this->login('teacher', [self::ESCOLA_A2]);
        $this->get($url)->assertForbidden();
        $this->login('municipal_manager', []);
        $this->post($this->gradeParametersUrl(), ['secretary_can_record_grades' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_secretary');
        $this->get($url)->assertOk()->assertSee('Lançar notas do período')->assertDontSee('Registrar ou corrigir conteúdo de hoje');
        $this->login('municipal_manager', []);
        $this->post('/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos/'.$this->periodId().'/fechar', ['reason' => 'Fechamento fictício conferido'])->assertRedirect()->assertSessionHasNoErrors();
        $this->login('school_secretary');
        $this->get($url)->assertOk()->assertSee('Período fechado')->assertDontSee('Lançar notas do período')->assertSee('Consultar notas do período');
        $this->login('school_director');
        $this->get($url)->assertOk()->assertSee('Corrigir notas do período')->assertSee('Registrar ou corrigir chamada de hoje');
        $this->tenant(fn () => ClassYearClosure::query()->findOrFail($this->classId)->forceFill([
            'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Encerramento fictício',
        ])->save());
        $this->get($url)->assertOk()->assertSee('Ano letivo encerrado')->assertDontSee('Corrigir notas do período')->assertDontSee('Registrar ou corrigir chamada de hoje')->assertDontSee('Registrar ou corrigir conteúdo de hoje');
        $this->get($this->diaryUrl().'/diario?periodo='.Str::uuid())->assertNotFound();
    }

    public function test_diario_da_turma_consultas_fixadas_com_muitos_dias_e_alunos(): void
    {
        $this->tenant(function (): void {
            $class = SchoolClass::query()->with('schoolYear')->findOrFail($this->classId);
            $period = AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->sole();
            $service = app(ClassDiary::class);
            $this->addDiaryDay('2027-02-01', [$this->studentId]);
            $db = DB::connection('tenant');
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $first = $service->forPeriod($class, $period, true, today());
                $queries = count($db->getQueryLog());
                $this->assertGreaterThan(0, $queries);
                $students = [$this->studentId];
                for ($i = 0; $i < 24; $i++) {
                    $students[] = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Estudante Fictício Adicional'])->id;
                }
                foreach (range(2, 26) as $day) {
                    $this->addDiaryDay('2027-02-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT), $students);
                }
                $db->flushQueryLog();
                $second = $service->forPeriod($class, $period, true, today());
                $this->assertSame($queries, count($db->getQueryLog()));
                $db->flushQueryLog();
                $restricted = $service->forPeriod($class, $period, false, today());
                $this->assertFalse(collect($db->getQueryLog())->contains(fn (array $query): bool => str_contains($query['query'], 'lesson_records')));
            } finally {
                $db->disableQueryLog();
            }
            $this->assertSame(1, $first['summary']['attendance']);
            $this->assertGreaterThan(15, $second['summary']['attendance']);
            $this->assertSame($second['summary']['attendance'], $second['summary']['content']);
            $row = collect($second['rows'])->firstWhere('date', '2027-02-02');
            $this->assertSame(1, $row['present']);
            $this->assertSame(24, $row['absent']);
            $this->assertArrayNotHasKey('content', $restricted['summary']);
        });
    }

    public function test_relatorio_diario_frequencia_historica_privacidade_e_escopo(): void
    {
        $this->tenant(function (): void {
            $link = StudentEnrollment::query()->findOrFail($this->secondEnrollmentId);
            $link->fill(['started_at' => '2027-02-02', 'ended_at' => '2027-02-04', 'status' => 'transferred'])->save();
            $second = $link->student_id;
            foreach (['2027-02-01', '2027-02-02', '2027-02-03', '2027-02-04', '2027-02-05'] as $date) {
                $this->addDiaryDay($date, [$this->studentId, $second], $date === '2027-02-02');
            }
            $mark = AttendanceMark::query()->where('student_id', $second)->whereHas('session', fn ($query) => $query->whereDate('attendance_date', '2027-02-03'))->sole();
            $mark->update(['status' => 'absent']);
            $mark = AttendanceMark::query()->where('student_id', $second)->whereHas('session', fn ($query) => $query->whereDate('attendance_date', '2027-02-04'))->sole();
            $mark->update(['status' => 'present']);
            LessonRecord::query()->where('school_class_id', $this->classId)->firstOrFail()->update([
                'bncc_codes' => ['EF03MA01'], 'activity' => 'Atividade privada fictícia', 'correction_reason' => 'Motivo privado fictício',
            ]);
            Student::query()->findOrFail($second)->forceFill(['photo_path' => 'fotos/privada-ficticia.jpg'])->save();
        });
        $url = $this->diaryUrl().'/diario/relatorio?periodo='.$this->periodId();
        $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $before = $this->diarySnapshot();
        $response = $this->get($url)->assertOk()->assertSee('Diário de classe')->assertSee('Frequência individual no período')
            ->assertSee('Bruno Estudante Fictício')->assertSee('Conteúdos ministrados')->assertSee('EF03MA01')
            ->assertSee('Assinatura do(a) professor(a)')->assertSee('Assinatura da direção')
            ->assertDontSee('Observação fictícia privada')->assertDontSee('Atividade privada fictícia')
            ->assertDontSee('Motivo privado fictício')->assertDontSee('privada-ficticia')->assertDontSee('Lançar notas');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $students = $response->viewData('data')['students']->keyBy('name');
        $this->assertSame(['name' => 'Bruno Estudante Fictício', 'lessons' => 3, 'present' => 1, 'absent' => 1, 'justified' => 1, 'unmarked' => 0], $students['Bruno Estudante Fictício']);
        $this->assertSame(5, $students['Alice Estudante Fictícia']['lessons']);
        $this->assertSame(5, $students['Alice Estudante Fictícia']['present']);
        $this->assertSame($before, $this->diarySnapshot());
        foreach (['teacher', 'school_secretary', 'school_director', 'municipal_manager'] as $role) {
            $this->login($role, $role === 'municipal_manager' ? [] : [self::ESCOLA_A1]);
            if ($role === 'teacher') {
                // Plano 2: professor sem atribuição não abre turma alheia, nem para consultar.
                $this->get($url)->assertForbidden();

                continue;
            }
            $response = $this->get($url)->assertOk()->assertSee('Bruno Estudante Fictício');
            if ($role === 'teacher') {
                $response->assertDontSee('Conteúdos ministrados')->assertDontSee('EF03MA01')->assertDontSee('Texto fictício privado do conteúdo');
                $this->assertArrayNotHasKey('lessons', $response->viewData('data'));
                $this->assertArrayNotHasKey('content', $response->viewData('data')['summary']);
            } else {
                $response->assertSee('Conteúdos ministrados')->assertSee('EF03MA01');
            }
        }
        $this->login('teacher', [self::ESCOLA_A2]);
        $this->get($url)->assertForbidden();
        $this->login('school_director');
        $this->get($this->diaryUrl().'/diario/relatorio?periodo='.Str::uuid())->assertNotFound();
        $this->tenant(function (): void {
            AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->sole()->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Período fictício fechado',
            ])->save();
            ClassYearClosure::query()->findOrFail($this->classId)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Ano fictício encerrado',
            ])->save();
        });
        $this->get($url)->assertOk()->assertSee('Ano letivo encerrado')->assertSee('Período fechado');
    }

    public function test_diario_de_classe_completo_grade_professores_opcoes_e_conteudos_por_professor(): void
    {
        [$second, $staffId] = $this->tenant(function (): array {
            $link = StudentEnrollment::query()->findOrFail($this->secondEnrollmentId);
            $link->fill(['started_at' => '2027-02-02', 'ended_at' => '2027-02-04', 'status' => 'transferred'])->save();
            foreach (['2027-02-01', '2027-02-02', '2027-02-03', '2027-02-04', '2027-02-05'] as $date) {
                $this->addDiaryDay($date, [$this->studentId, $link->student_id], $date === '2027-02-02');
            }
            AttendanceMark::query()->where('student_id', $link->student_id)
                ->whereHas('session', fn ($query) => $query->whereDate('attendance_date', '2027-02-03'))->sole()->update(['status' => 'absent']);

            return [$link->student_id, (string) StaffMember::query()->where('institutional_email', 'professora@escola.invalid')->sole()->id];
        });
        $url = $this->diaryUrl().'/diario/relatorio?periodo='.$this->periodId();
        $this->login('school_director');
        $response = $this->get($url.'&presenca=p&observacoes='.urlencode('Reunião de pais fictícia em março'))->assertOk()
            ->assertSee('Registro de frequência')->assertSee('Fevereiro de 2027')->assertSee('Convenções:')
            ->assertSee('P presença')->assertSee('Professores da turma')->assertSee('Professora de Teste Fictícia')
            ->assertSee('Transferência em 04/02/2027')->assertSee('Reunião de pais fictícia em março')
            ->assertSee('Total: 2 alunos.')->assertSee('Componente dos conteúdos');
        $grid = $response->viewData('data')['grid'];
        $this->assertCount(1, $grid['months']);
        $this->assertCount(5, $grid['months'][0]['sessions']);
        $bruno = collect($grid['rows'])->firstWhere('name', 'Bruno Estudante Fictício');
        $days = collect($grid['months'][0]['sessions'])->pluck('id', 'day');
        $this->assertTrue($bruno['outside'][$days['01']]);
        $this->assertTrue($bruno['outside'][$days['05']]);
        $this->assertSame('F', $bruno['marks'][$days['03']]);
        $this->assertSame('Transferência em 04/02/2027', $bruno['ended']);
        $this->assertSame('Professora de Teste Fictícia', $response->viewData('data')['lessons']->first()['teacher']);

        $matematica = $this->componentId();
        $lessons = $this->get($url.'&componente='.$matematica)->assertOk()->viewData('data')['lessons'];
        $this->assertNotEmpty($lessons);
        $this->assertSame(['Matemática'], $lessons->pluck('component')->unique()->values()->all());
        $this->get($url.'&componente=polivalente')->assertOk()->assertSee('Nenhum conteúdo registrado para este componente.');
        $this->get($url.'&componente='.Str::uuid())->assertNotFound();
        $this->get($url.'&grade=0')->assertOk()->assertDontSee('Registro de frequência')->assertSee('Frequência individual no período');
        $this->get($url.'&presenca=x')->assertSessionHasErrors('presenca');

        // Plano 2: professor sem atribuição na turma não abre o diário dela.
        $this->login('teacher', [self::ESCOLA_A1]);
        $this->get($url)->assertForbidden();

        $report = $this->diaryUrl().'/conteudos-ministrados?periodo='.$this->periodId();
        $this->login('school_director');
        $this->get($report)->assertOk()->assertSee('Professora de Teste Fictícia')->assertSee('Total: 2 registros.');
        $this->get($report.'&professor='.$staffId.'&componente='.$matematica)->assertOk()
            ->assertSee('Filtros: Componente: Matemática; Professor(a): Professora de Teste Fictícia.')
            ->assertSee('Total: 1 registro.');
        $this->get($report.'&professor='.Str::uuid())->assertOk()->assertSee('Total: 2 registros.');
        $this->assertNotNull($second);
    }

    public function test_prazos_do_diario_bloqueiam_professor_e_deixam_direcao_com_motivo(): void
    {
        $period = $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->sole());
        $this->travelTo(Carbon::parse($period->ends_on->copy()->addDays(3)->toDateString().' 09:00:00'));
        $lessonDate = $period->ends_on->toDateString();
        $content = ['data' => $lessonDate, 'componente' => $this->componentId(), 'conteudo' => 'Conteúdo fictício em atraso', 'versao' => 0, 'motivo' => 'Registro fictício feito depois da aula'];

        // Sem prazo, o professor ainda registra conteúdo de dia anterior, com motivo.
        $teacher = $this->login('teacher', [self::ESCOLA_A1], 'professora@escola.invalid');
        $this->post($this->diaryUrl().'/conteudo-da-aula', $content)->assertRedirect()->assertSessionHasNoErrors();
        $teacherSession = session()->all();

        $config = '/m/municipio-a/avaliacoes/anos/'.$this->yearId.'/periodos';
        $this->login('municipal_manager', []);
        $this->get($config)->assertOk()->assertSee('Prazos do diário')->assertSee('Prazo da chamada');
        $this->post($config.'/prazos-do-diario', ['prazos' => [$period->id => ['chamada' => $period->ends_on->copy()->subDay()->toDateString()]]])
            ->assertSessionHasErrors('prazos');
        $due = $period->ends_on->copy()->addDay()->toDateString();
        $this->post($config.'/prazos-do-diario', ['prazos' => [$period->id => ['chamada' => $due, 'conteudo' => $due]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($period, $due): void {
            $saved = AcademicPeriod::query()->findOrFail($period->id);
            $this->assertSame($due, $saved->attendance_due_on->toDateString());
            $this->assertSame($due, $saved->content_due_on->toDateString());
            $this->assertSame(1, AuditLog::query()->where('action', 'academic.period.diary_deadlines')->count());
        });

        // Depois do prazo, o professor não lança mais; a direção registra com motivo.
        $this->withSession($teacherSession)->actingAs($teacher);
        $this->get($this->diaryUrl().'/diario?periodo='.$period->id)->assertOk()->assertSee('Prazos deste período');
        $before = $this->diarySnapshot();
        $this->post($this->diaryUrl().'/conteudo-da-aula', ['versao' => 1, 'conteudo' => 'Correção fictícia em atraso'] + $content)
            ->assertSessionHasErrors('periodo', null, 'lesson');
        $this->assertSame($before, $this->diarySnapshot());
        $this->get($this->diaryUrl().'/chamada?data='.$lessonDate)->assertOk()->assertDontSee('Salvar conteúdo');

        $this->login('school_director');
        $this->post($this->diaryUrl().'/conteudo-da-aula', ['versao' => 1, 'conteudo' => 'Correção fictícia pela direção'] + $content)
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->diaryUrl().'/chamada?data='.$lessonDate)->assertOk()->assertSee('O prazo para lançar a chamada deste período terminou');
    }

    public function test_relatorio_diario_consultas_fixadas_com_alunos_e_dias(): void
    {
        $this->tenant(function (): void {
            $class = SchoolClass::query()->with('schoolYear')->findOrFail($this->classId);
            $period = AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->sole();
            $service = app(ClassDiaryReport::class);
            $this->addDiaryDay('2027-02-01', [$this->studentId]);
            $db = DB::connection('tenant');
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $first = $service->forPeriod($class, $period, true, today());
                $queries = count($db->getQueryLog());
                $students = [$this->studentId];
                for ($i = 0; $i < 24; $i++) {
                    $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Estudante Fictício Adicional']);
                    StudentEnrollment::query()->create([
                        'id' => Str::uuid()->toString(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                        'school_year_id' => $this->yearId, 'school_class_id' => $this->classId, 'status' => 'active',
                    ]);
                    $students[] = $student->id;
                }
                foreach (range(2, 26) as $day) {
                    $this->addDiaryDay('2027-02-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT), $students);
                }
                $db->flushQueryLog();
                $second = $service->forPeriod($class, $period, true, today());
                $this->assertSame($queries, count($db->getQueryLog()));
                $db->flushQueryLog();
                $restricted = $service->forPeriod($class, $period, false, today());
                $this->assertFalse(collect($db->getQueryLog())->contains(fn (array $query): bool => str_contains($query['query'], 'lesson_records')));
            } finally {
                $db->disableQueryLog();
            }
            $this->assertCount(2, $first['students']);
            $this->assertCount(26, $second['students']);
            $this->assertSame(26, $second['sessions']);
            $this->assertArrayNotHasKey('lessons', $restricted);
            $this->assertSame(25, $second['students']->firstWhere('name', 'Estudante Fictício Adicional')['justified']);
        });
    }
}
