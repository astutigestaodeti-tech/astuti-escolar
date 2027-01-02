<?php

namespace Tests\Feature\Schools;

use App\Attendance\DailyAttendanceReconciliation;
use App\Models\Platform\TeacherDevice;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolAttendanceTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $classId;

    private string $yearId;

    /** @var list<string> */
    private array $students = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 08:30:00'));

        [$this->yearId, $this->classId] = $this->tenant(function (): array {
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'name' => '2º A',
                'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);

            return [$year->id, $class->id];
        });
        $this->students[] = $this->student('Álvaro Fictício');
        $this->students[] = $this->student('Bruna Fictícia');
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

    private function login(string $role, array $schools = [self::ESCOLA_A1], bool $assigned = true): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        if ($role === 'teacher' && $assigned && in_array(self::ESCOLA_A1, $schools, true)) {
            $this->tenant(function () use ($user): void {
                $staff = StaffMember::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1,
                    'full_name' => 'Docente Fictício Chamada', 'role' => 'teacher', 'status' => 'active',
                    'institutional_email' => $user->email,
                ]);
                ClassTeacherAssignment::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $this->classId,
                    'staff_member_id' => $staff->id, 'starts_on' => '2027-02-01', 'is_main' => false,
                ]);
            });
        }
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function url(string $escola = self::ESCOLA_A1, ?string $classId = null): string
    {
        return '/m/municipio-a/escolas/'.$escola.'/turmas/'.($classId ?? $this->classId).'/chamada';
    }

    private function student(string $name, string $status = 'active', ?string $classId = null, string $schoolId = self::ESCOLA_A1): string
    {
        return $this->tenant(function () use ($name, $status, $classId, $schoolId): string {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $name]);
            StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id,
                'school_id' => $schoolId, 'school_year_id' => $this->yearId,
                'school_class_id' => $classId ?? $this->classId, 'status' => $status,
            ]);

            return $student->id;
        });
    }

    private function payload(string $date = '2027-04-15', array $statuses = [], array $notes = []): array
    {
        $marks = [];
        foreach ($this->students as $id) {
            $marks[$id] = [
                'situacao' => $statuses[$id] ?? 'present',
                'observacao' => $notes[$id] ?? '',
            ];
        }

        return ['data' => $date, 'presencas' => $marks];
    }

    private function seedAttendance(string $date, array $statuses): void
    {
        $this->tenant(function () use ($date, $statuses): void {
            $session = AttendanceSession::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->classId,
                'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id,
                'recorded_at' => now(),
            ]);
            foreach ($statuses as $studentId => $status) {
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $studentId, 'status' => $status,
                ]);
            }
        });
    }

    public function test_professor_registra_hoje_em_poucos_toques_com_foto_e_resumo(): void
    {
        $this->login('teacher');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId)
            ->assertOk()->assertSee('Fazer chamada de hoje');
        $this->get($this->url())->assertOk()
            ->assertSeeInOrder(['Álvaro Fictício', 'Bruna Fictícia'])
            ->assertSee('foto-id-pequena')
            ->assertSee('Salvar chamada')
            ->assertSee('value="present" checked', false)
            ->assertDontSee('Trocar foto');

        $this->post($this->url(), $this->payload(statuses: [$this->students[1] => 'absent']))
            ->assertRedirect();
        $this->get($this->url())->assertOk()->assertSee('1 presente, 1 falta');
        $saved = $this->tenant(fn () => [
            AttendanceSession::query()->count(),
            AttendanceMark::query()->orderBy('student_id')->pluck('status')->sort()->values()->all(),
        ]);
        $this->assertSame(1, $saved[0]);
        $this->assertSame(['absent', 'present'], $saved[1]);
    }

    public function test_mesma_data_corrige_sem_duplicar_e_registra_auditoria_sem_observacao(): void
    {
        $this->login('teacher');
        $this->post($this->url(), $this->payload())->assertRedirect();
        $note = 'Dado médico fictício sigiloso que não deve entrar na auditoria';
        $this->post($this->url(), $this->payload(
            statuses: [$this->students[0] => 'justified'],
            notes: [$this->students[0] => $note],
        ))->assertRedirect();

        $this->assertSame(1, $this->tenant(fn (): int => AttendanceSession::query()->count()));
        $this->assertSame(2, $this->tenant(fn (): int => AttendanceMark::query()->count()));
        $this->assertSame($note, $this->tenant(fn (): ?string => AttendanceMark::query()
            ->where('student_id', $this->students[0])->first()?->observation));
        $audits = $this->tenant(fn () => AuditLog::query()->whereIn('auditable_type', [AttendanceMark::class, AttendanceSession::class])->get());
        $this->assertTrue($audits->contains(fn ($log): bool => $log->action === 'attendance_session.created'));
        $this->assertTrue($audits->contains(fn ($log): bool => $log->action === 'attendance_session.corrected'));
        $this->assertTrue($audits->contains(fn ($log): bool => $log->action === 'attendance_mark.updated'));
        $this->assertStringNotContainsString($note, $audits->toJson());
        $this->get($this->url())->assertOk()->assertDontSee($note);
        $this->post($this->url(), $this->payload(statuses: [$this->students[0] => 'justified']))->assertRedirect();
        $this->assertSame($note, $this->tenant(fn (): ?string => AttendanceMark::query()->where('student_id', $this->students[0])->sole()->observation));
        $this->assertSame('justified', $this->tenant(fn (): string => AttendanceMark::query()->where('student_id', $this->students[0])->sole()->status));
    }

    public function test_outra_escola_nao_consulta_e_professor_sem_atribuicao_so_consulta(): void
    {
        $this->login('teacher', [self::ESCOLA_A2]);
        $this->get($this->url())->assertForbidden();
        $this->post($this->url(), $this->payload())->assertForbidden();
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceSession::query()->count()));

        // Plano 2: professor sem atribuição não abre a chamada de turma alheia, nem para consultar.
        $this->login('teacher', [self::ESCOLA_A1], assigned: false);
        $this->get($this->url())->assertForbidden();
        $this->post($this->url(), $this->payload())->assertForbidden();
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceSession::query()->count()));
        $this->get($this->url(self::ESCOLA_A2))->assertForbidden();
    }

    public function test_data_futura_e_aluno_de_outra_turma_sao_recusados(): void
    {
        $this->login('school_director');
        $this->post($this->url(), $this->payload(date: '2027-04-16'))->assertSessionHasErrors('data');
        $this->get($this->url().'?data=2027-04-16')->assertSessionHasErrors('data');

        $otherClassId = $this->tenant(fn (): string => SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $this->yearId,
            'name' => '3º B', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'shift' => 'Tarde', 'status' => 'active',
        ])->id);
        $otherStudent = $this->student('Aluno de outra turma fictício', classId: $otherClassId);
        $data = $this->payload();
        $data['presencas'][$otherStudent] = ['situacao' => 'present'];
        $this->post($this->url(), $data)->assertSessionHasErrors('presencas');
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceSession::query()->count()));
        $this->get($this->url())->assertDontSee('Aluno de outra turma fictício');
    }

    public function test_aluno_sem_matricula_ativa_fica_fora_e_nao_aceita_marca_falsa(): void
    {
        $inactive = $this->student('Transferido fictício', status: 'transferred');
        $this->login('teacher');
        $this->get($this->url())->assertDontSee('Transferido fictício');
        $data = $this->payload();
        $data['presencas'][$inactive] = ['situacao' => 'absent'];
        $this->post($this->url(), $data)->assertSessionHasErrors('presencas');
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceSession::query()->count()));
    }

    public function test_correcao_passada_exige_gestao_motivo_e_segundo_fator_recente(): void
    {
        $this->seedAttendance('2027-04-14', array_fill_keys($this->students, 'present'));
        $this->login('teacher');
        $past = $this->payload('2027-04-14', [$this->students[0] => 'absent']);
        $this->post($this->url().'/corrigir', [...$past, 'motivo' => 'Revisão administrativa fictícia de presença.'])
            ->assertForbidden();
        $this->post($this->url(), $past)->assertSessionHasErrors('data');

        $this->login('school_director');
        $this->get($this->url().'?data=2027-04-14')->assertOk()->assertSee('Motivo da correção');
        $this->post($this->url().'/corrigir', $past)->assertSessionHasErrors('motivo');
        $this->post($this->url().'/corrigir', [...$past, 'motivo' => 'curto'])->assertSessionHasErrors('motivo');

        $this->travel(16)->minutes();
        $this->from($this->url().'?data=2027-04-14')->post($this->url().'/corrigir', [
            ...$past, 'motivo' => 'Conferência administrativa realizada depois da chamada.',
        ])->assertRedirect('/seguranca/segundo-fator/desafio');
        $this->assertSame('present', $this->tenant(fn (): string => AttendanceMark::query()
            ->where('student_id', $this->students[0])->sole()->status));

        $this->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
        $this->get($this->url().'?data=2027-04-14')->assertOk()
            ->assertSee('Conferência administrativa realizada depois da chamada.');
        $this->post($this->url().'/corrigir', [
            ...$past, 'motivo' => 'Conferência administrativa realizada depois da chamada.',
        ])->assertRedirect();
        $this->assertSame('absent', $this->tenant(fn (): string => AttendanceMark::query()
            ->where('student_id', $this->students[0])->sole()->status));
        $audit = $this->tenant(fn () => AuditLog::query()->where('action', 'attendance_session.corrected')->sole());
        $this->assertSame('[REDACTED]', $audit->after['correction_reason']);
    }

    public function test_data_fora_do_ano_sem_chamada_nao_mostra_ninguem_presente(): void
    {
        // Auditoria de 02/01/2027 (AU-009): a tela marcava todos como presentes.
        $this->student('Aluno Fictício Fora do Ano');
        $this->login('school_director');
        $page = $this->get($this->url().'?data=2027-01-20')->assertOk()->assertSee('Data fora do ano letivo')
            ->assertSee('Chamada não registrada')->assertSee('chamada registrada em 20/01/2027');
        $this->assertStringNotContainsString('value="present" checked', $page->getContent());
    }

    public function test_data_passada_sem_chamada_nao_cria_registro_retroativo(): void
    {
        $this->login('school_director');
        $this->post($this->url().'/corrigir', [
            ...$this->payload('2027-04-14'), 'motivo' => 'Correção de chamada que ainda não existe.',
        ])->assertSessionHasErrors('data');
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceSession::query()->count()));
    }

    public function test_calcula_percentual_no_mes_alerta_de_tres_faltas_e_sem_registros(): void
    {
        $third = $this->student('Sem chamadas fictício');
        $days = ['2027-04-03', '2027-04-04', '2027-04-05', '2027-04-06'];
        foreach ($days as $i => $day) {
            $this->seedAttendance($day, [
                $this->students[0] => $i < 2 ? 'present' : 'absent',
                $this->students[1] => $i === 0 ? 'present' : 'justified',
            ]);
        }
        $this->login('teacher');

        $response = $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId)->assertOk();
        $response->assertSee('Frequência no mês')->assertSee('50%')
            ->assertSee('Abaixo de 75%')->assertSee('Atenção: 3 faltas seguidas')
            ->assertSee('Sem chamadas');
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceMark::query()->where('student_id', $third)->count()));
    }

    public function test_segundo_fator_nao_confirmado_impede_gravacao(): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, 'teacher', [self::ESCOLA_A1]);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post($this->url(), $this->payload())
            ->assertRedirect('/seguranca/segundo-fator/desafio');
        $this->assertSame(0, $this->tenant(fn (): int => AttendanceSession::query()->count()));
    }

    public function test_banco_impede_sessao_duplicada_para_mesma_turma_e_data(): void
    {
        $this->seedAttendance('2027-04-14', array_fill_keys($this->students, 'present'));
        $this->expectException(QueryException::class);
        $this->tenant(fn () => AttendanceSession::query()->create([
            'id' => (string) Str::uuid(), 'school_class_id' => $this->classId,
            'attendance_date' => '2027-04-14', 'recorded_by' => $this->auditFixtureUser->id,
            'recorded_at' => now(),
        ]));
    }

    public function test_banco_recusa_situacao_de_presenca_fora_da_lista(): void
    {
        $this->seedAttendance('2027-04-14', array_fill_keys($this->students, 'present'));
        $sessionId = $this->tenant(fn (): string => AttendanceSession::query()->sole()->id);
        $extra = $this->student('Terceiro aluno fictício');
        $this->expectException(QueryException::class);
        $this->tenant(fn () => AttendanceMark::query()->create([
            'id' => (string) Str::uuid(), 'attendance_session_id' => $sessionId,
            'student_id' => $extra, 'status' => 'unknown',
        ]));
    }

    public function test_frequencia_na_turma_nao_consulta_por_aluno(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->students[] = $this->student('Fictício '.$i);
        }
        $this->seedAttendance('2027-04-13', array_fill_keys($this->students, 'present'));
        $this->login('school_secretary');
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            if ($query->connectionName === 'tenant') {
                $queries[] = $query->sql;
            }
        });
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->classId)->assertOk();
        $attendanceQueries = array_filter($queries, function (string $sql): bool {
            return preg_match('/from\\s+"?attendance_(?:sessions|marks)"?/i', $sql) === 1;
        });
        $this->assertLessThanOrEqual(4, count($attendanceQueries));
    }

    private function device(): array
    {
        return $this->postJson('/m/municipio-a/diario/aparelhos', ['name' => 'Celular fictício'])->assertCreated()->json();
    }

    private function offlinePayload(array $device, int $version = 0, ?string $operation = null): array
    {
        return [
            'operation_id' => $operation ?? (string) Str::uuid(), 'device_id' => $device['device']['id'],
            'known_version' => $version, 'declared_at' => now()->toIso8601String(),
            'data' => today()->toDateString(), 'presencas' => array_fill_keys($this->students, ['situacao' => 'present']),
        ];
    }

    private function sync(array $device, array $payload): TestResponse
    {
        return $this->postJson($this->url().'/sincronizar', $payload, ['X-Astuti-Device-Key' => $device['device_key']]);
    }

    public function test_offline_idempotencia_conflito_e_versao_online_sem_observacoes(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $payload = $this->offlinePayload($device);
        $response = $this->sync($device, $payload)->assertOk()->assertJsonPath('status', 'applied')->assertJsonPath('result_version', 1);
        $before = $this->tenant(fn () => [AttendanceSession::query()->get()->toArray(), AttendanceMark::query()->get()->toArray(), AuditLog::query()->count()]);
        $this->sync($device, $payload)->assertOk()->assertExactJson($response->json());
        $this->assertSame($before, $this->tenant(fn () => [AttendanceSession::query()->get()->toArray(), AttendanceMark::query()->get()->toArray(), AuditLog::query()->count()]));
        $note = 'Observação fictícia não sincronizável';
        $this->post($this->url(), $this->payload(statuses: [$this->students[0] => 'absent'], notes: [$this->students[0] => $note]))->assertRedirect();
        $this->assertSame(2, $this->tenant(fn () => AttendanceSession::query()->sole()->version));
        $conflict = $this->offlinePayload($device, 1);
        $before = $this->tenant(fn () => [AttendanceSession::query()->get()->toArray(), AttendanceMark::query()->get()->toArray()]);
        $beforeApuracao = $this->tenant(function (): array {
            $class = SchoolClass::query()->with('schoolYear')->findOrFail($this->classId);

            return app(DailyAttendanceReconciliation::class)->forClasses(collect([$class]), $class->schoolYear, today(), today(), today(), true)[$class->id]['totals'];
        });
        $result = $this->sync($device, $conflict)->assertConflict()->assertJsonPath('status', 'review')->assertJsonPath('result_version', 2)->assertJsonMissingPath('review_marks');
        $this->sync($device, $conflict)->assertConflict()->assertExactJson($result->json());
        $this->assertSame($before, $this->tenant(fn () => [AttendanceSession::query()->get()->toArray(), AttendanceMark::query()->get()->toArray()]));
        $afterApuracao = $this->tenant(function (): array {
            $class = SchoolClass::query()->with('schoolYear')->findOrFail($this->classId);

            return app(DailyAttendanceReconciliation::class)->forClasses(collect([$class]), $class->schoolYear, today(), today(), today(), true)[$class->id]['totals'];
        });
        $this->assertSame($beforeApuracao['marks'], $afterApuracao['marks']);
        $this->assertSame($beforeApuracao['present'], $afterApuracao['present']);
        $this->assertSame(1, $afterApuracao['review']);
        $bad = $this->offlinePayload($device, 2);
        $bad['presencas'][$this->students[0]]['observacao'] = 'Não pode entrar no endpoint';
        $this->sync($device, $bad)->assertUnprocessable();
        $bad = $this->offlinePayload($device, 2);
        $bad['presencas']['Texto fictício não permitido'] = ['situacao' => 'present'];
        $this->sync($device, $bad)->assertUnprocessable();
        $this->tenant(function () use ($payload, $device, $note, $conflict): void {
            $this->assertSame(2, AttendanceOperation::query()->count());
            $this->assertNull(AttendanceOperation::query()->findOrFail($payload['operation_id'])->review_marks);
            $this->assertEqualsCanonicalizing(collect($conflict['presencas'])->map(fn (array $mark, string $id): array => ['student_id' => $id, 'status' => $mark['situacao']])->values()->all(), AttendanceOperation::query()->findOrFail($conflict['operation_id'])->review_marks);
            $this->assertArrayNotHasKey('review_marks', AuditLog::query()->where('action', 'attendance_operation.review')->sole()->after);
            $event = AuditLog::query()->where('action', 'attendance_operation.applied')->sole();
            $this->assertSame($payload['operation_id'], $event->after['operation_id']);
            $this->assertSame($device['device']['id'], $event->after['device_id']);
            $this->assertSame(auth()->id(), $event->user_id);
            $this->assertStringNotContainsString($note, AuditLog::query()->get()->toJson());
            $this->assertStringNotContainsString($device['device_key'], AuditLog::query()->get()->toJson());
            $this->assertArrayNotHasKey('presencas', $event->after);
        });
    }

    public function test_justificativa_conferida_preserva_marca_na_sincronizacao_e_conferencia_offline(): void
    {
        $this->tenant(function (): void {
            foreach (StudentEnrollment::query()->whereIn('student_id', $this->students)->get() as $entry) {
                $entry->update(['started_at' => '2027-02-01']);
            }
        });
        $this->login('teacher');
        $teacher = auth()->user();
        $device = $this->device();
        $initial = $this->offlinePayload($device);
        $initial['presencas'][$this->students[0]] = ['situacao' => 'absent'];
        $this->sync($device, $initial)->assertOk()->assertJsonPath('result_version', 1);
        [$entry, $markId, $sessionId] = $this->tenant(function (): array {
            $mark = AttendanceMark::query()->where('student_id', $this->students[0])->sole();

            return [StudentEnrollment::query()->where('student_id', $this->students[0])->sole()->id, $mark->id, $mark->attendance_session_id];
        });
        $this->login('school_secretary');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->students[0].'/justificativas-faltas';
        $this->post($url, ['enrollment' => $entry, 'starts_on' => today()->toDateString(), 'ends_on' => today()->toDateString(),
            'document_type' => 'declaration', 'protocol' => 'FICT-OFFLINE-1', 'received_on' => today()->toDateString()])
            ->assertRedirect()->assertSessionHasNoErrors();
        $justification = $this->tenant(fn (): string => DB::connection('tenant')->table('absence_justifications')->sole()->id);
        $this->post($url.'/'.$justification, ['version' => 1, 'status' => 'confirmed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($markId, $sessionId): void {
            $mark = AttendanceMark::query()->findOrFail($markId);
            $this->assertSame('justified', $mark->status);
            $this->assertNotNull($mark->absence_justification_revision_id);
            $this->assertSame($sessionId, $mark->attendance_session_id);
            $this->assertSame(2, $mark->session->version);
        });
        // A mesma conta retorna com código novo: TOTP anterior é de uso único.
        $this->travel(31)->seconds();
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect()->assertSessionHasNoErrors();
        $stale = $this->offlinePayload($device, 1);
        $this->sync($device, $stale)->assertConflict()->assertJsonPath('status', 'review')->assertJsonPath('result_version', 2);
        $this->assertSame('justified', $this->tenant(fn (): string => AttendanceMark::query()->findOrFail($markId)->status));

        $this->login('school_director');
        $review = $this->managementUrl(self::ESCOLA_A1).'/conferencia/'.$stale['operation_id'];
        $this->post($review, ['decision' => 'all', 'version' => 2, 'motivo' => 'Conferência administrativa fictícia'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($markId, $sessionId): void {
            $mark = AttendanceMark::query()->findOrFail($markId);
            $this->assertSame('present', $mark->status);
            $this->assertNull($mark->absence_justification_revision_id);
            $this->assertSame($sessionId, $mark->attendance_session_id);
            $this->assertSame(3, $mark->session->version);
        });
        // A mesma conta retorna com código novo: TOTP anterior é de uso único.
        $this->travel(31)->seconds();
        $this->actingAs($teacher)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect()->assertSessionHasNoErrors();
        $fresh = $this->offlinePayload($device, 3);
        $fresh['presencas'][$this->students[0]] = ['situacao' => 'justified'];
        $receipt = $this->sync($device, $fresh)->assertOk()->assertJsonPath('status', 'applied')->assertJsonPath('result_version', 4);
        $this->sync($device, $fresh)->assertOk()->assertExactJson($receipt->json());

        $this->login('school_secretary');
        $this->post($url.'/'.$justification, ['version' => 2, 'status' => 'refused', 'refusal_reason' => 'withdrawn'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($markId, $sessionId): void {
            $mark = AttendanceMark::query()->findOrFail($markId);
            $this->assertSame('justified', $mark->status);
            $this->assertNull($mark->absence_justification_revision_id);
            $this->assertSame($sessionId, $mark->attendance_session_id);
            $this->assertSame(4, $mark->session->version);
            $this->assertSame(2, AttendanceMark::query()->count());
            $this->assertSame(1, AttendanceSession::query()->count());
            $effect = DB::connection('tenant')->table('absence_justification_effects')->sole();
            $this->assertSame($markId, $effect->attendance_mark_id);
            $this->assertSame('absent', $effect->before_status);
            $this->assertSame('justified', $effect->after_status);
            $this->assertSame(3, DB::connection('tenant')->table('absence_justification_revisions')->count());
        });
    }

    public function test_offline_aparelhos_proprios_revogacao_expiracao_e_desativacao(): void
    {
        $this->login('teacher');
        $this->travel(16)->minutes();
        $this->postJson('/m/municipio-a/diario/aparelhos', ['name' => 'Celular fictício'])->assertForbidden();
        $this->assertSame(0, TeacherDevice::query()->count());
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();
        $firstUser = auth()->user();
        $first = $this->device();
        $this->getJson('/m/municipio-a/diario/aparelhos')->assertOk()->assertJsonCount(1, 'devices')->assertJsonMissingPath('devices.0.key_hash');
        $this->login('teacher');
        $this->postJson('/m/municipio-a/diario/aparelhos/'.$first['device']['id'].'/revogar')->assertNotFound();
        $this->sync($first, $this->offlinePayload($first))->assertForbidden();
        $second = $this->device();
        $this->postJson('/m/municipio-a/diario/aparelhos/'.$second['device']['id'].'/revogar')->assertOk();
        $this->sync($second, $this->offlinePayload($second))->assertForbidden();
        $third = $this->device();
        $this->travel(73)->hours();
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $this->sync($third, $this->offlinePayload($third))->assertForbidden();
        $firstUser->update(['status' => 'inactive']);
        $this->assertNotNull(TeacherDevice::query()->findOrFail($first['device']['id'])->revoked_at);
        $this->assertSame('user_disabled', TeacherDevice::query()->findOrFail($first['device']['id'])->revoke_reason);
        $firstUser->update(['status' => 'active']);
        $this->assertNotNull(TeacherDevice::query()->findOrFail($first['device']['id'])->revoked_at);
        $this->assertSame(0, $this->tenant(fn () => AttendanceSession::query()->count()));
    }

    public function test_offline_captura_passada_validade_e_rechecagem_da_atribuicao(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $payload = $this->offlinePayload($device);
        $this->travel(1)->days();
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $this->sync($device, $payload)->assertOk();
        $this->post($this->url(), $this->payload('2027-04-15'))->assertSessionHasErrors('data');
        $next = $this->offlinePayload($device);
        $this->tenant(fn () => ClassTeacherAssignment::query()->update(['ends_on' => '2027-04-15']));
        $this->sync($device, $next)->assertForbidden()->assertJsonPath('status', 'refused')->assertJsonMissingPath('review_marks');
        $this->assertNull($this->tenant(fn () => AttendanceOperation::query()->findOrFail($next['operation_id'])->review_marks));
        $this->assertSame(1, $this->tenant(fn () => AttendanceSession::query()->count()));
        $this->tenant(fn () => ClassTeacherAssignment::query()->update(['starts_on' => today()->toDateString(), 'ends_on' => null]));
        $past = $payload;
        $past['operation_id'] = (string) Str::uuid();
        $past['known_version'] = 1;
        $this->sync($device, $past)->assertForbidden()->assertJsonPath('status', 'refused');
        $this->assertSame(1, $this->tenant(fn () => AttendanceSession::query()->sole()->version));
    }

    public function test_offline_recusa_periodo_ano_fechado_e_captura_fora_do_prazo(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $future = $this->offlinePayload($device);
        $future['data'] = today()->addDay()->toDateString();
        $this->sync($device, $future)->assertUnprocessable();
        $past = $this->offlinePayload($device);
        $past['data'] = '2027-01-31';
        $past['declared_at'] = now()->setDate(2027, 1, 31)->toIso8601String();
        $this->sync($device, $past)->assertUnprocessable();
        $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->update(['end_date' => '2027-04-14']));
        $this->sync($device, $this->offlinePayload($device))->assertUnprocessable()->assertJsonPath('status', 'refused');
        $this->tenant(fn () => SchoolYear::query()->findOrFail($this->yearId)->update(['end_date' => '2027-12-18']));
        $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $this->yearId)
            ->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())->update([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
            ]));
        $this->sync($device, $this->offlinePayload($device))->assertUnprocessable()->assertJsonPath('status', 'refused');
        $this->tenant(function (): void {
            AcademicPeriod::query()->where('school_year_id', $this->yearId)->update(['closed_at' => null, 'closed_by' => null, 'close_reason' => null]);
            ClassYearClosure::query()->findOrFail($this->classId)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Ano fictício fechado',
            ])->save();
        });
        $this->sync($device, $this->offlinePayload($device))->assertUnprocessable()->assertJsonPath('status', 'refused');
        $this->assertSame(0, $this->tenant(fn () => AttendanceSession::query()->count()));
        $this->assertSame(0, $this->tenant(fn () => AttendanceMark::query()->count()));
    }

    public function test_casca_diario_turmas_hoje_manifesto_e_isolamento(): void
    {
        $this->login('teacher');
        $teacher = auth()->user();
        $this->tenant(function () use ($teacher): void {
            $staff = StaffMember::query()->where('institutional_email', $teacher->email)->sole();
            foreach ([
                ['Turma futura fictícia', self::ESCOLA_A1, '2027-04-16', null],
                ['Turma encerrada fictícia', self::ESCOLA_A1, '2027-02-01', '2027-04-14'],
                ['Turma alheia fictícia', self::ESCOLA_A2, '2027-02-01', null],
            ] as [$name, $school, $start, $end]) {
                $class = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $this->yearId,
                    'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                ClassTeacherAssignment::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $class->id, 'staff_member_id' => $staff->id,
                    'starts_on' => $start, 'ends_on' => $end, 'is_main' => false,
                ]);
            }
        });
        $url = '/m/municipio-a/diario';
        $response = $this->get($url)->assertOk()->assertSee('Astuti Diário')->assertSee('2º A')
            ->assertSee($this->url(), false)->assertSee('#conteudo-aula')
            ->assertDontSee('Turma futura fictícia')->assertDontSee('Turma encerrada fictícia')->assertDontSee('Turma alheia fictícia')
            ->assertDontSee('Álvaro Fictício')->assertDontSee('Bruna Fictícia')->assertSee('armazenamento persistente');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("script-src 'self';", $response->headers->get('Content-Security-Policy'));
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $response->getContent());
        $this->assertCount(1, $response->viewData('classes'));
        $manifest = $this->get('/diario-manifesto/municipio-a.webmanifest')->assertOk()
            ->assertHeader('Content-Type', 'application/manifest+json')
            ->assertJsonPath('name', 'Astuti Diário')->assertJsonPath('display', 'standalone')
            ->assertJsonPath('start_url', $url)->assertJsonPath('scope', '/m/municipio-a/')->assertJsonCount(2, 'icons')->json();
        foreach ($manifest['icons'] as $icon) {
            $size = getimagesize(public_path(ltrim($icon['src'], '/')));
            $this->assertSame($icon['sizes'], $size[0].'x'.$size[1]);
            $this->assertSame('image/png', $size['mime']);
        }
        $this->login('teacher', assigned: false);
        $this->get($url)->assertOk()->assertSee('Nenhuma turma atribuída para hoje')->assertDontSee('2º A');
        $this->login('teacher', [self::ESCOLA_A2]);
        $this->get($url)->assertOk()->assertDontSee('2º A')->assertDontSee('Turma alheia fictícia');
        foreach (['school_director', 'school_secretary', 'municipal_manager'] as $role) {
            $this->login($role);
            $this->get($url)->assertForbidden();
        }
    }

    public function test_casca_diario_retorna_apos_login_e_reconfirmacao_sem_repetir_post(): void
    {
        $this->login('teacher');
        $user = auth()->user();
        $url = '/m/municipio-a/diario';
        $this->travel(16)->minutes();
        $this->get($url.'/reconfirmar')->assertRedirect('/seguranca/segundo-fator/desafio');
        $this->assertSame($url, session('url.intended'));
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect($url);
        $this->get($url)->assertOk();
        $this->travel(13)->hours();
        $this->get($url)->assertRedirect('/seguranca/segundo-fator/desafio');
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect($url);
        $this->post('/logout')->assertRedirect('/login');
        $this->get($url)->assertRedirect('/login');
        $this->post('/login', ['email' => $user->email, 'password' => 'SenhaForteDeTeste123!'])->assertRedirect('/seguranca/segundo-fator/desafio');
        $this->travel(1)->minutes();
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect($url);
        $this->get($url)->assertOk();
        $this->assertSame(0, TeacherDevice::query()->count());
        $this->assertSame(0, $this->tenant(fn () => AttendanceSession::query()->count()));
    }

    public function test_lista_offline_contrato_minimo_janela_versoes_e_escopo(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $this->seedAttendance('2027-04-15', array_fill_keys($this->students, 'present'));
        $this->tenant(function (): void {
            SchoolCalendarDay::query()->create([
                'id' => (string) Str::uuid(), 'school_year_id' => $this->yearId,
                'school_id' => self::ESCOLA_A1, 'date' => '2027-04-16',
                'kind' => 'holiday', 'description' => 'Feriado fictício não exportado',
            ]);
            SchoolCalendarDay::query()->create([
                'id' => (string) Str::uuid(), 'school_year_id' => $this->yearId,
                'school_id' => null, 'date' => '2027-04-17',
                'kind' => 'extra_school_day', 'description' => 'Reposição fictícia não exportada',
            ]);
        });
        $this->student('Aluno cancelado fictício', 'cancelled');
        $url = $this->url().'/lista-offline?device_id='.$device['device']['id'];
        $headers = ['X-Astuti-Device-Key' => $device['device_key']];
        $response = $this->getJson($url, $headers)->assertOk();
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $json = $response->json();
        // Contrato fechado: falha inclusive se for acrescentado qualquer
        // campo proibido na seção 3 do desenho (CPF, foto, saúde, Censo,
        // contatos, responsáveis, observação, deficiência e demais dados).
        $this->assertSame(['school', 'class', 'timezone', 'valid_until', 'days'], array_keys($json));
        $this->assertSame(['id', 'name'], array_keys($json['school']));
        $this->assertSame(['id', 'name'], array_keys($json['class']));
        $this->assertSame(self::ESCOLA_A1, $json['school']['id']);
        $this->assertSame($this->classId, $json['class']['id']);
        $this->assertSame(config('app.timezone'), $json['timezone']);
        $this->assertSame($device['device']['offline_valid_until'], Carbon::parse($json['valid_until'])->toJSON());
        $this->assertSame(['2027-04-15', '2027-04-16', '2027-04-17', '2027-04-18'], array_column($json['days'], 'date'));
        $this->assertSame([1, 0, 0, 0], array_column($json['days'], 'version'));
        $this->assertSame([true, false, true, false], array_column($json['days'], 'school_day'));
        foreach ($json['days'] as $day) {
            $this->assertSame(['date', 'school_day', 'closed', 'version', 'students'], array_keys($day));
            $this->assertFalse($day['closed']);
            $this->assertCount(2, $day['students']);
            $this->assertEqualsCanonicalizing($this->students, array_column($day['students'], 'id'));
            foreach ($day['students'] as $student) {
                $this->assertSame(['id', 'name'], array_keys($student));
                $this->assertContains($student['name'], ['Álvaro Fictício', 'Bruna Fictícia']);
            }
        }
        $this->getJson($url)->assertForbidden();
        $this->getJson($url, ['X-Astuti-Device-Key' => str_repeat('a', 64)])->assertForbidden();
        $this->getJson($this->url(self::ESCOLA_A2).'/lista-offline?device_id='.$device['device']['id'], $headers)->assertForbidden();
        $this->tenant(fn () => ClassTeacherAssignment::query()->update(['ends_on' => '2027-04-14']));
        $this->getJson($url, $headers)->assertForbidden();
        $this->login('teacher', assigned: false);
        $other = $this->device();
        $this->getJson($url, $headers)->assertForbidden();
        $this->getJson($this->url().'/lista-offline?device_id='.$other['device']['id'], ['X-Astuti-Device-Key' => $other['device_key']])->assertForbidden();
        $this->login('school_director');
        $this->getJson($url, $headers)->assertForbidden();
    }

    public function test_lista_offline_exige_segundo_fator_e_retorna_json_sem_accept(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $this->travel(13)->hours();
        $url = $this->url().'/lista-offline?device_id='.$device['device']['id'];
        $this->get($url, ['X-Astuti-Device-Key' => $device['device_key']])->assertForbidden()
            ->assertJsonStructure(['message']);
    }

    public function test_offline_matriculas_na_data_da_aula_e_divergencia_em_conferencia(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $payload = $this->offlinePayload($device);
        $this->travel(1)->days();
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $this->tenant(fn () => StudentEnrollment::query()->where('student_id', $this->students[0])->sole()
            ->update(['status' => 'transferred', 'ended_at' => '2027-04-15']));
        $new = $this->student('Novo aluno fictício');
        $this->tenant(fn () => StudentEnrollment::query()->where('student_id', $new)->sole()->update(['started_at' => '2027-04-16']));
        $roster = $this->getJson($this->url().'/lista-offline?device_id='.$device['device']['id'], [
            'X-Astuti-Device-Key' => $device['device_key'],
        ])->assertOk()->json('days');
        $this->assertEqualsCanonicalizing($this->students, array_column($roster[0]['students'], 'id'));
        $this->assertEqualsCanonicalizing([$this->students[1], $new], array_column($roster[1]['students'], 'id'));
        $this->sync($device, $payload)->assertOk()->assertJsonPath('status', 'applied');
        $this->tenant(function (): void {
            $this->assertSame(2, AttendanceMark::query()->count());
            $this->assertEqualsCanonicalizing($this->students, AttendanceMark::query()->pluck('student_id')->all());
        });

        $before = $this->tenant(fn () => [AttendanceSession::query()->get()->toArray(), AttendanceMark::query()->get()->toArray(),
            AuditLog::query()->whereIn('action', ['attendance_mark.created', 'attendance_mark.updated', 'attendance_session.created', 'attendance_session.corrected'])->count()]);
        $wrong = $payload;
        $wrong['operation_id'] = (string) Str::uuid();
        $wrong['known_version'] = 1;
        unset($wrong['presencas'][$this->students[0]]);
        $wrong['presencas'][$new] = ['situacao' => 'absent'];
        $receipt = $this->sync($device, $wrong)->assertConflict()->assertJsonPath('status', 'review')
            ->assertJsonPath('result_code', 'roster_conflict')->assertJsonPath('result_version', 1);
        $this->sync($device, $wrong)->assertConflict()->assertExactJson($receipt->json());
        $this->assertSame($before, $this->tenant(fn () => [AttendanceSession::query()->get()->toArray(), AttendanceMark::query()->get()->toArray(),
            AuditLog::query()->whereIn('action', ['attendance_mark.created', 'attendance_mark.updated', 'attendance_session.created', 'attendance_session.corrected'])->count()]));
        $this->tenant(function () use ($wrong): void {
            $operation = AttendanceOperation::query()->findOrFail($wrong['operation_id']);
            $this->assertSame('review', $operation->status);
            $this->assertEqualsCanonicalizing(collect($wrong['presencas'])->map(fn (array $mark, string $id): array => ['student_id' => $id, 'status' => $mark['situacao']])->values()->all(), $operation->review_marks);
            $event = AuditLog::query()->where('action', 'attendance_operation.review')->sole();
            $this->assertSame($wrong['operation_id'], $event->after['operation_id']);
            $this->assertSame('roster_conflict', $event->after['result_code']);
            $this->assertArrayNotHasKey('review_marks', $event->after);
            $this->assertArrayNotHasKey('presencas', $event->after);
        });
        // Online continua comparando a lista ativa atual, não a histórica.
        $this->post($this->url(), $this->payload('2027-04-16'))->assertSessionHasErrors('presencas');
        $this->assertSame(1, $this->tenant(fn () => AttendanceSession::query()->count()));
    }

    public function test_offline_lista_capturada_antes_da_troca_vai_para_revisao_sem_criar_marca(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $url = $this->url().'/lista-offline?device_id='.$device['device']['id'];
        $roster = $this->getJson($url, ['X-Astuti-Device-Key' => $device['device_key']])->assertOk()->json('days');
        $this->assertEqualsCanonicalizing($this->students, array_column($roster[0]['students'], 'id'));
        $this->tenant(function (): void {
            $other = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $this->yearId, 'name' => 'Turma B fictícia', 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
            StudentEnrollment::query()->where('student_id', $this->students[0])->sole()->update(['school_class_id' => $other->id]);
        });
        $this->travel(1)->days();
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $payload = $this->offlinePayload($device);
        $response = $this->sync($device, $payload)->assertConflict()->assertJsonPath('status', 'review')->assertJsonPath('result_code', 'roster_conflict');
        $this->sync($device, $payload)->assertConflict()->assertExactJson($response->json());
        $this->tenant(function (): void {
            $this->assertSame(0, AttendanceMark::query()->count());
            $this->assertSame(0, AttendanceSession::query()->count());
            $this->assertSame(1, AttendanceOperation::query()->where('status', 'review')->count());
        });
    }

    private function managementUrl(?string $school = null): string
    {
        return $school === null ? '/m/municipio-a/diario/gestao' : '/m/municipio-a/escolas/'.$school.'/diario-offline';
    }

    public function test_painel_offline_escopo_revogacao_e_segundo_fator(): void
    {
        $this->login('teacher');
        $owner = auth()->user();
        $first = $this->postJson('/m/municipio-a/diario/aparelhos', ['name' => 'Aparelho da Unidade A'])->assertCreated()->json();
        $this->login('teacher', [self::ESCOLA_A2], false);
        $other = $this->postJson('/m/municipio-a/diario/aparelhos', ['name' => 'Aparelho da outra unidade'])->assertCreated()->json();
        $this->get($this->managementUrl())->assertForbidden();
        $this->login('school_secretary');
        $this->get($this->managementUrl())->assertForbidden();
        $this->get($this->managementUrl(self::ESCOLA_A1))->assertForbidden();

        $this->login('school_director');
        $director = auth()->id();
        $school = $this->managementUrl(self::ESCOLA_A1);
        $this->get($this->managementUrl())->assertOk()->assertSee('Unidade A')->assertDontSee('Outra Unidade A');
        $page = $this->get($school)->assertOk()->assertSee('Aparelho da Unidade A')
            ->assertDontSee('Aparelho da outra unidade')->assertDontSee($first['device_key'])->assertDontSee('Salvar validade');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->get($this->managementUrl(self::ESCOLA_A2))->assertForbidden();
        $this->postJson($school.'/aparelhos/'.$other['device']['id'].'/revogar', ['motivo' => 'Perda do aparelho fictício'])->assertNotFound();
        $this->postJson($this->managementUrl().'/validade', ['hours' => 24])->assertForbidden();
        $this->postJson($school.'/aparelhos/'.$first['device']['id'].'/revogar', ['motivo' => 'curto'])->assertUnprocessable();
        $this->travel(16)->minutes();
        $this->postJson($school.'/aparelhos/'.$first['device']['id'].'/revogar', ['motivo' => 'Perda do aparelho fictício'])->assertForbidden();
        $this->assertNull(TeacherDevice::query()->findOrFail($first['device']['id'])->revoked_at);
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $this->post($school.'/aparelhos/'.$first['device']['id'].'/revogar', ['motivo' => 'Perda do aparelho fictício'])->assertRedirect($school);
        $revoked = TeacherDevice::query()->findOrFail($first['device']['id']);
        $this->assertSame($director, $revoked->revoked_by);
        $this->assertSame('Perda do aparelho fictício', $revoked->revoke_detail);
        $this->assertNotNull($revoked->revoked_at);
        $this->assertNull(TeacherDevice::query()->findOrFail($other['device']['id'])->revoked_at);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'teacher_device.revoked', 'auditable_id' => $revoked->id, 'user_id' => $director], 'platform');
        $this->actingAs($owner);
        app(TwoFactorSession::class)->markVerified(request(), $owner);
        $this->sync($first, $this->offlinePayload($first))->assertForbidden();

        $this->login('municipal_manager');
        $this->get($this->managementUrl())->assertOk()->assertSee('Aparelho da Unidade A')->assertSee('Aparelho da outra unidade')->assertSee('Revogado');
        $this->post($this->managementUrl().'/aparelhos/'.$other['device']['id'].'/revogar', ['motivo' => 'Revogação municipal fictícia'])->assertRedirect();
        $this->assertNotNull(TeacherDevice::query()->findOrFail($other['device']['id'])->revoked_at);
    }

    public function test_validade_offline_configuravel_somente_novas_habilitacoes(): void
    {
        $this->login('teacher');
        $old = $this->device();
        $oldDevice = TeacherDevice::query()->findOrFail($old['device']['id']);
        $this->assertEquals(72, $oldDevice->created_at->diffInHours($oldDevice->offline_valid_until));
        $this->login('municipal_manager');
        $url = $this->managementUrl().'/validade';
        foreach ([23, 169, 24.5] as $invalid) {
            $this->postJson($url, ['hours' => $invalid])->assertUnprocessable();
        }
        $this->travel(16)->minutes();
        $this->postJson($url, ['hours' => 24])->assertForbidden();
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $this->post($url, ['hours' => 24])->assertRedirect();
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'municipality.diary_offline_policy', 'auditable_id' => $this->municipioA->id], 'platform');
        $this->login('teacher');
        $short = TeacherDevice::query()->findOrFail($this->device()['device']['id']);
        $this->assertEquals(24, $short->created_at->diffInHours($short->offline_valid_until));
        $this->login('municipal_manager');
        $this->post($url, ['hours' => 168])->assertRedirect();
        $this->login('teacher');
        $long = TeacherDevice::query()->findOrFail($this->device()['device']['id']);
        $this->assertEquals(168, $long->created_at->diffInHours($long->offline_valid_until));
        $this->assertTrue($oldDevice->offline_valid_until->equalTo($oldDevice->fresh()->offline_valid_until));
        $this->assertTrue($short->offline_valid_until->equalTo($short->fresh()->offline_valid_until));
    }

    public function test_conferencia_offline_aplicacao_total_parcial_descarte_e_recibo_idempotente(): void
    {
        $this->login('teacher');
        $teacher = auth()->user();
        $device = $this->device();
        $this->post($this->url(), $this->payload(statuses: [$this->students[0] => 'absent', $this->students[1] => 'absent'], notes: [$this->students[0] => 'Observação fictícia preservada']))->assertRedirect();
        $conflicts = [];
        foreach (range(1, 3) as $index) {
            $payload = $this->offlinePayload($device);
            $payload['presencas'][$this->students[1]] = ['situacao' => 'justified'];
            $receipt = $this->sync($device, $payload)->assertConflict()->assertJsonPath('status', 'review')->json();
            $conflicts[] = [$payload, $receipt];
        }
        $url = $this->managementUrl(self::ESCOLA_A1).'/conferencia/';
        $first = $url.$conflicts[0][0]['operation_id'];
        $this->get($first)->assertForbidden();
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->get($first)->assertForbidden();
        $this->postJson($first, ['decision' => 'all', 'version' => 1, 'motivo' => 'Conferência fictícia'])->assertForbidden();
        $this->login('municipal_manager');
        $this->postJson($first, ['decision' => 'all', 'version' => 1, 'motivo' => 'Conferência fictícia'])->assertForbidden();
        $this->login('school_director');
        $director = auth()->id();
        $this->get($first)->assertOk()->assertSee('Álvaro Fictício')->assertSee('Bruna Fictícia')
            ->assertSee('Recebida:')->assertSee('Atual:')->assertDontSee('Observação fictícia preservada')->assertDontSee($device['device_key']);
        $reason = 'Conferência fictícia da direção';
        $data = ['decision' => 'partial', 'version' => 1, 'students' => [$this->students[0]], 'motivo' => $reason];
        $this->postJson($first, [...$data, 'students' => [(string) Str::uuid()]])->assertUnprocessable();
        $this->postJson($first, [...$data, 'version' => 0])->assertUnprocessable();
        $this->travel(16)->minutes();
        $this->postJson($first, $data)->assertForbidden();
        app(TwoFactorSession::class)->markVerified(request(), auth()->user());
        $this->post($first, $data)->assertRedirect();
        $this->tenant(function () use ($conflicts, $director): void {
            $op = AttendanceOperation::query()->findOrFail($conflicts[0][0]['operation_id']);
            $this->assertSame('resolved_applied', $op->status);
            $this->assertSame($director, $op->resolved_by);
            $this->assertNotNull($op->resolved_at);
            $this->assertNull($op->review_marks);
            $this->assertSame('present', AttendanceMark::query()->where('student_id', $this->students[0])->sole()->status);
            $this->assertSame('Observação fictícia preservada', AttendanceMark::query()->where('student_id', $this->students[0])->sole()->observation);
            $this->assertSame('absent', AttendanceMark::query()->where('student_id', $this->students[1])->sole()->status);
            $this->assertSame(2, AttendanceSession::query()->sole()->version);
        });
        $this->postJson($first, $data)->assertConflict();
        $second = $url.$conflicts[1][0]['operation_id'];
        $this->post($second, ['decision' => 'all', 'version' => 2, 'motivo' => $reason])->assertRedirect();
        $third = $url.$conflicts[2][0]['operation_id'];
        $this->post($third, ['decision' => 'discard', 'version' => 3, 'motivo' => $reason])->assertRedirect();
        $this->tenant(function () use ($conflicts, $director, $reason): void {
            $this->assertSame('justified', AttendanceMark::query()->where('student_id', $this->students[1])->sole()->status);
            $this->assertSame(3, AttendanceSession::query()->sole()->version);
            foreach ([1 => 'resolved_applied', 2 => 'resolved_discarded'] as $index => $status) {
                $op = AttendanceOperation::query()->findOrFail($conflicts[$index][0]['operation_id']);
                $this->assertSame($status, $op->status);
                $this->assertSame($director, $op->resolved_by);
                $this->assertNull($op->review_marks);
                $audit = AuditLog::query()->where('action', 'attendance_operation.'.$status)->where('auditable_id', $op->operation_id)->sole();
                $this->assertArrayNotHasKey('review_marks', $audit->after);
                $this->assertSame('[REDACTED]', $audit->after['resolution_reason']);
                $this->assertStringNotContainsString($reason, $audit->toJson());
            }
        });
        $this->actingAs($teacher);
        app(TwoFactorSession::class)->markVerified(request(), $teacher);
        $this->sync($device, $conflicts[0][0])->assertConflict()->assertExactJson($conflicts[0][1]);
        $this->assertSame(3, $this->tenant(fn () => AttendanceSession::query()->sole()->version));
    }

    public function test_conferencia_offline_periodo_fechado_e_ano_encerrado(): void
    {
        $this->login('teacher');
        $device = $this->device();
        $this->seedAttendance(today()->toDateString(), array_fill_keys($this->students, 'absent'));
        $first = $this->offlinePayload($device);
        $second = $this->offlinePayload($device);
        $this->sync($device, $first)->assertConflict();
        $this->sync($device, $second)->assertConflict();
        $this->tenant(fn () => AcademicPeriod::query()->where('school_year_id', $this->yearId)
            ->whereDate('starts_on', '<=', today())->whereDate('ends_on', '>=', today())->update([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
            ]));
        $this->login('school_director');
        $url = $this->managementUrl(self::ESCOLA_A1).'/conferencia/';
        $this->post($url.$first['operation_id'], ['decision' => 'all', 'version' => 1, 'motivo' => 'Correção após fechamento'])->assertRedirect();
        $this->tenant(fn () => ClassYearClosure::query()->findOrFail($this->classId)->forceFill([
            'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Ano fictício fechado',
        ])->save());
        $this->postJson($url.$second['operation_id'], ['decision' => 'all', 'version' => 2, 'motivo' => 'Correção após fechamento'])->assertUnprocessable();
        $this->assertSame('review', $this->tenant(fn () => AttendanceOperation::query()->findOrFail($second['operation_id'])->status));
        $this->assertNotNull($this->tenant(fn () => AttendanceOperation::query()->findOrFail($second['operation_id'])->review_marks));
    }
}
