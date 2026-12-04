<?php

namespace Tests\Feature\Academics;

use App\Academics\SchoolYearLifecycle;
use App\Academics\YearEndResults;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\ReportCardSnapshot;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\WaitlistRequest;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolYearLifecycleTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $yearId;

    private string $classId;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->travelTo(Carbon::parse('2027-01-05 10:00:00'));
        [$this->yearId, $this->classId] = $this->tenant(function (): array {
            $year = $this->createYear(2027, 'active', '2027-01-01', '2027-12-31');
            $class = $this->createClass($year, self::ESCOLA_A1, 'Turma fictícia 2027');

            return [$year->id, $class->id];
        });
    }

    public function test_planejamento_abertura_datas_sobrepostas_anos_ativos_e_reenvio_idempotente(): void
    {
        $this->login('municipal_manager');
        $operation = (string) Str::uuid();
        $payload = ['year' => 2028, 'start_date' => '2028-01-01', 'end_date' => '2028-12-31', 'operation_id' => $operation];
        $this->post($this->base().'/anos-letivos', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $planned = $this->tenant(fn () => SchoolYear::query()->where('year', 2028)->sole());
        $this->assertSame('planned', $planned->status);
        $this->assertSame(4, $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $planned->id)->count()));
        $this->post($this->base().'/anos-letivos', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->tenant(fn () => SchoolYear::query()->count()));
        $this->assertSame(1, $this->tenant(fn () => DB::table('audit_logs')->where('action', 'school_year.planned_created')->count()));

        $overlap = $this->tenant(fn () => $this->createYear(2029, 'planned', '2027-06-01', '2027-08-01'));
        $this->post($this->base().'/anos-letivos/'.$overlap->id.'/abrir', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors('ano');
        $this->post($this->base().'/anos-letivos/'.$planned->id.'/abrir', ['operation_id' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->tenant(fn () => SchoolYear::query()->where('status', 'active')->count()));
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $planned->id, 'action' => 'school_year.opened'], 'tenant');
        $this->post($this->base().'/anos-letivos/'.$planned->id.'/abrir', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors('ano');
        $this->assertSame(1, $this->tenant(fn () => DB::table('audit_logs')->where('action', 'school_year.opened')->count()));
    }

    public function test_abertura_aguarda_lock_de_concorrencia_antes_de_validar_sobreposicao(): void
    {
        $this->login('municipal_manager');
        $planned = $this->tenant(fn () => $this->createYear(2028, 'planned', '2028-01-01', '2028-12-31'));
        $connectionConfig = config('tenancy.connections.municipio_a');
        config()->set('database.connections.lifecycle_year_opener', $connectionConfig);
        $writer = DB::connection('lifecycle_year_opener')->getPdo();
        $writer->beginTransaction();
        $writer->query("SELECT pg_advisory_xact_lock(hashtextextended('school-year-open-overlap', 0))");
        $writer->prepare('INSERT INTO school_years (id, year, start_date, end_date, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now())')
            ->execute([(string) Str::uuid(), 2028, '2028-03-01', '2028-11-30', 'active']);
        $db = DB::connection('tenant');
        $db->statement("SET lock_timeout = '150ms'");
        try {
            $this->post($this->base().'/anos-letivos/'.$planned->id.'/abrir', ['operation_id' => (string) Str::uuid()])
                ->assertServerError();
        } finally {
            $writer->commit();
            $db->statement('SET lock_timeout = 0');
            DB::purge('lifecycle_year_opener');
        }

        $this->post($this->base().'/anos-letivos/'.$planned->id.'/abrir', ['operation_id' => (string) Str::uuid()])
            ->assertSessionHasErrors('ano');
        $this->assertSame('planned', $this->tenant(fn () => SchoolYear::query()->findOrFail($planned->id)->status));
    }

    public function test_apenas_gestao_municipal_acessa_e_concluir_exige_segundo_fator_recente(): void
    {
        foreach (['school_secretary', 'school_director', 'teacher'] as $role) {
            $this->login($role);
            $this->get($this->base().'/anos-letivos')->assertForbidden();
            $this->post($this->base().'/anos-letivos/'.$this->yearId.'/concluir', [
                'operation_id' => (string) Str::uuid(), 'reason' => 'Tentativa sem autorização municipal.',
            ])->assertForbidden();
            auth()->logout();
        }

        $user = $this->login('municipal_manager');
        $state = ['user_id' => $user->id, 'secret_fingerprint' => hash('sha256', self::SECRET),
            'verified_at' => now()->getTimestamp() - 901];
        $this->withSession(['astuti.two_factor' => $state])->post($this->base().'/anos-letivos/'.$this->yearId.'/concluir', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão administrativa de teste.',
        ])->assertRedirect(route('two-factor.challenge'));
        $this->assertSame('active', $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->status));
        $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->update(['status' => 'completed']));
        $this->withSession(['astuti.two_factor' => $state])->post($this->base().'/anos-letivos/'.$this->yearId.'/reabrir', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Reabertura administrativa de teste.',
        ])->assertRedirect(route('two-factor.challenge'));
        $this->assertSame('completed', $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->status));
        $this->assertNotNull($user);
    }

    public function test_pendencias_de_periodos_turma_resultado_revisao_transferencia_e_offline_bloqueiam(): void
    {
        [$student, $enrollment] = $this->tenant(function (): array {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Estudante Fictício Lifecycle']);
            $entry = $this->enroll($student, $this->classId);

            return [$student, $entry];
        });
        $lifecycle = app(SchoolYearLifecycle::class);
        $preview = $this->tenant(fn () => $lifecycle->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $this->assertContains('Períodos avaliativos ainda abertos: 1, 2, 3, 4.', $preview['blockers']);
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'Turma com alunos ativos')));
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'resultado(s) final(is) pendente(s)')));
        $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 4)->delete());
        $preview = $this->tenant(fn () => $lifecycle->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'Períodos avaliativos ausentes: 4')));

        $this->tenant(function () use ($enrollment): void {
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->classId, 'student_enrollment_id' => $enrollment->id,
                'suggested_result' => 'aprovado', 'result' => 'aprovado', 'confirmed_by' => (string) Str::uuid(),
                'confirmed_at' => now(), 'assessment_needs_review' => true,
            ]);
            $this->closeClassAndPeriods();
            ClassYearClosure::query()->whereKey($this->classId)->update([
                'reopened_at' => now(), 'reopened_by' => (string) Str::uuid(), 'reopen_reason' => 'Retificação fictícia da turma.',
            ]);
            AttendanceOperation::query()->create([
                'operation_id' => (string) Str::uuid(), 'school_class_id' => $this->classId, 'attendance_date' => '2027-01-04',
                'user_id' => (string) Str::uuid(), 'status' => 'review', 'known_version' => 1, 'declared_at' => now(),
                'received_at' => now(), 'result_code' => 'needs_review', 'http_status' => 409,
            ]);
        });
        $preview = $this->tenant(fn () => $lifecycle->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'Turma com alunos ativos ainda não encerrada')));
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'resultado(s) final(is) em revisão')));
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'operação(ões) offline')));
        $this->assertSame(1, $preview['classes'][0]['offline_pending']);
    }

    public function test_transferencia_limpa_sem_marcas_duplicadas_nao_bloqueia_a_fronteira(): void
    {
        $this->tenant(function (): void {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Transferido']);
            $source = $this->enroll($student, $this->classId, ['status' => 'transferred', 'ended_at' => '2027-01-04']);
            $destination = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $this->yearId, 'school_class_id' => null, 'status' => 'active',
                'started_at' => '2027-01-04',
            ]);
            DB::table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $source->id, 'destination_enrollment_id' => $destination->id, 'transfer_date' => '2027-01-04',
            ]);
        });
        $preview = $this->tenant(fn () => app(SchoolYearLifecycle::class)->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $this->assertFalse(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'fronteira(s) de transferência')));
        $this->assertSame(0, $preview['classes'][0]['transfer_pending']);
    }

    public function test_resultado_do_vinculo_de_destino_em_revisao_bloqueia_a_fronteira(): void
    {
        $this->tenant(function (): void {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno de revisão fictício']);
            $source = $this->enroll($student, $this->classId, ['status' => 'transferred', 'ended_at' => '2027-01-04']);
            $destination = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $this->yearId, 'school_class_id' => null, 'status' => 'active',
                'started_at' => '2027-01-04',
            ]);
            DB::table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $source->id, 'destination_enrollment_id' => $destination->id, 'transfer_date' => '2027-01-04',
            ]);
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->classId, 'student_enrollment_id' => $destination->id,
                'suggested_result' => 'aprovado', 'result' => 'aprovado', 'confirmed_by' => (string) Str::uuid(),
                'confirmed_at' => now(), 'assessment_needs_review' => true,
            ]);
        });
        $preview = $this->tenant(fn () => app(SchoolYearLifecycle::class)->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $this->assertSame(1, $preview['classes'][0]['transfer_pending']);
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'resultado de destino em revisão')));
    }

    public function test_chamadas_nas_duas_escolas_bloqueiam_somente_as_turmas_da_fronteira(): void
    {
        [$affected, $destinationClass, $unaffected] = $this->tenant(function (): array {
            $year = SchoolYear::query()->findOrFail($this->yearId);
            $destinationClass = $this->createClass($year, self::ESCOLA_A2, 'Turma destino fictícia');
            $unaffected = $this->createClass($year, self::ESCOLA_A1, 'Turma sem fronteira');
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno de fronteira fictício']);
            $source = $this->enroll($student, $this->classId, ['status' => 'transferred', 'ended_at' => '2027-01-04']);
            $destination = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A2,
                'school_year_id' => $this->yearId, 'school_class_id' => $destinationClass->id, 'status' => 'active',
                'started_at' => '2027-01-04',
            ]);
            DB::table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $source->id, 'destination_enrollment_id' => $destination->id, 'transfer_date' => '2027-01-04',
            ]);
            foreach ([$this->classId, $destinationClass->id] as $classId) {
                $session = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $classId, 'attendance_date' => '2027-01-04',
                    'recorded_at' => now(), 'recorded_by' => (string) Str::uuid(),
                ]);
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $student->id, 'status' => 'present',
                ]);
            }

            return [$this->classId, $destinationClass->id, $unaffected->id];
        });
        $preview = $this->tenant(fn () => app(SchoolYearLifecycle::class)->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $rows = collect($preview['classes'])->keyBy(fn (array $row): string => $row['class']->id);
        $this->assertSame(1, $rows[$affected]['transfer_pending']);
        $this->assertSame(1, $rows[$destinationClass]['transfer_pending']);
        $this->assertSame(0, $rows[$unaffected]['transfer_pending']);
        $this->assertTrue(collect($preview['blockers'])->contains(fn (string $item): bool => str_contains($item, 'chamada duplicada')));
    }

    public function test_turma_fechada_apos_reabertura_continua_fechada_para_concluir_o_ano(): void
    {
        [$enrollment, $resultSource] = $this->tenant(function (): array {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício fechamento cíclico']);
            $enrollment = $this->enroll($student, $this->classId);
            $class = SchoolClass::query()->findOrFail($this->classId);
            $resultSource = app(YearEndResults::class)->forClass($class)['records']->firstWhere('enrollment.id', $enrollment->id);
            $this->closeClassAndPeriods();
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $class->id, 'student_enrollment_id' => $enrollment->id,
                'suggested_result' => 'aprovado', 'result' => 'aprovado', 'confirmed_by' => (string) Str::uuid(),
                'confirmed_at' => now(), 'assessment_needs_review' => false,
                'assessment_policy_id' => $resultSource['policy_id'], 'assessment_input_hash' => $resultSource['input_hash'],
            ]);

            return [$enrollment, $resultSource];
        });
        $classUrl = $this->base().'/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId.'/resultado-final';
        $this->login('school_director');
        $this->post($classUrl.'/fechar', [
            'school_year_id' => $this->yearId, 'reason' => 'Fechamento inicial da turma fictícia.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        auth()->logout();
        $this->login('municipal_manager');
        $this->post($classUrl.'/reabrir', [
            'school_year_id' => $this->yearId, 'reason' => 'Reabertura fictícia para corrigir resultado.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        auth()->logout();
        $this->login('school_director');
        $this->post($classUrl.'/fechar', [
            'school_year_id' => $this->yearId, 'reason' => 'Fechamento da turma após correção fictícia.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        auth()->logout();
        $preview = $this->tenant(fn () => app(SchoolYearLifecycle::class)->preview(SchoolYear::query()->findOrFail($this->yearId)));
        $this->assertTrue($preview['classes'][0]['is_closed']);
        $this->tenant(function (): void {
            $closure = ClassYearClosure::query()->findOrFail($this->classId);
            $this->assertNotNull($closure->reopened_at);
            $this->assertNotNull($closure->closed_at);
        });
        $this->login('municipal_manager');
        $this->post($this->base().'/anos-letivos/'.$this->yearId.'/concluir', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão após fechamento da turma.',
            'warnings_acknowledged' => '1', 'warning_reason' => 'Avisos fictícios conferidos pela Secretaria.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->status));
        $this->assertSame($resultSource['input_hash'], $this->tenant(fn () => StudentFinalResult::query()
            ->where('student_enrollment_id', $enrollment->id)->sole()->assessment_input_hash));
    }

    public function test_conclusao_aguarda_transacao_de_nota_que_segura_o_lock_compartilhado_do_ano(): void
    {
        $this->login('municipal_manager');
        [$student, $entry, $period, $component] = $this->tenant(function (): array {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Concorrência']);
            $entry = $this->enroll($student, $this->classId);
            $period = AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->firstOrFail();
            $component = CurricularComponent::query()->create([
                'id' => (string) Str::uuid(), 'code' => 'lifecycle_concurrency', 'name' => 'Componente fictício',
                'is_optional' => false, 'active' => true, 'display_order' => 999,
            ]);

            return [$student, $entry, $period, $component];
        });
        $connectionConfig = config('tenancy.connections.municipio_a');
        config()->set('database.connections.lifecycle_grade_writer', $connectionConfig);
        $writer = DB::connection('lifecycle_grade_writer')->getPdo();
        $writer->beginTransaction();
        $writer->prepare('SELECT id FROM school_classes WHERE id = ? FOR UPDATE')->execute([$this->classId]);
        $writer->prepare('SELECT id FROM school_years WHERE id = ? FOR SHARE')->execute([$this->yearId]);
        $writer->prepare('INSERT INTO grade_entries (id, student_enrollment_id, school_class_id, academic_period_id, curricular_component_id, grade, absences, recorded_by, updated_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, now(), now())')
            ->execute([(string) Str::uuid(), $entry->id, $this->classId, $period->id, $component->id, 8.5, 0, (string) Str::uuid(), (string) Str::uuid()]);
        $db = DB::connection('tenant');
        $db->statement("SET lock_timeout = '150ms'");
        try {
            $this->post($this->base().'/anos-letivos/'.$this->yearId.'/concluir', [
                'operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão após escrita em curso.',
            ])->assertServerError();
        } finally {
            $writer->rollBack();
            $db->statement('SET lock_timeout = 0');
            DB::purge('lifecycle_grade_writer');
        }
        $this->assertSame('active', $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->status));
        $this->assertSame(1, $this->tenant(fn () => DB::table('grade_entries')->where('school_class_id', $this->classId)->count()));
    }

    public function test_conclusao_exige_motivos_para_dispensas_e_ciencia_dos_avisos_preservando_documento(): void
    {
        [$student, $enrollment, $emptyClass, $emptyActiveClass] = $this->tenant(function (): array {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Conclusão']);
            $enrollment = $this->enroll($student, $this->classId);
            $class = SchoolClass::query()->findOrFail($this->classId);
            $calculated = app(YearEndResults::class)->forClass($class);
            $resultSource = $calculated['records']->firstWhere('enrollment.id', $enrollment->id);
            $emptyClass = $this->createClass(SchoolYear::query()->findOrFail($this->yearId), self::ESCOLA_A1, 'Turma planejada vazia', 'planned');
            $emptyActiveClass = $this->createClass(SchoolYear::query()->findOrFail($this->yearId), self::ESCOLA_A1, 'Turma ativa vazia');
            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->classId, 'student_enrollment_id' => $enrollment->id,
                'suggested_result' => 'aprovado', 'result' => 'aprovado', 'confirmed_by' => (string) Str::uuid(),
                'confirmed_at' => now(), 'assessment_needs_review' => false,
                'assessment_policy_id' => $resultSource['policy_id'], 'assessment_input_hash' => $resultSource['input_hash'],
            ]);
            $this->closeClassAndPeriods();
            $nextYear = $this->createYear(2028, 'planned', '2028-01-01', '2028-12-31');
            WaitlistRequest::query()->create([
                'id' => (string) Str::uuid(), 'protocol' => 'FIC2027A', 'child_name' => 'Criança Fictícia na Espera',
                'birth_date' => '2023-02-01', 'guardian_name' => 'Responsável Fictício', 'guardian_phone' => '11999990000',
                'postal_code' => '00000000', 'address_street' => 'Rua Fictícia', 'address_number' => '10',
                'address_district' => 'Centro', 'address_city' => 'Monte Sereno', 'address_state' => 'SP',
                'intake_year' => 2027, 'cutoff_date' => '2027-03-31', 'stage' => 'maternal_1', 'desired_shift' => 'manha',
                'priority_criteria' => [], 'priority_count' => 0, 'status' => 'aguardando', 'created_by' => (string) Str::uuid(),
            ]);
            $period = AcademicPeriod::query()->where('school_year_id', $this->yearId)->where('number', 1)->firstOrFail();
            $publication = ReportCardPublication::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->classId, 'academic_period_id' => $period->id,
                'version' => 1, 'published_by' => (string) Str::uuid(), 'published_at' => now(),
            ]);
            $snapshot = ReportCardSnapshot::query()->create([
                'id' => (string) Str::uuid(), 'report_card_publication_id' => $publication->id,
                'student_enrollment_id' => $enrollment->id, 'content' => ['nota' => '9,5', 'ano' => 2027],
            ]);
            $publication->forceFill(['sealed_at' => now()])->save();

            return [$student, $enrollment, $emptyClass, $emptyActiveClass];
        });
        $transcriptHash = $this->tenant(function () use ($student, $enrollment): string {
            $snapshot = ['estudante' => 'Aluno Fictício Conclusão', 'ano' => 2027, 'resultado' => 'aprovado'];
            $sha = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            IssuedDocument::query()->create([
                'id' => (string) Str::uuid(), 'kind' => 'school_transcript', 'student_id' => $student->id,
                'school_id' => $enrollment->school_id, 'enrollment_id' => $enrollment->id,
                'verification_code' => 'AB234567CD', 'issued_by' => (string) Str::uuid(), 'issued_at' => now(),
                'snapshot_student_name' => 'Aluno Fictício Conclusão', 'snapshot_school_name' => 'Escola Fictícia',
                'snapshot_municipality_name' => 'Município Fictício', 'snapshot_school_year' => 2027,
                'transcript_version' => 1, 'transcript_operation_id' => (string) Str::uuid(),
                'transcript_snapshot' => $snapshot, 'transcript_sha256' => $sha,
            ]);

            return $sha;
        });
        $hashBefore = $this->tenant(fn (): string => hash('sha256', json_encode(ReportCardSnapshot::query()->where('student_enrollment_id', $enrollment->id)->sole()->content)));
        $warnings = $this->tenant(fn (): array => app(SchoolYearLifecycle::class)->preview(SchoolYear::query()->findOrFail($this->yearId))['warnings']);
        $this->assertEqualsCanonicalizing(['attendance', 'waitlist', 'renewal', 'report_cards'], array_column($warnings, 'key'));
        $this->login('municipal_manager');
        $url = $this->base().'/anos-letivos/'.$this->yearId.'/concluir';
        $operation = (string) Str::uuid();
        $payload = ['operation_id' => $operation, 'reason' => 'Encerramento do calendário acadêmico.',
            'dispensations' => [$emptyActiveClass->id => 'Turma ativa vazia, sem matrícula neste ano.']];
        $this->post($url, $payload)->assertSessionHasErrors('dispensations.'.$emptyClass->id);
        $payload['dispensations'][$emptyClass->id] = 'Turma planejada sem matrícula neste ano.';
        $this->post($url, $payload)->assertSessionHasErrors('warnings_acknowledged');
        $payload['warnings_acknowledged'] = '1';
        $payload['warning_reason'] = 'A Secretaria conferiu os avisos e decide concluir.';
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('completed', $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->status));
        $this->assertSame('active', $this->tenant(fn () => StudentEnrollment::query()->findOrFail($enrollment->id)->status));
        $this->assertSame($hashBefore, $this->tenant(fn (): string => hash('sha256', json_encode(ReportCardSnapshot::query()->where('student_enrollment_id', $enrollment->id)->sole()->content))));
        $this->assertSame($transcriptHash, $this->tenant(fn (): string => IssuedDocument::query()->where('student_id', $student->id)->sole()->transcript_sha256));
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $this->yearId, 'action' => 'school_year.completed'], 'tenant');
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $emptyClass->id, 'action' => 'school_year.class_exemption'], 'tenant');
        $completionEvent = $this->tenant(fn () => DB::table('audit_logs')->where('auditable_id', $this->yearId)->where('action', 'school_year.completed')->first());
        $this->assertSame('Encerramento do calendário acadêmico.', json_decode($completionEvent->after, true)['reason']);
        $this->assertSame('A Secretaria conferiu os avisos e decide concluir.', json_decode($completionEvent->after, true)['warning_reason']);
        $this->assertTrue(json_decode($completionEvent->after, true)['warnings_acknowledged']);
        $exemptionEvent = $this->tenant(fn () => DB::table('audit_logs')->where('auditable_id', $emptyClass->id)->where('action', 'school_year.class_exemption')->first());
        $this->assertSame('Turma planejada sem matrícula neste ano.', json_decode($exemptionEvent->after, true)['reason']);
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->tenant(fn () => DB::table('audit_logs')->where('action', 'school_year.completed')->count()));
    }

    public function test_reabertura_sem_prazo_nao_altera_fechamentos_de_turma_ou_periodo(): void
    {
        $this->tenant(function (): void {
            $this->closeClassAndPeriods();
            SchoolYear::query()->findOrFail($this->yearId)->update(['status' => 'completed']);
        });
        $this->login('municipal_manager');
        $operation = (string) Str::uuid();
        $payload = ['operation_id' => $operation, 'reason' => 'Retificação solicitada pela Secretaria.'];
        $this->post($this->base().'/anos-letivos/'.$this->yearId.'/reabrir', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->base().'/anos-letivos/'.$this->yearId.'/reabrir', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->status));
        $this->assertNotNull($this->tenant(fn () => ClassYearClosure::query()->findOrFail($this->classId)->closed_at));
        $this->assertSame(4, $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $this->yearId)->whereNotNull('closed_at')->count()));
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $this->yearId, 'action' => 'school_year.reopened'], 'tenant');
        $this->assertSame(1, $this->tenant(fn () => DB::table('audit_logs')->where('action', 'school_year.reopened')->count()));
    }

    public function test_tela_de_anos_letivos_tem_layout_responsivo(): void
    {
        $this->login('municipal_manager');
        $response = $this->get($this->base().'/anos-letivos?ano='.$this->yearId)->assertOk()->assertSee('Gestão dos anos letivos');
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        if ($dump !== null) {

            if (is_dir($dump) === false) {
                mkdir($dump, 0700, true);
            }

            $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
            file_put_contents(rtrim($dump, '/').'/anos_letivos.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
        }
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function base(): string
    {
        return '/m/municipio-a';
    }

    private function createYear(int $number, string $status, string $start, string $end): SchoolYear
    {
        return SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => $number,
            'start_date' => $start, 'end_date' => $end, 'status' => $status]);
    }

    private function createClass(SchoolYear $year, string $schoolId, string $name, string $status = 'active'): SchoolClass
    {
        return SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => $schoolId,
            'school_year_id' => $year->id, 'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'shift' => 'Manhã', 'status' => $status]);
    }

    private function enroll(Student $student, string $classId, array $overrides = []): StudentEnrollment
    {
        $class = SchoolClass::query()->findOrFail($classId);

        return StudentEnrollment::query()->create(array_replace([
            'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => $class->school_id,
            'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id, 'status' => 'active',
            'started_at' => '2027-01-02',
        ], $overrides));
    }

    private function closeClassAndPeriods(): void
    {
        ClassYearClosure::query()->whereKey($this->classId)->update([
            'closed_at' => now(), 'closed_by' => (string) Str::uuid(), 'close_reason' => 'Fechamento fictício para o teste.',
        ]);
        AcademicPeriod::query()->where('school_year_id', $this->yearId)->update([
            'closed_at' => now(), 'closed_by' => (string) Str::uuid(), 'close_reason' => 'Período fechado para o teste.',
        ]);
    }

    private function login(string $role, bool $verify = true): ?object
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $scopes = $role === 'municipal_manager' ? [] : [self::ESCOLA_A1];
        $this->vincular($user, $this->municipioA, $role, $scopes);
        if ($verify) {
            $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
            ])->assertRedirect();
        } else {
            $this->actingAs($user);
        }

        return $user;
    }
}
