<?php

namespace Tests\Feature\Academics;

use App\Academics\SchoolTranscriptBuilder;
use App\Documents\TranscriptFingerprint;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\WaitlistRequest;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolYearBoundaryIntegrityTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->travelTo(Carbon::parse('2027-08-15 10:00:00'));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_reabertura_recusa_sobreposicao_inclusiva_e_permite_ano_sem_sobreposicao(): void
    {
        [$overlap, $separate, $active] = $this->tenant(fn (): array => [
            $this->year(2026, 'completed', '2026-02-01', '2027-02-01'),
            $this->year(2025, 'completed', '2025-02-01', '2025-12-18'),
            $this->year(2027, 'active', '2027-02-01', '2027-12-18'),
        ]);
        $this->login('municipal_manager');
        $payload = ['operation_id' => (string) Str::uuid(), 'reason' => 'Reabertura fictícia autorizada.'];
        $this->post('/m/municipio-a/anos-letivos/'.$overlap->id.'/reabrir', $payload)
            ->assertSessionHasErrors(['ano' => 'As datas se sobrepõem às de outro ano em andamento.']);
        $this->tenant(function () use ($overlap, $active): void {
            $this->assertSame('completed', $overlap->fresh()->status);
            $this->assertSame('active', $active->fresh()->status);
            $this->assertFalse(DB::connection('tenant')->table('audit_logs')->where('action', 'school_year.reopened')->exists());
        });
        $this->post('/m/municipio-a/anos-letivos/'.$separate->id.'/reabrir', [
            ...$payload, 'operation_id' => (string) Str::uuid(),
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('active', $this->tenant(fn () => $separate->fresh()->status));
    }

    public function test_vinculos_ativos_sem_turma_bloqueiam_previa_e_conclusao_por_escola(): void
    {
        $year = $this->tenant(function (): SchoolYear {
            $year = $this->year(2027, 'active', '2027-02-01', '2027-12-18');
            foreach (AcademicPeriod::query()->where('school_year_id', $year->id)->get() as $period) {
                $period->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                    'close_reason' => 'Fechamento fictício do período.'])->save();
            }
            foreach ([self::ESCOLA_A1, self::ESCOLA_A1, self::ESCOLA_A2] as $school) {
                $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Não Alocado']);
                $this->enrollment($student, $year, $school);
            }
            $other = $this->year(2028, 'planned', '2028-02-01', '2028-12-18');
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Outro Ano']);
            $this->enrollment($student, $other, self::ESCOLA_A1);

            return $year;
        });
        $this->login('municipal_manager');
        $url = '/m/municipio-a/anos-letivos';
        $page = $this->get($url.'?ano='.$year->id)->assertOk()
            ->assertSee('Unidade A: 2 vínculo(s) ativo(s) sem turma vinculada.')
            ->assertSee('Outra Unidade A: 1 vínculo(s) ativo(s) sem turma vinculada.')
            ->assertDontSee('Aluno Fictício Não Alocado')->assertDontSee('Aluno Fictício Outro Ano');
        $this->assertFalse($page->viewData('preview')['can_complete']);
        $this->assertCount(2, $page->viewData('preview')['blockers']);
        $this->post($url.'/'.$year->id.'/concluir', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão fictícia que deve ser recusada.',
        ])->assertSessionHasErrors('ano');
        $this->tenant(function () use ($year): void {
            $this->assertSame('active', $year->fresh()->status);
            $this->assertSame(3, StudentEnrollment::query()->where('school_year_id', $year->id)->whereNull('school_class_id')->count());
            $this->assertFalse(DB::connection('tenant')->table('audit_logs')->where('action', 'school_year.completed')->exists());
        });
    }

    public function test_ano_sem_avisos_e_bloqueios_conclui_sem_enviar_ciencia(): void
    {
        $year = $this->tenant(fn (): SchoolYear => $this->yearReadyForCompletion());
        $this->login('municipal_manager');
        $url = '/m/municipio-a/anos-letivos';
        $preview = $this->get($url.'?ano='.$year->id)->assertOk()->viewData('preview');
        $this->assertSame([], $preview['blockers']);
        $this->assertSame([], $preview['warnings']);
        $this->assertTrue($preview['can_complete']);

        $this->post($url.'/'.$year->id.'/concluir', [
            'operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão fictícia sem avisos.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant(function () use ($year): void {
            $this->assertSame('completed', $year->fresh()->status);
            $event = DB::connection('tenant')->table('audit_logs')
                ->where('auditable_id', $year->id)->where('action', 'school_year.completed')->sole();
            $after = json_decode($event->after, true);
            $this->assertFalse($after['warnings_acknowledged']);
            $this->assertNull($after['warning_reason']);
        });
    }

    public function test_ano_com_avisos_exige_ciencia_e_motivo_para_concluir(): void
    {
        $year = $this->tenant(function (): SchoolYear {
            $year = $this->yearReadyForCompletion();
            WaitlistRequest::query()->create([
                'id' => (string) Str::uuid(), 'protocol' => 'FIC2027B', 'child_name' => 'Criança Fictícia na Espera',
                'birth_date' => '2023-02-01', 'guardian_name' => 'Responsável Fictício', 'guardian_phone' => '11999990000',
                'postal_code' => '00000000', 'address_street' => 'Rua Fictícia', 'address_number' => '10',
                'address_district' => 'Centro', 'address_city' => 'Monte Sereno', 'address_state' => 'SP',
                'intake_year' => 2027, 'cutoff_date' => '2027-03-31', 'stage' => 'maternal_1', 'desired_shift' => 'manha',
                'priority_criteria' => [], 'priority_count' => 0, 'status' => 'aguardando', 'created_by' => $this->auditFixtureUser->id,
            ]);

            return $year;
        });
        $this->login('municipal_manager');
        $url = '/m/municipio-a/anos-letivos';
        $preview = $this->get($url.'?ano='.$year->id)->assertOk()->viewData('preview');
        $this->assertSame([], $preview['blockers']);
        $this->assertSame(['waitlist'], array_column($preview['warnings'], 'key'));
        $this->assertTrue($preview['can_complete']);

        $payload = ['operation_id' => (string) Str::uuid(), 'reason' => 'Conclusão fictícia com avisos.'];
        $message = 'Leia os avisos, confirme a ciência e informe o motivo para prosseguir.';
        $this->post($url.'/'.$year->id.'/concluir', [
            ...$payload, 'warning_reason' => 'Ciência fictícia da lista de espera.',
        ])->assertSessionHasErrors(['warnings_acknowledged' => $message]);
        $this->post($url.'/'.$year->id.'/concluir', [
            ...$payload, 'warnings_acknowledged' => '1',
        ])->assertSessionHasErrors(['warnings_acknowledged' => $message]);

        $this->tenant(function () use ($year): void {
            $this->assertSame('active', $year->fresh()->status);
            $this->assertFalse(DB::connection('tenant')->table('audit_logs')
                ->where('auditable_id', $year->id)->where('action', 'school_year.completed')->exists());
        });

        $this->post($url.'/'.$year->id.'/concluir', [
            ...$payload, 'warnings_acknowledged' => '1', 'warning_reason' => 'Ciência fictícia da lista de espera.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant(function () use ($year): void {
            $this->assertSame('completed', $year->fresh()->status);
            $event = DB::connection('tenant')->table('audit_logs')
                ->where('auditable_id', $year->id)->where('action', 'school_year.completed')->sole();
            $after = json_decode($event->after, true);
            $this->assertTrue($after['warnings_acknowledged']);
            $this->assertSame('Ciência fictícia da lista de espera.', $after['warning_reason']);
            $this->assertSame('aguardando', WaitlistRequest::query()->sole()->status);
        });
    }

    public function test_troca_de_ano_recusa_origem_concluida_e_destino_concluido(): void
    {
        [$class, $destination, $otherClass] = $this->tenant(function (): array {
            $completed = $this->year(2026, 'completed', '2026-02-01', '2026-12-18');
            $active = $this->year(2027, 'active', '2027-02-01', '2027-12-18');

            return [$this->schoolClass($completed, self::ESCOLA_A1, 'Turma concluída'),
                $active, $this->schoolClass($active, self::ESCOLA_A1, 'Turma em andamento')];
        });
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->put($this->classUrl($class), $this->classPayload($class, $destination->id))
            ->assertSessionHasErrors(['school_year_id' => 'O ano letivo de origem está concluído. O ano da turma não pode ser alterado.']);
        $this->put($this->classUrl($otherClass), $this->classPayload($otherClass, $class->school_year_id))
            ->assertSessionHasErrors(['school_year_id' => 'Escolha um ano letivo em andamento ou planejado.']);
        $this->assertSame($class->school_year_id, $this->tenant(fn () => $class->fresh()->school_year_id));
        $this->assertSame($otherClass->school_year_id, $this->tenant(fn () => $otherClass->fresh()->school_year_id));
    }

    public function test_troca_de_ano_recusa_chamada_e_fechamento_sem_matricula_e_permite_turma_sem_fonte(): void
    {
        [$withAttendance, $withClosure, $empty, $destination] = $this->tenant(function (): array {
            $year = $this->year(2027, 'active', '2027-02-01', '2027-12-18');
            $destination = $this->year(2028, 'planned', '2028-02-01', '2028-12-18');
            $withAttendance = $this->schoolClass($year, self::ESCOLA_A1, 'Turma com chamada');
            $withClosure = $this->schoolClass($year, self::ESCOLA_A1, 'Turma reaberta');
            $empty = $this->schoolClass($year, self::ESCOLA_A1, 'Turma sem registros');
            AttendanceSession::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $withAttendance->id,
                'attendance_date' => '2027-03-01', 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
            ]);
            ClassYearClosure::query()->findOrFail($withClosure->id)->forceFill([
                'reopened_at' => now(), 'reopened_by' => $this->auditFixtureUser->id, 'reopen_reason' => 'Reabertura fictícia da turma.',
            ])->save();
            $this->assertSame(0, StudentEnrollment::query()->count());

            return [$withAttendance, $withClosure, $empty, $destination];
        });
        $before = $this->tenant(fn () => AttendanceSession::query()->sole()->getRawOriginal());
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->put($this->classUrl($withAttendance), $this->classPayload($withAttendance, $destination->id))
            ->assertSessionHasErrors(['school_year_id' => 'Esta turma já tem registros acadêmicos vinculados. O ano letivo não pode ser alterado.']);
        $this->put($this->classUrl($withClosure), $this->classPayload($withClosure, $destination->id))
            ->assertSessionHasErrors(['school_year_id' => 'Esta turma já tem histórico de fechamento ou reabertura. O ano letivo não pode ser alterado.']);
        $this->put($this->classUrl($empty), $this->classPayload($empty, $destination->id))
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($withAttendance, $withClosure, $empty, $destination, $before): void {
            $this->assertSame($withAttendance->school_year_id, $withAttendance->fresh()->school_year_id);
            $this->assertSame($withClosure->school_year_id, $withClosure->fresh()->school_year_id);
            $this->assertSame($destination->id, $empty->fresh()->school_year_id);
            $this->assertSame($before, AttendanceSession::query()->sole()->getRawOriginal());
        });
    }

    public function test_planejamento_em_outra_escola_nao_muda_emissor_nem_snapshot_ja_emitido(): void
    {
        [$student, $current] = $this->tenant(function (): array {
            $year = $this->year(2027, 'active', '2027-02-01', '2027-12-18');
            $class = $this->schoolClass($year, self::ESCOLA_A1, '4º Ano A');
            SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 17]);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Estudante Fictício Histórico']);

            return [$student, $this->enrollment($student, $year, self::ESCOLA_A1, $class->id)];
        });
        $this->login('school_director', [self::ESCOLA_A1]);
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$student->id.'/historico-escolar';
        $this->post($url.'/anteriores', [
            'year' => '2026', 'stage' => '3º ano do Ensino Fundamental', 'school' => 'Escola Externa Fictícia',
            'city' => 'Município Inventado', 'state' => 'SP', 'result' => 'Aprovado', 'frequency' => '98,5',
            'grades' => [['name' => 'Matemática', 'value' => '8,0']],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $prior = $this->tenant(fn () => StudentPriorSchoolYear::query()->sole()->id);
        $this->post($url.'/anteriores/'.$prior.'/confirmar', [
            'expected_revision' => 1, 'confirmation' => '1', 'reason' => 'Conferência fictícia pela direção.',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/emitir', ['operation_id' => (string) Str::uuid()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $issued = $this->tenant(fn () => IssuedDocument::query()->where('kind', 'school_transcript')->sole());
        $before = $issued->getRawOriginal();
        $this->assertSame(TranscriptFingerprint::fromSnapshot($issued->transcript_snapshot), $issued->transcript_sha256);

        $this->tenant(function () use ($student): void {
            $planned = $this->year(2028, 'planned', '2028-02-01', '2028-12-18');
            $class = $this->schoolClass($planned, self::ESCOLA_A2, '5º Ano A');
            SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 18]);
            $this->enrollment($student, $planned, self::ESCOLA_A2, $class->id);
        });
        $this->assertSame($current->id, $this->tenant(fn () => app(SchoolTranscriptBuilder::class)->latestEnrollment($student)?->id));
        $this->assertTrue($this->get($url)->assertOk()->viewData('canIssue'));
        $this->get($url.'/documentos/'.$issued->id)->assertOk();
        $this->login('school_director', [self::ESCOLA_A2]);
        $plannedUrl = str_replace(self::ESCOLA_A1, self::ESCOLA_A2, $url);
        $this->assertFalse($this->get($plannedUrl)->assertOk()->viewData('canIssue'));
        $this->post($plannedUrl.'/emitir', ['operation_id' => (string) Str::uuid()])->assertForbidden();
        $this->assertSame($before, $this->tenant(fn () => $issued->fresh()->getRawOriginal()));
        $this->assertSame($issued->transcript_sha256, $this->tenant(fn () => $issued->fresh()->transcript_sha256));
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools = []): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function year(int $year, string $status, string $start, string $end): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => $year, 'start_date' => $start, 'end_date' => $end, 'status' => $status,
        ]);
    }

    private function yearReadyForCompletion(): SchoolYear
    {
        $year = $this->year(2027, 'active', '2027-02-01', '2027-12-18');
        foreach (AcademicPeriod::query()->where('school_year_id', $year->id)->get() as $period) {
            $period->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício do período.'])->save();
        }

        return $year;
    }

    private function schoolClass(SchoolYear $year, string $school, string $name): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
            'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function enrollment(Student $student, SchoolYear $year, string $school, ?string $class = null): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => $school,
            'school_year_id' => $year->id, 'school_class_id' => $class, 'status' => 'active',
            'started_at' => $year->start_date,
        ]);
    }

    private function classUrl(SchoolClass $class): string
    {
        return '/m/municipio-a/escolas/'.$class->school_id.'/turmas/'.$class->id;
    }

    private function classPayload(SchoolClass $class, string $destination): array
    {
        $token = $this->tenant(fn () => DB::connection('tenant')->table('school_classes')
            ->where('id', $class->id)->selectRaw('xmin::text AS token')->sole()->token);

        return [
            'name' => $class->name, 'stage' => $class->stage, 'modality' => $class->modality,
            'shift' => $class->shift, 'school_year_id' => $destination, 'versao' => $token,
        ];
    }
}
