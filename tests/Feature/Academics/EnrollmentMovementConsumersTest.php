<?php

namespace Tests\Feature\Academics;

use App\Academics\EnrollmentRenewal;
use App\Academics\ReportCard;
use App\Academics\SchoolTranscriptBuilder;
use App\Academics\TranscriptAcademicSources;
use App\Academics\YearEndResults;
use App\Attendance\ActiveSearchAlerts;
use App\Attendance\AttendanceReview;
use App\Attendance\AttendanceSummary;
use App\Attendance\DailyAttendancePath;
use App\Attendance\DailyAttendanceReconciliation;
use App\Attendance\MonthlyAttendanceReport;
use App\Attendance\OfflineClassRoster;
use App\Attendance\SistemaPresenca;
use App\Census\CensusReadiness;
use App\Documents\TranscriptFingerprint;
use App\Documents\VerificationCode;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\WaitlistRequest;
use App\Security\Totp;
use App\Services\EnrollmentMovementService;
use App\Students\EnrollmentAdministrativeCorrection;
use App\Students\EnrollmentAdmission;
use App\Students\EnrollmentEligibility;
use App\Tenancy\TenantContext;
use App\Waitlist\WaitlistAdmission;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentMovementConsumersTest extends TwoMunicipalityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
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

    private function login(): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_director', [self::ESCOLA_A1, self::ESCOLA_A2]);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function year(int $number = 2027, string $status = 'active'): SchoolYear
    {
        return SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => $number,
            'start_date' => $number.'-02-01', 'end_date' => $number.'-12-17', 'status' => $status]);
    }

    private function room(SchoolYear $year, string $school, string $name, int $code = 16, string $stage = 'Ensino Fundamental'): SchoolClass
    {
        $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
            'name' => $name, 'stage' => $stage, 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $code]);

        return $class;
    }

    private function person(string $name, string $birth = '2018-05-16'): Student
    {
        return Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $name, 'birth_date' => $birth]);
    }

    private function entry(Student $student, SchoolClass $class, string $start = '2027-02-01'): StudentEnrollment
    {
        return DB::connection('tenant')->transaction(fn (): StudentEnrollment => app(EnrollmentAdmission::class)->create([
            'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => $class->school_id,
            'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id,
            'status' => 'active', 'started_at' => $start,
        ]));
    }

    private function token(StudentEnrollment $entry): StudentEnrollment
    {
        return StudentEnrollment::query()->selectRaw('student_enrollments.*, xmin::text AS row_token')->findOrFail($entry->id);
    }

    private function transfer(StudentEnrollment $source, SchoolClass $destination, string $day): StudentEnrollment
    {
        $entry = $this->token($source);
        app(EnrollmentMovementService::class)->transfer($entry, (string) $entry->row_token, $destination->school_id, $day);
        $next = StudentEnrollment::query()->where('student_id', $source->student_id)->where('school_year_id', $source->school_year_id)
            ->where('status', 'active')->sole();
        $this->assertNull($next->school_class_id);
        $next->update(['school_class_id' => $destination->id]);

        return $next->refresh();
    }

    private function mark(StudentEnrollment $entry, SchoolClass $class, string $day, string $status): void
    {
        $session = AttendanceSession::query()->firstOrCreate(['school_class_id' => $class->id, 'attendance_date' => $day],
            ['id' => (string) Str::uuid(), 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
        AttendanceMark::query()->create(['id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
            'student_id' => $entry->student_id, 'status' => $status]);
    }

    private function grade(StudentEnrollment $entry, float $value): GradeEntry
    {
        return GradeEntry::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $entry->school_class_id,
            'student_enrollment_id' => $entry->id, 'academic_period_id' => AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->firstOrFail()->id,
            'curricular_component_id' => CurricularComponent::query()->where('active', true)->firstOrFail()->id,
            'grade' => $value, 'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id]);
    }

    private function consolidate(Collection $classes, SchoolYear $year, string $from, string $until): array
    {
        return app(DailyAttendanceReconciliation::class)->forClasses($classes, $year, Carbon::parse($from), Carbon::parse($until), today(), true);
    }

    private function documentHashes(string $studentId): array
    {
        $db = DB::connection('tenant');
        $documents = $db->table('issued_documents')->where('student_id', $studentId)->orderBy('id')->get();
        foreach (IssuedDocument::query()->where('student_id', $studentId)->where('kind', 'school_transcript')->get() as $document) {
            $this->assertSame($document->transcript_sha256, TranscriptFingerprint::fromSnapshot($document->transcript_snapshot));
        }
        $snapshots = $db->table('report_card_snapshots as snap')->join('student_enrollments as e', 'e.id', '=', 'snap.student_enrollment_id')
            ->where('e.student_id', $studentId)->orderBy('snap.id')->get(['snap.*']);

        return [
            'declarations_and_transcripts' => hash('sha256', $documents->toJson(JSON_THROW_ON_ERROR)),
            'published_report_cards' => hash('sha256', $snapshots->toJson(JSON_THROW_ON_ERROR)),
            'count' => [$documents->count(), $snapshots->count()],
        ];
    }

    /** Vias preexistentes sintéticas, inclusive SHA semântico do histórico. */
    private function freeze(StudentEnrollment $entry): void
    {
        $student = $entry->student;
        $common = ['student_id' => $student->id, 'school_id' => $entry->school_id, 'enrollment_id' => $entry->id,
            'issued_by' => $this->auditFixtureUser->id, 'issued_at' => now(),
            'snapshot_student_name' => $student->full_name, 'snapshot_school_name' => $entry->school->name,
            'snapshot_municipality_name' => 'Monte Sereno fictício', 'snapshot_school_year' => $entry->schoolYear->year,
            'snapshot_stage' => $entry->schoolClass->stage, 'snapshot_class_name' => $entry->schoolClass->name, 'snapshot_shift' => 'Manhã'];
        IssuedDocument::query()->create([...$common, 'id' => (string) Str::uuid(), 'kind' => 'enrollment_declaration',
            'verification_code' => VerificationCode::generate()]);
        $snapshot = ['header' => ['municipality' => 'Monte Sereno fictício', 'issuer_school' => $entry->school->name, 'student' => $student->full_name],
            'years' => [['year' => $entry->schoolYear->year, 'stage' => '3º Ano', 'school' => $entry->school->name, 'source' => 'rede',
                'frequency' => 100.0, 'segments' => [['enrollment_id' => $entry->id]]]], 'in_progress' => [], 'observations' => ''];
        IssuedDocument::query()->create([...$common, 'id' => (string) Str::uuid(), 'kind' => 'school_transcript',
            'verification_code' => VerificationCode::generate(), 'transcript_snapshot' => $snapshot,
            'transcript_sha256' => TranscriptFingerprint::fromSnapshot($snapshot)]);
        $period = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->firstOrFail();
        // O teste de publicação real permanece em GradesAndReportCardTest e
        // AttendanceConsumersTest. Aqui a via já selada é a entrada do movimento.
        if ($period->closed_at === null) {
            $period->update(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício']);
        }
        $publication = ReportCardPublication::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $entry->school_class_id,
            'academic_period_id' => $period->id, 'version' => 1, 'published_by' => $this->auditFixtureUser->id, 'published_at' => now()]);
        $publication->snapshots()->create(['id' => (string) Str::uuid(), 'student_enrollment_id' => $entry->id,
            'content' => ['frequency' => 100, 'present' => 1, 'sessions' => 1]]);
        $publication->forceFill(['sealed_at' => now()])->save();
    }

    public function test_m28_m29_ida_volta_a_b_a_fronteira_e_fontes_dos_tres_vinculos(): void
    {
        $this->login();
        $this->tenant(function (): void {
            $year = $this->year();
            $a = $this->room($year, self::ESCOLA_A1, '3º Ano Aurora');
            $b = $this->room($year, self::ESCOLA_A2, '3º Ano Horizonte');
            $c = $this->room($year, self::ESCOLA_A1, '3º Ano Aurora retorno');
            $student = $this->person('Aluno fictício percurso');
            $first = $this->entry($student, $a);
            $g1 = $this->grade($first, 7);
            $this->mark($first, $a, '2027-02-02', 'present');
            $this->mark($first, $a, '2027-02-08', 'absent');
            $second = $this->transfer($first, $b, '2027-02-08');
            $g2 = $this->grade($second, 8);
            $this->mark($second, $b, '2027-02-08', 'present');
            $this->mark($second, $b, '2027-02-09', 'absent');
            $this->mark($second, $b, '2027-02-15', 'present');
            $third = $this->transfer($second, $c, '2027-02-15');
            $g3 = $this->grade($third, 9);
            $this->mark($third, $c, '2027-02-16', 'present');
            $entries = collect([$first->refresh(), $second->refresh(), $third->refresh()]);
            $this->assertSame(['transferred', 'transferred', 'active'], $entries->pluck('status')->all());
            $this->assertSame(2, DB::connection('tenant')->table('enrollment_transfer_links')->whereIn('source_enrollment_id', $entries->pluck('id'))->count());
            $this->assertSame(6, AttendanceMark::query()->where('student_id', $student->id)->count());

            $report = app(ReportCard::class)->build($third->school, $year, $third);
            $this->assertCount(2, $report['internalTransfers']);
            $this->assertSame(5, $report['sessions'] + $report['internalTransfers']->sum('data.sessions'));
            $this->assertSame(4, $report['present'] + $report['internalTransfers']->sum('data.present'));
            $this->assertEquals(80.0, 100 * ($report['present'] + $report['internalTransfers']->sum('data.present')) / ($report['sessions'] + $report['internalTransfers']->sum('data.sessions')));
            foreach ([[$first, $a, $g1, 100.0], [$second, $b, $g2, 66.7], [$third, $c, $g3, 100.0]] as [$entry, $class, $grade, $frequency]) {
                $row = app(YearEndResults::class)->forClass($class)['records']->sole();
                $this->assertSame($entry->id, $row['enrollment']->id);
                $this->assertSame($frequency, $row['frequency']);
                $this->assertEquals((float) $grade->grade, $row['averages'][$grade->curricular_component_id]);
            }
            $reports = $this->consolidate(collect([$a, $b, $c]), $year, '2027-02-01', '2027-02-28');
            $total = DailyAttendanceReconciliation::aggregate($reports);
            $this->assertSame([4, 1, 0, 5], [$total['present'], $total['absent'], $total['justified'], $total['marks']]);
            $this->assertEquals(80, $total['frequency']);
            $boundary = $reports[$a->id]['links'][$first->id]['days']['2027-02-08'];
            $this->assertFalse($boundary['expected']);
            $this->assertFalse($boundary['registered']);
            $this->assertFalse($boundary['review']);
            $this->assertNull($boundary['mark']);
            $this->assertNotSame('uncertain', $boundary['state']);
            $this->assertFalse($reports[$a->id]['links'][$first->id]['window_uncertain']);
            $this->assertSame(0, $reports[$a->id]['totals']['uncertain_links']);
            $this->assertSame('present', $reports[$b->id]['links'][$second->id]['days']['2027-02-08']['mark']);
            $this->assertSame('present', $reports[$b->id]['links'][$second->id]['days']['2027-02-15']['mark']);
            $this->assertSame(0, collect($reports[$a->id]['days'])->firstWhere('date', '2027-02-08')['roster']);
            $this->assertFalse(collect($reports[$a->id]['days'])->firstWhere('date', '2027-02-08')['incomplete']);
            $this->assertSame(1, app(MonthlyAttendanceReport::class)->forClass($a, Carbon::parse('2027-02-01'))['students']->sole()['totals']['present']);
            $this->assertSame(0, app(MonthlyAttendanceReport::class)->forClass($a, Carbon::parse('2027-02-01'))['students']->sole()['totals']['absent']);
            $summary = app(AttendanceSummary::class);
            $this->assertSame(1, $summary->forStudents($a, collect([$student->id]), Carbon::parse('2027-02-28'))[$student->id]['sessions']);
            $this->assertSame(100, $summary->alertsForSchool($third->school, $year, collect([$student->id]), today())[$student->id]['year_percentage']);
            // Mesmo recorte de uma escola isolada, sem precisar selecionar a outra.
            $local = $this->consolidate(collect([$a]), $year, '2027-02-01', '2027-02-28');
            $this->assertSame(1, $local[$a->id]['totals']['marks']);
            $path = app(DailyAttendancePath::class)->forConference(auth()->user(), $this->municipioA, $third->school, $c, $year, collect([$third->id]));
            $this->assertEquals(['state' => 'complete', 'present' => 4, 'marks' => 5, 'origin_present' => 3, 'origin_marks' => 4, 'percentage' => 80], $path[$third->id]);
            $this->assertStringNotContainsString($first->id, json_encode($path, JSON_THROW_ON_ERROR));

            $alerts = app(ActiveSearchAlerts::class);
            $annual = $alerts->summaries($third->school, $year, $alerts->enrollments($third->school, $year, $c->id), today())[$third->id]['annual'];
            $this->assertSame(5, $annual['marks']);
            $this->assertSame(4, $annual['present']);
            $this->assertEquals(80, $annual['frequency']);
            $this->assertFalse($annual['pending']);
            $this->assertFalse($annual['legal_trigger']);
            $presence = app(SistemaPresenca::class)->para([self::ESCOLA_A1, self::ESCOLA_A2], $year, 1, $student->id);
            $lines = $presence->flatten(1);
            $this->assertCount(2, $lines);
            $this->assertSame(5, $lines->sum('meses.2.aulas'));
            $this->assertSame(4, $lines->sum('meses.2.presencas'));
            $this->assertSame(100, $presence->get(self::ESCOLA_A1)[0]['meses'][2]['percentual']);
            $this->assertSame(66, $presence->get(self::ESCOLA_A2)[0]['meses'][2]['percentual']);
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2] as $school) {
                $this->assertFalse($presence->get($school)[0]['meses'][2]['pendente']);
                $this->assertNotSame(SistemaPresenca::PENDENTE, $presence->get($school)[0]['situacao']);
                $this->assertSame($presence->get($school), app(SistemaPresenca::class)->para([$school], $year, 1, $student->id)->get($school));
            }
            $history = app(SchoolTranscriptBuilder::class)->forStudent($student, $this->municipioA);
            $this->assertSame($entries->pluck('id')->all(), array_column($history['previewYears'][0]['segments'], 'enrollment_id'));
            // Todos os consumidores seguem a regra vigente do histórico:
            // prevalece a marca do destino no elo comprovado.
            $frequency = app(TranscriptAcademicSources::class)->frequency($entries);
            $this->assertSame(5, $frequency['recorded_days']);
            $this->assertSame(4, $frequency['present_days']);
            $this->assertSame(80.0, $frequency['frequency']);
            $this->assertSame(1, app(CensusReadiness::class)->forNetwork(null, $year->id, true)['rows']->where('student_id', $student->id)->count());
            $this->assertSame(0, app(EnrollmentEligibility::class)->issueCounts(null, $year->id)['regular_overlap']);
        });
    }

    public function test_m29_troca_seguida_de_transferencia_preserva_fontes_revisao_e_vias(): void
    {
        $this->login();
        $ids = $this->tenant(function (): array {
            $year = $this->year();
            $a = $this->room($year, self::ESCOLA_A1, '3º Ano A');
            $b = $this->room($year, self::ESCOLA_A1, '3º Ano B');
            $c = $this->room($year, self::ESCOLA_A2, '3º Ano Horizonte');
            $student = $this->person('Aluno fictício troca e transferência');
            $entry = $this->entry($student, $a);
            $grade = $this->grade($entry, 8);
            $this->mark($entry, $a, '2027-02-03', 'present');
            $annual = app(YearEndResults::class)->forClass($a)['records']->sole();
            $result = StudentFinalResult::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $a->id,
                'student_enrollment_id' => $entry->id, 'suggested_result' => 'cursando', 'result' => 'aprovado',
                'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
                'assessment_policy_id' => $annual['policy_id'], 'assessment_input_hash' => $annual['input_hash']]);
            $this->freeze($entry);

            return ['student' => $student->id, 'entry' => $entry->id, 'a' => $a->id, 'b' => $b->id, 'c' => $c->id,
                'grade' => $grade->id, 'result' => $result->id, 'hash' => $this->documentHashes($student->id)];
        });
        $this->assertSame([2, 1], $ids['hash']['count']);
        $payload = $this->tenant(function () use ($ids): array {
            $db = DB::connection('tenant');

            return ['full_name' => 'Aluno fictício troca e transferência', 'enrollment_id' => $ids['entry'], 'school_class_id' => $ids['b'],
                'versao' => $db->table('students')->where('id', $ids['student'])->selectRaw('xmin::text AS version')->first()->version,
                'versao_matricula' => $db->table('student_enrollments')->where('id', $ids['entry'])->selectRaw('xmin::text AS version')->first()->version];
        });
        $this->put('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$ids['student'], $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($ids): void {
            $entry = StudentEnrollment::query()->findOrFail($ids['entry']);
            $this->assertSame($ids['b'], $entry->school_class_id);
            $row = app(YearEndResults::class)->forClass($entry->schoolClass)['records']->sole();
            $this->assertTrue($row['needsReview']);
            $this->assertSame('aprovado', $row['confirmed']->result);
            $this->assertSame($ids['hash'], $this->documentHashes($entry->student_id));
            $this->assertSame($ids['a'], GradeEntry::query()->findOrFail($ids['grade'])->school_class_id);
            $this->assertSame(1, AuditLog::query()->where('action', AttendanceReview::ALLOCATION_RESULT)->where('auditable_id', $ids['result'])->count());
            $this->mark($entry, $entry->schoolClass, '2027-04-19', 'present');
            $next = $this->transfer($entry, SchoolClass::query()->findOrFail($ids['c']), '2027-04-19');
            $report = app(ReportCard::class)->build($next->school, $next->schoolYear, $next);
            $origin = $report['internalTransfers']->sole()['data'];
            $this->assertSame(2, $origin['sessions']);
            $this->assertSame(100.0, $origin['frequency']);
            $grade = GradeEntry::query()->findOrFail($ids['grade']);
            $this->assertSame(8.0, $origin['rows']->first(fn (array $r): bool => $r['component']->id === $grade->curricular_component_id)['mean']);
            $this->assertSame('aprovado', StudentFinalResult::query()->findOrFail($ids['result'])->result);
            $this->assertSame($ids['hash'], $this->documentHashes($entry->student_id));
        });
    }

    public function test_m20_m21_retorno_e_obito_corrigido_sem_marcas_nem_alerta_no_intervalo(): void
    {
        $this->tenant(function (): void {
            $year = $this->year();
            $classes = collect();
            foreach (['left_network', 'deceased'] as $status) {
                $class = $this->room($year, self::ESCOLA_A1, '3º Ano retornos '.$status);
                $classes->push($class);
                $student = $this->person('Aluno fictício '.$status);
                $old = $this->entry($student, $class);
                $this->mark($old, $class, '2027-02-03', 'present');
                $this->freeze($old);
                $hash = $this->documentHashes($student->id);
                $locked = $this->token($old);
                app(EnrollmentMovementService::class)->end($locked, (string) $locked->row_token, $status, '2027-02-05', null);
                $this->assertSame($hash, $this->documentHashes($student->id));
                if ($status === 'deceased') {
                    $locked = $this->token($old);
                    app(EnrollmentAdministrativeCorrection::class)->correctDeath($locked, (string) $locked->row_token, 'Erro administrativo fictício conferido', $this->auditFixtureUser->id);
                    $this->assertSame($hash, $this->documentHashes($student->id));
                }
                $new = app(EnrollmentAdmission::class)->existing($student->id, $class->school_id, $year->id, '2027-02-15', (string) Str::uuid());
                $new->update(['school_class_id' => $class->id]);
                $this->assertNotSame($old->id, $new->id);
                $this->assertSame($hash, $this->documentHashes($student->id));
                // Marca legada indevida no intervalo não é fonte do retorno.
                $this->mark($old, $class, '2027-02-10', 'absent');
                $this->mark($new, $class, '2027-02-16', 'present');
                $this->assertSame(0, app(OfflineClassRoster::class)->enrollmentsOn($class, Carbon::parse('2027-02-10'))->where('student_id', $student->id)->count());
                $this->assertSame(1, app(OfflineClassRoster::class)->enrollmentsOn($class, Carbon::parse('2027-02-16'))->where('student_id', $student->id)->count());
                $this->assertSame(100.0, app(ReportCard::class)->build($new->school, $year, $new)['frequency']);
                $summary = app(MonthlyAttendanceReport::class)->forClass($class, Carbon::parse('2027-02-01'))['students']->firstWhere('id', $student->id);
                $this->assertSame(['present' => 2, 'absent' => 0, 'justified' => 0], $summary['totals']);
                $alerts = app(ActiveSearchAlerts::class);
                $targets = $alerts->enrollments($new->school, $year, $class->id)->where('id', $new->id);
                $alert = $alerts->summaries($new->school, $year, $targets, today())[$new->id];
                $this->assertSame(0, $alert['absences']);
                $this->assertSame(0, $alert['annual']['absent']);
                $this->assertFalse($alert['pedagogical_alert']);
                $this->assertFalse($alert['legal_trigger']);
                $this->assertSame(2, app(SistemaPresenca::class)->para([$class->school_id], $year, 1, $student->id)->get($class->school_id)[0]['meses'][2]['aulas']);
            }
            $reports = $this->consolidate($classes, $year, '2027-02-01', '2027-02-28');
            $this->assertSame(4, DailyAttendanceReconciliation::aggregate($reports)['marks']);
            $this->assertSame(0, DailyAttendanceReconciliation::aggregate($reports)['absent']);
        });
    }

    public function test_m11_m23_rematricula_e_fila_uma_vez_no_ano_destino(): void
    {
        $this->travelTo(Carbon::parse('2027-12-18 10:00:00'));
        $this->tenant(function (): void {
            $year = $this->year();
            $next = $this->year(2028, 'planned');
            $source = $this->room($year, self::ESCOLA_A1, '3º Ano');
            $destination = $this->room($next, self::ESCOLA_A1, '4º Ano', 17);
            $nursery = $this->room($next, self::ESCOLA_A1, 'Pré I', 2, 'Educação Infantil');
            $person = $this->person('Aluno fictício renovado');
            $entry = $this->entry($person, $source);
            $this->grade($entry, 8);
            $this->mark($entry, $source, '2027-02-03', 'present');
            $row = app(YearEndResults::class)->forClass($source)['records']->sole();
            StudentFinalResult::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $source->id,
                'student_enrollment_id' => $entry->id, 'suggested_result' => 'aprovado', 'result' => 'aprovado',
                'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
                'assessment_policy_id' => $row['policy_id'], 'assessment_input_hash' => $row['input_hash']]);
            $this->freeze($entry);
            ClassYearClosure::query()->findOrFail($source->id)->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício'])->save();
            $hash = $this->documentHashes($person->id);
            $renewal = app(EnrollmentRenewal::class);
            $operation = (string) Str::uuid();
            $this->assertSame(1, $renewal->renew($source, [$entry->id => $destination->id], $next->id, [self::ESCOLA_A1], null, $operation)['renewed']);
            $this->assertSame(0, $renewal->renew($source, [$entry->id => $destination->id], $next->id, [self::ESCOLA_A1], null, $operation)['renewed']);
            $this->assertSame($hash, $this->documentHashes($person->id));
            $child = $this->person('Criança fictícia da fila', '2023-10-01');
            $request = WaitlistRequest::query()->create(['id' => (string) Str::uuid(), 'protocol' => 'FICTICIO23',
                'child_name' => $child->full_name, 'birth_date' => $child->birth_date->toDateString(), 'guardian_name' => 'Responsável fictício',
                'guardian_phone' => '11987654321', 'postal_code' => '01001-000', 'address_street' => 'Rua fictícia',
                'address_number' => '10', 'address_district' => 'Bairro fictício', 'address_city' => 'Monte Sereno', 'address_state' => 'SP',
                'intake_year' => 2028, 'cutoff_date' => '2028-03-31', 'stage' => 'pre_1', 'desired_shift' => 'manha',
                'priority_criteria' => [], 'priority_count' => 0, 'status' => 'convocado', 'requested_at' => now(), 'created_by' => $this->auditFixtureUser->id]);
            $request->preferences()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'preference_order' => 1]);
            $operation = (string) Str::uuid();
            $waitlist = app(WaitlistAdmission::class);
            $attend = fn (): array => $waitlist->attend($request->id, $nursery->id, '2028-02-01', 'other', $child->id,
                $operation, $this->auditFixtureUser->id, fn (School $school): bool => $school->id === self::ESCOLA_A1);
            $this->assertFalse($attend()['replayed']);
            $this->assertTrue($attend()['replayed']);
            $this->assertSame($operation, $request->refresh()->enrollment_id);

            $this->travelTo(Carbon::parse('2028-02-04 10:00:00'));
            foreach ([[$person, $destination], [$child, $nursery]] as [$student, $room]) {
                $links = app(OfflineClassRoster::class)->enrollmentsOn($room, Carbon::parse('2028-02-02'))->get();
                $this->assertCount(1, $links);
                $this->assertSame($student->id, $links->sole()->student_id);
                $this->mark($links->sole(), $room, '2028-02-02', 'present');
            }
            $reports = $this->consolidate(collect([$destination, $nursery]), $next, '2028-02-01', '2028-02-04');
            $this->assertSame(2, DailyAttendanceReconciliation::aggregate($reports)['marks']);
            $this->assertSame(2, app(CensusReadiness::class)->forNetwork(null, $next->id, true)['totals']['enrollments']);
            $this->assertSame($hash, $this->documentHashes($person->id));
        });
    }

    public function test_m32_uma_e_mil_matriculas_sem_n_mais_um_nas_projecoes_tocadas(): void
    {
        $this->tenant(function (): void {
            $year = $this->year();
            $class = $this->room($year, self::ESCOLA_A1, '3º Ano escala');
            $entry = $this->entry($this->person('Aluno fictício escala inicial'), $class);
            $this->mark($entry, $class, '2027-02-03', 'present');
            $session = AttendanceSession::query()->where('school_class_id', $class->id)->sole();
            $db = DB::connection('tenant');
            $counts = [];
            foreach ([1, 1000] as $size) {
                if ($size === 1000) {
                    $students = $entries = $marks = [];
                    for ($i = 1; $i < $size; $i++) {
                        $id = (string) Str::uuid();
                        $students[] = ['id' => $id, 'full_name' => 'Aluno escala fictício '.$i, 'birth_date' => '2018-05-16', 'created_at' => now(), 'updated_at' => now()];
                        $entries[] = ['id' => (string) Str::uuid(), 'student_id' => $id, 'school_id' => $class->school_id,
                            'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'active',
                            'started_at' => '2027-02-01', 'created_at' => now(), 'updated_at' => now()];
                        $marks[] = ['id' => (string) Str::uuid(), 'student_id' => $id, 'attendance_session_id' => $session->id,
                            'status' => 'present', 'created_at' => now(), 'updated_at' => now()];
                    }
                    foreach (['students' => $students, 'student_enrollments' => $entries, 'attendance_marks' => $marks] as $table => $rows) {
                        foreach (array_chunk($rows, 200) as $chunk) {
                            $db->table($table)->insert($chunk);
                        }
                    }
                }
                $links = StudentEnrollment::query()->where('school_class_id', $class->id)->get();
                $this->assertCount($size, $links);
                $class->load('schoolYear');
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $marks = app(DailyAttendancePath::class)->localTotals($year, $links, today());
                    $this->assertSame($size, $marks->sum('total'));
                    $counts[$size]['local'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $reports = $this->consolidate(collect([$class]), $year, '2027-02-01', '2027-02-28');
                    $this->assertSame($size, DailyAttendanceReconciliation::aggregate($reports)['marks']);
                    $counts[$size]['consolidated'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $records = app(YearEndResults::class)->forClass($class)['records'];
                    $this->assertCount($size, $records);
                    $this->assertTrue($records->every(fn (array $row): bool => $row['frequency'] === 100.0));
                    $counts[$size]['year_end'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $monthly = app(MonthlyAttendanceReport::class)->forClass($class, Carbon::parse('2027-02-01'));
                    $this->assertCount($size, $monthly['students']);
                    $this->assertSame($size, $monthly['students']->sum('totals.present'));
                    $counts[$size]['monthly'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $presence = app(SistemaPresenca::class)->para([$class->school_id], $year, 1)->get($class->school_id);
                    $this->assertCount($size, $presence);
                    $this->assertSame($size, collect($presence)->sum('meses.2.aulas'));
                    $counts[$size]['presence'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $summary = app(AttendanceSummary::class)->forStudents($class, $links->pluck('student_id'), Carbon::parse('2027-02-28'));
                    $this->assertCount($size, $summary);
                    $this->assertSame($size, collect($summary)->sum('sessions'));
                    $counts[$size]['summary'] = count($db->getQueryLog());
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            }
            $this->assertSame(1, $counts[1]['local']);
            $this->assertLessThanOrEqual(8, $counts[1]['consolidated']);
            $this->assertSame($counts[1], $counts[1000]);
        });
    }
}
