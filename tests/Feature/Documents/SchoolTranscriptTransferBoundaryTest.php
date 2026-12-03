<?php

namespace Tests\Feature\Documents;

use App\Academics\TranscriptAcademicSources;
use App\Attendance\AttendanceReview;
use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\IssuedDocument;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolTranscriptTransferBoundaryTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $studentId;

    private string $currentEnrollmentId;

    private string $closedEnrollmentId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-08-15 15:00:00'));
        [$this->studentId, $this->currentEnrollmentId, $this->closedEnrollmentId] =
            $this->tenant(function (): array {
                $student = Student::query()->create([
                    'id' => (string) Str::uuid(), 'full_name' => 'Ana Fictícia da Silva',
                    'birth_date' => '2016-03-10', 'birthplace_city' => 'Cidade Inventada',
                    'birthplace_state' => 'SP', 'ra' => '987654321-1/SP',
                ]);
                $oldYear = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2026,
                    'start_date' => '2026-02-01', 'end_date' => '2026-12-16', 'status' => 'active',
                ]);
                $oldClass = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $oldYear->id,
                    'name' => '3º ano A', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $oldClass->id, 'inep_stage_code' => 16]);
                $past = StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $oldYear->id,
                    'school_class_id' => $oldClass->id, 'status' => 'completed',
                ]);
                $currentYear = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2027,
                    'start_date' => '2027-02-01', 'end_date' => '2027-12-16', 'status' => 'active',
                ]);
                $currentClass = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $currentYear->id, 'name' => '4º ano A',
                    'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                    'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $currentClass->id, 'inep_stage_code' => 17]);
                $current = StudentEnrollment::query()->create([
                    'id' => (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $currentYear->id,
                    'school_class_id' => $currentClass->id, 'status' => 'active',
                ]);
                $component = CurricularComponent::query()->where('code', 'matematica')->sole();
                $this->matrix($oldYear->id, 16, $component, 200);
                $this->matrix($currentYear->id, 17, $component, 200);
                $periods = AcademicPeriod::query()->where('school_year_id', $oldYear->id)
                    ->orderBy('number')->limit(2)->get();
                foreach ($periods as $index => $period) {
                    GradeEntry::query()->create([
                        'id' => (string) Str::uuid(), 'school_class_id' => $oldClass->id,
                        'student_enrollment_id' => $past->id,
                        'academic_period_id' => $period->id,
                        'curricular_component_id' => $component->id,
                        'grade' => $index === 0 ? '7.0' : '9.0',
                        'recorded_by' => $this->auditFixtureUser->id,
                        'updated_by' => $this->auditFixtureUser->id,
                    ]);
                }
                foreach (AcademicPeriod::query()->where('school_year_id', $oldYear->id)->get() as $period) {
                    $period->forceFill([
                        'closed_at' => '2026-12-16 18:00:00',
                        'closed_by' => $this->auditFixtureUser->id,
                        'close_reason' => 'Fechamento fictício do período.',
                    ])->save();
                }
                StudentFinalResult::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $oldClass->id,
                    'student_enrollment_id' => $past->id, 'suggested_result' => 'aprovado',
                    'result' => 'aprovado', 'confirmed_by' => $this->auditFixtureUser->id,
                    'confirmed_at' => '2026-12-17 09:00:00',
                ]);
                ClassYearClosure::query()->findOrFail($oldClass->id)->forceFill([
                    'closed_at' => '2026-12-17 11:00:00',
                    'closed_by' => $this->auditFixtureUser->id,
                    'close_reason' => 'Fechamento fictício após conferência anual.',
                ])->save();
                foreach ([1, 2, 3] as $number) {
                    $session = AttendanceSession::query()->create([
                        'id' => (string) Str::uuid(), 'school_class_id' => $oldClass->id,
                        'attendance_date' => '2026-10-0'.$number,
                        'recorded_at' => '2026-10-0'.$number.' 09:00:00',
                        'recorded_by' => $this->auditFixtureUser->id,
                    ]);
                    AttendanceMark::query()->create([
                        'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                        'student_id' => $student->id,
                        'status' => $number === 3 ? 'absent' : 'present',
                    ]);
                }

                return [$student->id, $current->id, $past->id];
            });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function matrix(string $yearId, int $code, CurricularComponent $component, int $hours, int $version = 1): CurriculumMatrix
    {
        return CurriculumMatrix::query()->create([
            'id' => Str::uuid()->toString(), 'school_year_id' => $yearId, 'inep_stage_code' => $code,
            'version' => $version, 'components' => [['component_id' => $component->id, 'name' => $component->name, 'hours' => $hours]],
            'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            'reason' => $version > 1 ? 'Revisão fictícia da matriz.' : null,
        ]);
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function url(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/alunos/'.$this->studentId.'/historico-escolar';
    }

    private function transferCurrent(bool $linked): string
    {
        return $this->tenant(function () use ($linked): string {
            $origin = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $origin->update(['started_at' => '2027-02-01', 'ended_at' => '2027-06-01', 'status' => 'transferred']);
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $origin->school_class_id,
                'student_enrollment_id' => $origin->id, 'suggested_result' => 'aprovado',
                'result' => 'aprovado', 'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now()->subDay(),
            ]);
            ClassYearClosure::query()->findOrFail($origin->school_class_id)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício de origem.',
            ])->save();
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A2, 'school_year_id' => $origin->school_year_id,
                'name' => 'Destino fictício', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 17]);
            $destination = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $origin->student_id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $origin->school_year_id, 'school_class_id' => $class->id,
                'started_at' => '2027-06-01', 'status' => 'active',
            ]);
            if ($linked) {
                DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                    'source_enrollment_id' => $origin->id, 'destination_enrollment_id' => $destination->id,
                    'transfer_date' => '2027-06-01',
                ]);
            }

            return $destination->id;
        });
    }

    private function closedTransfer(string $side): string
    {
        $destination = $this->transferCurrent(true);
        $this->tenant(function () use ($destination, $side): void {
            $entry = StudentEnrollment::query()->findOrFail($destination);
            $origin = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $originClosure = ClassYearClosure::query()->findOrFail($origin->school_class_id);
            $originClosure->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();
            $periods = AcademicPeriod::query()->where('school_year_id', $entry->school_year_id)->orderBy('number')->get();
            foreach ([$origin, $entry] as $index => $segment) {
                GradeEntry::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $segment->school_class_id,
                    'student_enrollment_id' => $segment->id, 'academic_period_id' => $periods[$index + 1]->id,
                    'curricular_component_id' => $component->id, 'grade' => '7.0',
                    'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
                ]);
            }
            foreach ([[$origin, '2027-05-31', 'present'],
                [$side === 'origin' ? $origin : $entry, '2027-06-01', $side === 'origin' ? 'absent' : 'present'],
                [$entry, '2027-06-02', 'justified'],
                [$origin, '2027-06-03', 'absent'], [$entry, '2027-05-30', 'absent']] as [$segment, $date, $status]) {
                $session = AttendanceSession::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $segment->school_class_id,
                    'attendance_date' => $date, 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                ]);
                AttendanceMark::query()->create([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                    'student_id' => $segment->student_id, 'status' => $status,
                ]);
            }
            StudentFinalResult::query()->where('student_enrollment_id', $origin->id)->update(['assessment_needs_review' => false]);
            $originClosure->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício de origem.'])->save();
            foreach ($periods as $period) {
                $period->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do período.'])->save();
            }
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $entry->school_class_id,
                'student_enrollment_id' => $entry->id, 'suggested_result' => 'retido',
                'result' => 'retido', 'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
            ]);
            ClassYearClosure::query()->findOrFail($entry->school_class_id)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do destino.',
            ])->save();
        });

        return $destination;
    }

    public static function singleBoundarySides(): array
    {
        return [
            'somente origem' => ['origin', 1, 33.3],
            'somente destino' => ['destination', 2, 66.7],
        ];
    }

    #[DataProvider('singleBoundarySides')]
    public function test_388_marca_unica_preserva_janela_e_permite_emissao(string $side, int $present, float $percentage): void
    {
        $destination = $this->closedTransfer($side);
        $this->login('school_director', [self::ESCOLA_A2]);
        $url = $this->url(self::ESCOLA_A2);
        $data = $this->get($url)->assertOk()->viewData('data');
        $this->assertSame([], $data['warnings']);
        $row = collect($data['years'])->firstWhere('year', 2027);
        $this->assertSame([$this->currentEnrollmentId, $destination], array_column($row['segments'], 'enrollment_id'));
        $this->assertSame(3, $row['frequency_source']['recorded_days']);
        $this->assertSame($present, $row['frequency_source']['present_days']);
        $this->assertSame($percentage, $row['frequency']);
        $response = $this->post($url.'/emitir', ['operation_id' => Str::uuid()->toString()])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($response->headers->get('Location'))->assertOk();
        $this->tenant(function () use ($percentage): void {
            $document = IssuedDocument::query()->where('kind', 'school_transcript')->sole();
            $this->assertSame($percentage, collect($document->transcript_snapshot['years'])->firstWhere('year', 2027)['frequency']);
            $this->assertSame($document->transcript_sha256, TranscriptFingerprint::fromSnapshot($document->transcript_snapshot));
        });
    }

    public function test_388_dupla_fronteira_reusa_pendencia_e_preserva_via_emitida(): void
    {
        $destination = $this->closedTransfer('destination');
        $this->login('school_director', [self::ESCOLA_A2]);
        $url = $this->url(self::ESCOLA_A2);
        $issued = $this->post($url.'/emitir', ['operation_id' => Str::uuid()->toString()])->assertRedirect()->assertSessionHasNoErrors();
        $before = $this->tenant(function (): array {
            $document = IssuedDocument::query()->where('kind', 'school_transcript')->sole();
            $origin = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId);
            $closure = ClassYearClosure::query()->findOrFail($origin->school_class_id);
            $closure->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();
            $session = AttendanceSession::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $origin->school_class_id,
                'attendance_date' => '2027-06-01', 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
            ]);
            // Simula a evidência legada conflitante, sem alterar a via emitida.
            AttendanceMark::query()->create([
                'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                'student_id' => $origin->student_id, 'status' => 'absent',
            ]);
            $closure->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício de origem.'])->save();

            return ['id' => $document->id, 'sha' => $document->transcript_sha256, 'snapshot' => $document->transcript_snapshot];
        });
        $warning = 'Frequência diária pendente na data 01/06/2027: dupla chamada na transferência. A escola precisa corrigir a chamada.';
        $data = $this->get($url)->assertOk()->assertSee($warning)->viewData('data');
        $this->assertSame([2026, 2027], array_column($data['years'], 'year'));
        $row = collect($data['years'])->firstWhere('year', 2027);
        $this->assertSame($row, collect($data['previewYears'])->firstWhere('year', 2027));
        $this->assertSame('Pendente', $row['situation']);
        $this->assertNull($row['frequency']);
        $this->assertSame(2, $row['frequency_source']['recorded_days']);
        $this->assertSame(1, $row['frequency_source']['present_days']);
        $this->assertSame([$warning], $data['warnings'][2027]);
        $this->post($url.'/emitir', ['operation_id' => Str::uuid()->toString()])
            ->assertSessionHasErrors(['observations' => 'Resolva as pendências do percurso por ano antes de emitir o histórico definitivo. '.$warning]);
        $this->get($issued->headers->get('Location'))->assertOk()->assertSee($before['sha']);
        $classId = $this->tenant(function () use ($destination, $before, $warning): string {
            $source = app(TranscriptAcademicSources::class);
            foreach ([$this->currentEnrollmentId, $destination] as $id) {
                $entry = StudentEnrollment::query()->findOrFail($id);
                $frequency = $source->frequency(collect([$entry]));
                $this->assertSame([$warning], $frequency['warnings']);
                $this->assertSame(1, $frequency['recorded_days']);
                $this->assertNull($frequency['frequency']);
            }
            $document = IssuedDocument::query()->where('kind', 'school_transcript')->sole();
            $this->assertSame($before['snapshot'], $document->transcript_snapshot);
            $this->assertSame($before['sha'], $document->transcript_sha256);
            $this->assertTrue(app(AttendanceReview::class)->flagged(IssuedDocument::class, AttendanceReview::TRANSCRIPT, collect([$document->id]))->isEmpty());
            $entry = StudentEnrollment::query()->findOrFail($destination);
            ClassYearClosure::query()->findOrFail($entry->school_class_id)
                ->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();

            return $entry->school_class_id;
        });
        // A revisão é disparada pelo caminho real de correção, não pela
        // simples leitura do novo gabarito. Mudar P/F/J não elimina duas marcas.
        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/turmas/'.$classId.'/chamada/corrigir', [
            'data' => '2027-06-01', 'presencas' => [$this->studentId => ['situacao' => 'absent']],
            'motivo' => 'Correção fictícia conferida pela direção.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($before, $destination, $warning): void {
            $document = IssuedDocument::query()->where('kind', 'school_transcript')->sole();
            $this->assertSame($before['sha'], $document->transcript_sha256);
            $this->assertSame($before['snapshot'], $document->transcript_snapshot);
            $this->assertSame($before['sha'], TranscriptFingerprint::fromSnapshot($document->transcript_snapshot));
            $this->assertSame([$before['id']], app(AttendanceReview::class)->flagged(IssuedDocument::class, AttendanceReview::TRANSCRIPT, collect([$document->id]))->all());
            $entries = StudentEnrollment::query()->whereIn('id', [$this->currentEnrollmentId, $destination])->get();
            $frequency = app(TranscriptAcademicSources::class)->frequency($entries);
            $this->assertSame([$warning], $frequency['warnings']);
            $this->assertSame(2, $frequency['recorded_days']);
            $this->assertNull($frequency['frequency']);
        });
    }
}
