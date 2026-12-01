<?php

namespace Tests\Feature\Academics;

use App\Academics\ReportCard;
use App\Academics\TranscriptAcademicSources;
use App\Academics\YearEndResults;
use App\Attendance\AttendanceReview;
use App\Attendance\DailyAttendancePath;
use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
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

class AttendanceConsumersTest extends TwoMunicipalityTestCase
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
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2, self::ESCOLA_A1] as $index => $school) {
                $class = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_year_id' => $year->id,
                    'school_id' => $school, 'name' => 'Turma fictícia F22 '.$index, 'stage' => 'Ensino Fundamental',
                    'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 16]);
                $classes[] = $class->id;
            }
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno fictício F22']);
            $entry = StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
                'school_year_id' => $year->id, 'school_id' => self::ESCOLA_A1, 'school_class_id' => $classes[0],
                'started_at' => '2027-04-05', 'status' => 'active']);
            $marks = [];
            foreach ([[$classes[0], '2027-04-01', 'present'], [$classes[0], '2027-04-05', 'present'], [$classes[0], '2027-04-06', 'absent'],
                [$classes[1], '2027-04-07', 'present'], [$classes[2], '2027-04-08', 'present']] as [$classId, $day, $status]) {
                $session = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $classId,
                    'attendance_date' => $day, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
                $marks[$day] = AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                    'student_id' => $student->id, 'status' => $status, 'observation' => 'Observação clínica fictícia reservada'])->id;
            }

            return ['year' => $year->id, 'class' => $classes[0], 'student' => $student->id, 'entry' => $entry->id, 'mark' => $marks['2027-04-06']];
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

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function classUrl(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->ids['class'];
    }

    public function test_f22_fontes_oficiais_por_vinculo_sem_offline_pendente_e_sem_dado_reservado(): void
    {
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->with(['schoolYear', 'schoolClass', 'school'])->findOrFail($this->ids['entry']);
            AttendanceOperation::query()->create([
                'operation_id' => Str::uuid()->toString(), 'school_class_id' => $entry->school_class_id,
                'attendance_date' => '2027-04-07', 'user_id' => $this->auditFixtureUser->id, 'status' => 'review',
                'known_version' => 0, 'declared_at' => now(), 'received_at' => now(), 'result_code' => 'conflict',
                'http_status' => 409, 'review_marks' => [$entry->student_id => ['status' => 'present']],
            ]);
            $report = app(ReportCard::class)->build($entry->school, $entry->schoolYear, $entry);
            $this->assertSame(2, $report['sessions']);
            $this->assertSame(1, $report['present']);
            $this->assertSame(50.0, $report['frequency']);
            $row = app(YearEndResults::class)->forClass($entry->schoolClass)['records']->sole();
            $this->assertSame(50.0, $row['frequency']);
            $history = app(TranscriptAcademicSources::class)->frequency(collect([$entry]));
            $this->assertSame(2, $history['recorded_days']);
            $this->assertSame(50.0, $history['frequency']);
            $marks = app(DailyAttendancePath::class)->localMarks($entry->schoolYear, collect([$entry]), today());
            $this->assertStringNotContainsString('Observação clínica', $marks->toJson());
            $this->assertCount(2, $marks->get($entry->id));
        });
    }

    public function test_f23_correcao_sinaliza_sem_recalcular_e_republicacao_explicita_preserva_vias(): void
    {
        $this->login('school_director');
        $before = $this->tenant(function (): array {
            $class = SchoolClass::query()->findOrFail($this->ids['class']);
            $period = AcademicPeriod::query()->where('school_year_id', $this->ids['year'])->orderBy('number')->firstOrFail();
            $period->update(['closed_at' => now(), 'closed_by' => auth()->id(), 'close_reason' => 'Fechamento fictício F23']);
            $row = app(YearEndResults::class)->forClass($class)['records']->sole();
            $result = StudentFinalResult::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $class->id,
                'student_enrollment_id' => $this->ids['entry'], 'suggested_result' => 'retido', 'result' => 'aprovado',
                'confirmed_by' => auth()->id(), 'confirmed_at' => now(), 'assessment_policy_id' => $row['policy_id'],
                'assessment_input_hash' => $row['input_hash']]);
            $snapshot = ['header' => ['municipality' => 'Município fictício', 'issuer_school' => 'Unidade A', 'student' => 'Aluno fictício F22'],
                'years' => [['year' => 2027, 'stage' => '3º Ano', 'school' => 'Unidade A', 'source' => 'rede', 'frequency' => 50.0,
                    'segments' => [['enrollment_id' => $this->ids['entry']]]]], 'in_progress' => [], 'observations' => ''];
            $doc = IssuedDocument::query()->create(['id' => Str::uuid()->toString(), 'kind' => 'school_transcript',
                'student_id' => $this->ids['student'], 'school_id' => self::ESCOLA_A1, 'enrollment_id' => $this->ids['entry'],
                'verification_code' => 'ABCDEF2345', 'issued_by' => auth()->id(), 'issued_at' => now(),
                'snapshot_student_name' => 'Aluno fictício F22', 'snapshot_school_name' => 'Unidade A',
                'snapshot_municipality_name' => 'Município fictício', 'snapshot_school_year' => 2027,
                'snapshot_stage' => 'Ensino Fundamental', 'transcript_snapshot' => $snapshot,
                'transcript_sha256' => TranscriptFingerprint::fromSnapshot($snapshot)]);

            return ['period' => $period->id, 'result' => $result->only(['result', 'confirmed_at', 'confirmed_by', 'assessment_input_hash']),
                'document' => $doc->id, 'sha' => $doc->transcript_sha256, 'snapshot' => $doc->refresh()->transcript_snapshot];
        });
        $publish = $this->classUrl().'/publicacoes-boletim';
        $this->post($publish, ['periodo' => $before['period'], 'version' => 0])->assertRedirect()->assertSessionHasNoErrors();
        $frozen = $this->tenant(fn (): array => ReportCardPublication::query()->sole()->snapshots()->sole()->content);
        $this->assertEquals(50, $frozen['frequency']);
        $this->get($publish)->assertOk()->assertDontSee('A revisar: frequência diária corrigida');
        $payload = ['data' => '2027-04-06', 'presencas' => [$this->ids['student'] => ['situacao' => 'present']],
            'motivo' => 'Correção fictícia conferida pela direção'];
        $this->post($this->classUrl().'/chamada/corrigir', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->classUrl().'/chamada/corrigir', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->get($publish)->assertOk()->assertSee('A revisar: frequência diária corrigida');
        $this->get($this->classUrl().'/resultado-final')->assertOk()->assertSee('frequência diária corrigida');
        $this->tenant(function () use ($before, $frozen): void {
            $result = StudentFinalResult::query()->sole();
            $this->assertTrue($result->assessment_needs_review);
            $this->assertEquals($before['result'], $result->only(array_keys($before['result'])));
            $this->assertSame($frozen, ReportCardPublication::query()->sole()->snapshots()->sole()->content);
            $doc = IssuedDocument::query()->findOrFail($before['document']);
            $this->assertSame($before['sha'], $doc->transcript_sha256);
            $this->assertSame($before['snapshot'], $doc->transcript_snapshot);
            $this->assertSame($before['sha'], TranscriptFingerprint::fromSnapshot($doc->transcript_snapshot));
            $this->assertSame(1, AuditLog::query()->where('action', AttendanceReview::PUBLICATION)->count());
            $this->assertSame(1, AuditLog::query()->where('action', AttendanceReview::TRANSCRIPT)->count());
            $this->assertSame(1, AuditLog::query()->where('action', 'academic.final_result.attendance_review_required')->count());
            $this->assertSame(5, AttendanceMark::query()->count());
            $this->assertSame('present', AttendanceMark::query()->findOrFail($this->ids['mark'])->status);
        });
        $this->post($publish, ['periodo' => $before['period'], 'version' => 1, 'reason' => 'Reemissão fictícia após conferência da frequência'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($publish)->assertOk()->assertDontSee('A revisar: frequência diária corrigida');
        $this->tenant(function () use ($frozen): void {
            $versions = ReportCardPublication::query()->orderBy('version')->get();
            $this->assertCount(2, $versions);
            $this->assertSame($frozen, $versions[0]->snapshots()->sole()->content);
            $this->assertEquals(100, $versions[1]->snapshots()->sole()->content['frequency']);
            $this->assertTrue(StudentFinalResult::query()->sole()->assessment_needs_review);
        });
    }

    public function test_f23_troca_auditada_de_turma_preserva_frequencia_e_sinaliza_revisao(): void
    {
        $this->login('school_director');
        $this->tenant(function (): void {
            $entry = StudentEnrollment::query()->with(['schoolYear', 'schoolClass', 'school'])->findOrFail($this->ids['entry']);
            $origin = $entry->schoolClass;
            $destination = SchoolClass::query()->where('school_id', $origin->school_id)
                ->where('school_year_id', $origin->school_year_id)->where('id', '<>', $origin->id)->sole();
            // A edição do cadastro mantém o UUID e o evento de auditoria
            // obrigatório de HasSchoolHistory, exatamente como na ficha.
            $entry->update(['school_class_id' => $destination->id]);
            $entry->refresh()->load(['schoolYear', 'schoolClass', 'school']);
            $this->assertSame($this->ids['entry'], $entry->id);
            $this->assertDatabaseHas('audit_logs', ['auditable_type' => StudentEnrollment::class, 'auditable_id' => $entry->id, 'action' => 'updated'], 'tenant');

            // Duas chamadas na mesma data: uma só contribuição, a atual.
            $sameDay = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $destination->id,
                'attendance_date' => '2027-04-05', 'recorded_by' => auth()->id(), 'recorded_at' => now()]);
            AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'attendance_session_id' => $sameDay->id,
                'student_id' => $entry->student_id, 'status' => 'absent']);
            $report = app(ReportCard::class)->build($entry->school, $entry->schoolYear, $entry);
            $this->assertSame(3, $report['sessions']);
            $this->assertSame(1, $report['present']);
            $this->assertSame(33.3, $report['frequency']);
            $row = app(YearEndResults::class)->forClass($destination)['records']->sole();
            $this->assertSame(33.3, $row['frequency']);
            $history = app(TranscriptAcademicSources::class)->frequency(collect([$entry]));
            $this->assertSame(2, $history['recorded_days']);
            $this->assertSame(50.0, $history['frequency']);
            $period = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->firstOrFail();
            $period->update(['closed_at' => now(), 'closed_by' => auth()->id(), 'close_reason' => 'Fechamento fictício F23']);
            $result = StudentFinalResult::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $destination->id,
                'student_enrollment_id' => $entry->id, 'suggested_result' => 'retido', 'result' => 'aprovado',
                'confirmed_by' => auth()->id(), 'confirmed_at' => now(), 'assessment_policy_id' => $row['policy_id'],
                'assessment_input_hash' => $row['input_hash']]);
            $publication = ReportCardPublication::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $destination->id,
                'academic_period_id' => $period->id, 'version' => 1, 'published_by' => auth()->id(), 'published_at' => now()]);
            $snapshot = $publication->snapshots()->create(['id' => Str::uuid()->toString(), 'student_enrollment_id' => $entry->id,
                'content' => ['frequency' => 33.3, 'present' => 1, 'sessions' => 3]]);
            $publication->forceFill(['sealed_at' => now()])->save();
            $frozen = $snapshot->refresh()->content;
            $before = $result->only(['result', 'confirmed_at', 'confirmed_by', 'assessment_input_hash']);

            // Simula a gravação autorizada da marca antiga, sob a mesma
            // transação/lock da chamada, sem ampliar a guarda da rota.
            DB::connection('tenant')->transaction(function () use ($origin, $entry): void {
                SchoolClass::query()->lockForUpdate()->findOrFail($origin->id);
                $mark = AttendanceMark::query()->lockForUpdate()->findOrFail($this->ids['mark']);
                $mark->update(['status' => 'present']);
                app(AttendanceReview::class)->changed($origin, Carbon::parse('2027-04-06'), [$entry->student_id]);
            });
            $this->assertTrue($result->refresh()->assessment_needs_review);
            $this->assertEquals($before, $result->only(array_keys($before)));
            $this->assertSame($frozen, $snapshot->refresh()->content);
            $this->assertSame($publication->id, AuditLog::query()->where('action', AttendanceReview::PUBLICATION)->sole()->auditable_id);
            $this->assertSame(66.7, app(ReportCard::class)->build($entry->school, $entry->schoolYear, $entry)['frequency']);
            $this->assertSame(66.7, app(YearEndResults::class)->forClass($destination)['records']->sole()['frequency']);
            $this->assertSame($history, app(TranscriptAcademicSources::class)->frequency(collect([$entry])));

            // Outro vínculo na turma A reivindica a data da chamada antiga:
            // não a atribuir a dois vínculos, mesmo com trilha de troca.
            $competing = StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $entry->student_id,
                'school_id' => $origin->school_id, 'school_year_id' => $origin->school_year_id, 'school_class_id' => $origin->id,
                'status' => 'completed', 'started_at' => '2027-04-06', 'ended_at' => '2027-04-06']);
            $totals = app(DailyAttendancePath::class)->localTotals($entry->schoolYear, collect([$entry, $competing]), today());
            $this->assertSame(2, $totals->get($entry->id)->total);
            $this->assertSame(1, $totals->get($entry->id)->present);
            $this->assertNull($totals->get($competing->id));
        });
    }

    public function test_f25_uma_e_mil_matriculas_consulta_oficial_em_lote(): void
    {
        $this->tenant(function (): void {
            $year = SchoolYear::query()->findOrFail($this->ids['year']);
            $class = SchoolClass::query()->findOrFail($this->ids['class']);
            $one = StudentEnrollment::query()->whereKey($this->ids['entry'])->get();
            $sessionId = AttendanceMark::query()->findOrFail($this->ids['mark'])->attendance_session_id;
            $students = $entries = $marks = [];
            for ($index = 1; $index < 1000; $index++) {
                $student = Str::uuid()->toString();
                $students[] = ['id' => $student, 'full_name' => 'Aluno fictício escala '.$index, 'created_at' => now(), 'updated_at' => now()];
                $entries[] = ['id' => Str::uuid()->toString(), 'student_id' => $student, 'school_id' => self::ESCOLA_A1,
                    'school_class_id' => $class->id, 'school_year_id' => $year->id, 'status' => 'active',
                    'started_at' => '2027-04-05', 'created_at' => now(), 'updated_at' => now()];
                $marks[] = ['id' => Str::uuid()->toString(), 'student_id' => $student, 'attendance_session_id' => $sessionId,
                    'status' => 'justified', 'created_at' => now(), 'updated_at' => now()];
            }
            $db = DB::connection('tenant');
            foreach (['students' => $students, 'student_enrollments' => $entries, 'attendance_marks' => $marks] as $table => $rows) {
                foreach (array_chunk($rows, 200) as $chunk) {
                    $db->table($table)->insert($chunk);
                }
            }
            $many = StudentEnrollment::query()->where('school_class_id', $class->id)->get();
            $this->assertCount(1000, $many);
            foreach ([$one, $many] as $selected) {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $totals = app(DailyAttendancePath::class)->localTotals($year, $selected, today());
                    $queries = $db->getQueryLog();
                    $this->assertCount(1, $queries);
                    $this->assertCount($selected->count(), $totals);
                    $this->assertSame($selected->count() + 1, $totals->sum('total'));
                    $this->assertSame(1, $totals->sum('present'));
                    $this->assertStringContainsString('"c"."school_id" = "e"."school_id"', $queries[0]['query']);
                    $this->assertStringContainsString('"e"."school_class_id" = "s"."school_class_id"', $queries[0]['query']);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            }
        });
    }
}
