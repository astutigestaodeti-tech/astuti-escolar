<?php

namespace Tests\Feature\Demo;

use App\Console\Commands\RepairDemoEnrollmentStarts;
use App\Documents\TranscriptFingerprint;
use App\Models\Platform\Municipality;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\InstitutionProfile;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class RepairDemoEnrollmentStartsTest extends TwoMunicipalityTestCase
{
    private const COMMAND = 'astuti:demo-sanar-inicio-vinculos';

    private Municipality $demo;

    private array $otherSettings;

    protected function setUp(): void
    {
        parent::setUp();

        $this->otherSettings = config('tenancy.connections');
        config()->set('tenancy.connections', ['monte_sereno' => $this->otherSettings['municipio_b']]);
        $this->demo = Municipality::query()->firstOrCreate(['slug' => 'monte-sereno'], [
            'id' => (string) Str::uuid(),
            'legal_name' => 'Prefeitura Municipal de Monte Sereno',
            'db_key' => 'monte_sereno',
            'status' => 'active',
        ]);
        $this->demo->update(['legal_name' => 'Prefeitura Municipal de Monte Sereno', 'db_key' => 'monte_sereno', 'status' => 'active']);

        app(TenantContext::class)->runFor($this->demo, function (): void {
            InstitutionProfile::query()->create([
                'id' => 1, 'department_name' => 'Secretaria Fictícia', 'cnpj' => '99999999000191',
                'address_city' => 'Monte Sereno', 'email' => 'educacao@monte-sereno.invalid',
                'updated_by' => $this->auditFixtureUser->id,
            ]);
        });
    }

    public function test_previa_aplicacao_auditoria_idempotencia_e_documento_emitido(): void
    {
        app(TenantContext::class)->runFor($this->demo, function (): void {
            $year = $this->year();
            $class = $this->schoolClass($year, self::ESCOLA_B1);
            $eligible = $this->entry($class);
            $dated = $this->entry($class, ['started_at' => '2027-03-01']);
            $early = $this->entry($class);
            $late = $this->entry($class);
            $this->mark($early, '2027-02-07');
            $this->mark($late, '2027-12-18');
            $this->mark($eligible, '2027-03-01');
            $snapshot = ['aluno' => 'Estudante fictício', 'ano' => 2027];
            $document = IssuedDocument::query()->create([
                'id' => (string) Str::uuid(), 'kind' => 'school_transcript',
                'student_id' => $eligible->student_id, 'school_id' => $eligible->school_id,
                'enrollment_id' => $eligible->id, 'verification_code' => 'ABCDEFGHJK',
                'issued_by' => $this->auditFixtureUser->id, 'issued_at' => now(),
                'snapshot_student_name' => 'Estudante fictício', 'snapshot_school_name' => 'Escola fictícia',
                'snapshot_municipality_name' => 'Monte Sereno', 'snapshot_school_year' => 2027,
                'transcript_snapshot' => $snapshot, 'transcript_sha256' => TranscriptFingerprint::fromSnapshot($snapshot),
                'transcript_version' => 1, 'transcript_operation_id' => (string) Str::uuid(),
            ]);
            $beforeDocument = $document->fresh()->getRawOriginal();
            $beforeMarks = AttendanceMark::query()->orderBy('id')->get()->toArray();
            $beforeSessions = AttendanceSession::query()->orderBy('id')->get()->toArray();
            $beforeAudit = AuditLog::query()->count();

            $this->assertSame(0, Artisan::call(self::COMMAND));
            $preview = Artisan::output();
            $this->assertStringContainsString('Previstos: 1 | Aplicados: 0 | Pulados: 2', $preview);
            $this->assertStringContainsString($eligible->id.' | 2027-02-08', $preview);
            $this->assertStringContainsString($early->id.' | Chamada anterior', $preview);
            $this->assertStringContainsString($late->id.' | Chamada anterior', $preview);
            $this->assertNull($eligible->fresh()->started_at);
            $this->assertSame($beforeAudit, AuditLog::query()->count());

            $this->assertSame(0, Artisan::call(self::COMMAND, ['--aplicar' => true]));
            $output = Artisan::output();
            $this->assertStringContainsString('Previstos: 1 | Aplicados: 1 | Pulados: 2', $output);
            $this->assertStringContainsString($eligible->id.' | 2027-02-08', $output);
            $this->assertSame('2027-02-08', $eligible->fresh()->started_at->toDateString());
            $this->assertSame('2027-03-01', $dated->fresh()->started_at->toDateString());
            $this->assertNull($early->fresh()->started_at);
            $this->assertNull($late->fresh()->started_at);
            $this->assertSame($beforeMarks, AttendanceMark::query()->orderBy('id')->get()->toArray());
            $this->assertSame($beforeSessions, AttendanceSession::query()->orderBy('id')->get()->toArray());
            $this->assertSame($beforeDocument, $document->fresh()->getRawOriginal());
            $this->assertSame(TranscriptFingerprint::fromSnapshot($snapshot), $document->fresh()->transcript_sha256);

            $events = AuditLog::query()->where('user_id', RepairDemoEnrollmentStarts::ACTOR_ID)->get();
            $this->assertCount(2, $events);
            $change = $events->where('auditable_type', StudentEnrollment::class)->sole();
            $this->assertSame($eligible->id, $change->auditable_id);
            $this->assertSame('updated', $change->action);
            $this->assertArrayHasKey('started_at', $change->before);
            $this->assertNull($change->before['started_at']);
            $this->assertStringStartsWith('2027-02-08', $change->after['started_at']);
            $batch = $events->where('auditable_type', RepairDemoEnrollmentStarts::BATCH_TYPE)->sole();
            $this->assertSame('rotina_saneamento_ficticio', $batch->role);
            $this->assertSame(1, $batch->after['previstos']);
            $this->assertSame(1, $batch->after['aplicados']);
            $this->assertSame(2, $batch->after['pulados']);
            $this->assertSame(2, $batch->after['frequencia_fora_do_ano']);
            $this->assertNotEmpty($batch->after['regra']);

            $after = $eligible->fresh()->getRawOriginal();
            $this->assertSame(0, Artisan::call(self::COMMAND, ['--aplicar' => true]));
            $this->assertStringContainsString('Previstos: 0 | Aplicados: 0 | Pulados: 2', Artisan::output());
            $this->assertSame($after, $eligible->fresh()->getRawOriginal());
            $this->assertSame($beforeAudit + 2, AuditLog::query()->count());
        });
    }

    public function test_transferencia_limpa_e_fronteira_pendente(): void
    {
        app(TenantContext::class)->runFor($this->demo, function (): void {
            $year = $this->year();
            $originClass = $this->schoolClass($year, self::ESCOLA_B1);
            $school = School::query()->create([
                'id' => (string) Str::uuid(), 'name' => 'Destino fictício', 'status' => 'active',
            ]);
            $destinationClass = $this->schoolClass($year, $school->id);
            $origins = [];
            foreach ([false, true] as $conflict) {
                $origin = $this->entry($originClass, ['status' => 'transferred', 'ended_at' => '2027-06-01']);
                $destination = $this->entry($destinationClass, ['student_id' => $origin->student_id, 'started_at' => '2027-06-01']);
                DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                    'source_enrollment_id' => $origin->id, 'destination_enrollment_id' => $destination->id,
                    'transfer_date' => '2027-06-01',
                ]);
                $this->mark($origin, '2027-06-01');
                if ($conflict) {
                    $this->mark($destination, '2027-06-01');
                }
                $origins[] = $origin;
            }
            $before = AttendanceMark::query()->orderBy('id')->get()->toArray();

            $this->assertSame(0, Artisan::call(self::COMMAND, ['--aplicar' => true]));
            $output = Artisan::output();
            $this->assertStringContainsString('Previstos: 1 | Aplicados: 1 | Pulados: 1', $output);
            $this->assertStringContainsString($origins[1]->id.' | Fronteira', $output);
            $this->assertSame('2027-02-08', $origins[0]->fresh()->started_at->toDateString());
            $this->assertNull($origins[1]->fresh()->started_at);
            $this->assertSame($before, AttendanceMark::query()->orderBy('id')->get()->toArray());
        });
    }

    public function test_recusa_outro_tenant_sem_escrita_e_sem_trocar_contexto(): void
    {
        config()->set('tenancy.connections', $this->otherSettings);
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $entry = $this->entry($this->schoolClass($this->year(), self::ESCOLA_A1));
            $before = AuditLog::query()->count();
            $this->assertSame(1, Artisan::call(self::COMMAND));
            $this->assertStringContainsString('Contexto não autorizado.', Artisan::output());
            $this->assertSame(1, Artisan::call(self::COMMAND, ['--aplicar' => true]));
            $this->assertStringContainsString('Contexto não autorizado.', Artisan::output());
            $this->assertSame($this->municipioA->id, app(TenantContext::class)->current()->id);
            $this->assertNull($entry->fresh()->started_at);
            $this->assertSame($before, AuditLog::query()->count());
        });
    }

    private function year(): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-08',
            'end_date' => '2027-12-17', 'status' => 'active',
        ]);
    }

    private function schoolClass(SchoolYear $year, string $school): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
            'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function entry(SchoolClass $class, array $attributes = []): StudentEnrollment
    {
        $studentId = $attributes['student_id'] ?? Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => 'Estudante fictício',
        ])->id;

        return StudentEnrollment::query()->create(array_replace([
            'id' => (string) Str::uuid(), 'student_id' => $studentId, 'school_id' => $class->school_id,
            'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id, 'status' => 'active',
            'started_at' => null,
        ], $attributes));
    }

    private function mark(StudentEnrollment $entry, string $date): void
    {
        $session = AttendanceSession::query()->firstOrCreate([
            'school_class_id' => $entry->school_class_id, 'attendance_date' => $date,
        ], [
            'id' => (string) Str::uuid(), 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ]);
        AttendanceMark::query()->create([
            'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
            'student_id' => $entry->student_id, 'status' => 'present',
        ]);
    }
}
