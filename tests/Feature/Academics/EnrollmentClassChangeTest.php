<?php

namespace Tests\Feature\Academics;

use App\Academics\AssessmentCalculation;
use App\Academics\ReportCard;
use App\Academics\YearEndResults;
use App\Attendance\AttendanceReview;
use App\Attendance\OfflineClassRoster;
use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\ReportCardSnapshot;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentClassChangeTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create(['id' => Str::uuid()->toString(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active']);
            $classes = [];
            foreach (['A', 'B'] as $name) {
                $class = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_year_id' => $year->id,
                    'school_id' => self::ESCOLA_A1, 'name' => 'Turma fictícia '.$name, 'stage' => 'Ensino Fundamental',
                    'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 16]);
                $classes[] = $class->id;
            }
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno fictício troca']);
            $entry = StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
                'school_year_id' => $year->id, 'school_id' => self::ESCOLA_A1, 'school_class_id' => $classes[0],
                'started_at' => '2027-02-01', 'status' => 'active']);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->firstOrFail();
            $component = CurricularComponent::query()->where('active', true)->firstOrFail();
            $policyValues = AssessmentCalculation::compatible('early');
            unset($policyValues['id'], $policyValues['version']);
            $policy = AssessmentPolicy::query()->create([...$policyValues, 'id' => Str::uuid()->toString(), 'school_year_id' => $year->id,
                'stage_group' => 'early', 'version' => 1, 'form' => 'numeric_opinion',
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now()]);
            $opinion = DescriptiveAssessment::query()->create(['id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                'school_class_id' => $classes[0], 'academic_period_id' => $period->id, 'assessment_policy_id' => $policy->id,
                'revision' => 1, 'opinion' => 'Parecer fictício original da turma A', 'author_id' => $this->auditFixtureUser->id, 'created_at' => now()]);
            $grade = GradeEntry::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $classes[0],
                'student_enrollment_id' => $entry->id, 'academic_period_id' => $period->id,
                'curricular_component_id' => $component->id, 'grade' => 8, 'recorded_by' => $this->auditFixtureUser->id,
                'updated_by' => $this->auditFixtureUser->id]);
            $session = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $classes[0],
                'attendance_date' => '2027-04-06', 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
            AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                'student_id' => $student->id, 'status' => 'present']);
            $result = StudentFinalResult::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $classes[0],
                'student_enrollment_id' => $entry->id, 'suggested_result' => 'cursando', 'result' => 'aprovado',
                'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(), 'assessment_policy_id' => $policy->id]);
            $period->update(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício']);
            $publication = ReportCardPublication::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $classes[0],
                'academic_period_id' => $period->id, 'version' => 1, 'published_by' => $this->auditFixtureUser->id, 'published_at' => now()]);
            $snapshot = $publication->snapshots()->create(['id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                'content' => ['frequency' => 100, 'grade' => 8]]);
            $publication->forceFill(['sealed_at' => now()])->save();
            $transcript = ['header' => ['municipality' => 'Município fictício', 'issuer_school' => 'Unidade A', 'student' => 'Aluno fictício troca'],
                'years' => [['year' => 2027, 'stage' => '3º Ano', 'school' => 'Unidade A', 'source' => 'rede', 'frequency' => 100.0,
                    'segments' => [['enrollment_id' => $entry->id]]]], 'in_progress' => [], 'observations' => ''];
            $document = IssuedDocument::query()->create(['id' => Str::uuid()->toString(), 'kind' => 'school_transcript',
                'student_id' => $student->id, 'school_id' => self::ESCOLA_A1, 'enrollment_id' => $entry->id,
                'verification_code' => 'ABCDEF2345', 'issued_by' => $this->auditFixtureUser->id, 'issued_at' => now(),
                'snapshot_student_name' => $student->full_name, 'snapshot_school_name' => 'Unidade A',
                'snapshot_municipality_name' => 'Município fictício', 'snapshot_school_year' => 2027,
                'snapshot_stage' => 'Ensino Fundamental', 'transcript_snapshot' => $transcript,
                'transcript_sha256' => TranscriptFingerprint::fromSnapshot($transcript)]);

            return ['year' => $year->id, 'classes' => $classes, 'student' => $student->id, 'entry' => $entry->id,
                'period' => $period->id, 'component' => $component->id, 'grade' => $grade->id, 'result' => $result->id,
                'publication' => $publication->id, 'snapshot' => $snapshot->id, 'opinion' => $opinion->id,
                'document' => $document->id, 'sha' => $document->transcript_sha256, 'transcript' => $document->refresh()->transcript_snapshot];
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

    private function url(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['student'];
    }

    private function payload(string $class): array
    {
        return $this->tenant(function () use ($class): array {
            $db = DB::connection('tenant');

            return ['full_name' => 'Aluno fictício troca', 'enrollment_id' => $this->ids['entry'],
                'school_class_id' => $class,
                'versao' => $db->table('students')->where('id', $this->ids['student'])->selectRaw('xmin::text AS version')->first()->version,
                'versao_matricula' => $db->table('student_enrollments')->where('id', $this->ids['entry'])->selectRaw('xmin::text AS version')->first()->version];
        });
    }

    public function test_m06_m07_m08_m29_troca_e_retorno_preservam_origem_e_sinalizam_revisao(): void
    {
        $user = $this->criarUsuario('troca-turma@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $payload = $this->payload($this->ids['classes'][1]);
        $state = fn (): array => $this->tenant(fn (): array => [
            'enrollment' => StudentEnrollment::query()->findOrFail($this->ids['entry'])->getAttributes(),
            'student' => Student::query()->findOrFail($this->ids['student'])->getAttributes(),
            'audit' => AuditLog::query()->orderBy('id')->get()->map(fn (AuditLog $event): array => $event->getAttributes())->all(),
            'result' => StudentFinalResult::query()->findOrFail($this->ids['result'])->getAttributes(),
            'publication' => ReportCardPublication::query()->findOrFail($this->ids['publication'])->getAttributes(),
            'snapshot' => ReportCardSnapshot::query()->findOrFail($this->ids['snapshot'])->getAttributes(),
            'document' => IssuedDocument::query()->findOrFail($this->ids['document'])->getAttributes(),
        ]);
        $beforeChallenge = $state();
        $this->actingAs($user)->put($this->url(), $payload)->assertRedirect(route('two-factor.challenge'));
        $this->assertSame($beforeChallenge, $state());
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
        $this->post($this->url().'/declaracoes', ['kind' => 'attendance_declaration', 'matricula' => $this->ids['entry'],
            'inicio' => '2027-04-05', 'fim' => '2027-04-06'])->assertRedirect()->assertSessionHasNoErrors();
        $declaration = $this->tenant(fn (): array => IssuedDocument::query()->where('kind', 'attendance_declaration')->sole()->toArray());
        $this->put($this->url(), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->put($this->url(), $payload)->assertSessionHasErrors('versao_matricula');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->with(['school', 'schoolYear', 'schoolClass'])->findOrFail($this->ids['entry']);
            $this->assertSame($this->ids['classes'][1], $entry->school_class_id);
            $this->assertSame($this->ids['classes'][0], GradeEntry::query()->findOrFail($this->ids['grade'])->school_class_id);
            $this->assertSame(1, GradeEntry::query()->where('student_enrollment_id', $entry->id)->count());
            $session = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id,
                'attendance_date' => '2027-04-06', 'recorded_by' => auth()->id(), 'recorded_at' => now()]);
            AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                'student_id' => $entry->student_id, 'status' => 'absent']);
            $report = app(ReportCard::class)->build($entry->school, $entry->schoolYear, $entry);
            $this->assertSame(8.0, $report['rows']->first(fn (array $row): bool => $row['component']->id === $this->ids['component'])['marks'][$this->ids['period']]);
            $this->assertSame($this->ids['opinion'], $report['descriptive']->get($this->ids['period'])->id);
            $this->assertSame(1, $report['sessions']);
            $this->assertSame(0, $report['present']);
            $annual = app(YearEndResults::class)->forClass($entry->schoolClass)['records']->sole();
            $this->assertSame(8.0, $annual['averages'][$this->ids['component']]);
            $this->assertTrue($annual['needsReview']);
            $this->assertSame('aprovado', $annual['confirmed']->result);
            $this->assertSame($this->ids['classes'][0], $annual['confirmed']->school_class_id);
            $this->assertSame($this->ids['publication'], AuditLog::query()->where('action', AttendanceReview::ALLOCATION_PUBLICATION)->sole()->auditable_id);
            $this->assertEquals(['grade' => 8, 'frequency' => 100], ReportCardSnapshot::query()->findOrFail($this->ids['snapshot'])->content);
            $document = IssuedDocument::query()->findOrFail($this->ids['document']);
            $this->assertSame($this->ids['sha'], $document->transcript_sha256);
            $this->assertSame($this->ids['transcript'], $document->transcript_snapshot);
            $this->assertSame($document->id, AuditLog::query()->where('action', AttendanceReview::ALLOCATION_TRANSCRIPT)->sole()->auditable_id);
            $this->assertFalse(app(OfflineClassRoster::class)->enrollmentsOn(SchoolClass::query()->findOrFail($this->ids['classes'][0]), Carbon::parse('2027-04-20'))->whereKey($entry->id)->exists());
        });
        $this->assertSame($declaration, $this->tenant(fn (): array => IssuedDocument::query()->where('kind', 'attendance_declaration')->sole()->toArray()));
        $this->travelTo(Carbon::parse('2027-04-21 10:00:00'));
        // Atualizar a confirmação do segundo fator após avançar o relógio.
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
        $this->put($this->url(), $this->payload($this->ids['classes'][0]))->assertRedirect();
        $this->put($this->url(), $this->payload($this->ids['classes'][0]))->assertRedirect();
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->with(['school', 'schoolYear', 'schoolClass'])->findOrFail($this->ids['entry']);
            $this->assertSame($this->ids['classes'][0], $entry->school_class_id);
            $this->assertSame(2, AuditLog::query()->where('action', AttendanceReview::ALLOCATION_RESULT)->count());
            $this->assertSame(1, AuditLog::query()->where('action', AttendanceReview::ALLOCATION_PUBLICATION)->count());
            $this->assertFalse(app(OfflineClassRoster::class)->enrollmentsOn($entry->schoolClass, Carbon::parse('2027-04-20'))->whereKey($entry->id)->exists());
            $this->assertTrue(app(OfflineClassRoster::class)->enrollmentsOn($entry->schoolClass, Carbon::parse('2027-04-22'))->whereKey($entry->id)->exists());
            $report = app(ReportCard::class)->build($entry->school, $entry->schoolYear, $entry);
            $this->assertSame(1, $report['sessions']);
            $this->assertSame(1, $report['present']);
        });
    }
}
