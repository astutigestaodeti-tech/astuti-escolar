<?php

namespace Tests\Feature\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use PDOException;
use Tests\Support\TwoMunicipalityTestCase;

class AnnualWriteGuardsTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $currentYear;

    private string $plannedYear;

    private string $previousYear;

    private string $currentClass;

    private string $plannedClass;

    private string $previousClass;

    private string $student;

    private string $currentEnrollment;

    private string $plannedEnrollment;

    private string $previousEnrollment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 09:00:00'));

        [$this->currentYear, $this->plannedYear, $this->previousYear, $this->currentClass, $this->plannedClass,
            $this->previousClass, $this->student, $this->currentEnrollment, $this->plannedEnrollment,
            $this->previousEnrollment] = $this->tenant(function (): array {
                $current = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2027,
                    'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
                ]);
                $planned = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2028,
                    'start_date' => '2028-02-01', 'end_date' => '2028-12-18', 'status' => 'planned',
                ]);
                $previous = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2026,
                    'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active',
                ]);
                $classes = [];
                foreach ([$current, $planned, $previous] as $year) {
                    $classes[$year->id] = SchoolClass::query()->create([
                        'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                        'school_year_id' => $year->id, 'name' => '2º Ano A '.$year->year,
                        'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
                        'shift' => 'Manhã', 'status' => 'active',
                    ]);
                }
                $student = Student::query()->create([
                    'id' => (string) Str::uuid(), 'full_name' => 'Ana Aluna Fictícia',
                ]);
                $enrollments = [];
                foreach ([$current, $planned, $previous] as $year) {
                    $enrollments[$year->id] = StudentEnrollment::query()->create([
                        'id' => (string) Str::uuid(), 'student_id' => $student->id,
                        'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                        'school_class_id' => $classes[$year->id]->id, 'status' => 'active',
                        'started_at' => $year->start_date->toDateString(),
                    ]);
                }

                return [$current->id, $planned->id, $previous->id,
                    $classes[$current->id]->id, $classes[$planned->id]->id, $classes[$previous->id]->id,
                    $student->id, $enrollments[$current->id]->id, $enrollments[$planned->id]->id, $enrollments[$previous->id]->id];
            });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_ano_planejado_recusa_chamada_conteudo_notas_e_resultado(): void
    {
        $this->travelTo(Carbon::parse('2028-04-15 09:00:00'));
        $this->loginDirector();
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->plannedClass;

        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/calendario', [
            'school_year_id' => $this->plannedYear, 'date' => '2028-04-16',
            'kind' => 'event', 'description' => 'Atividade fictícia', 'scope' => 'school',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post($base.'/notas', $this->gradePayload($this->plannedYear, $this->plannedEnrollment))
            ->assertSessionHasErrors('periodo');
        $this->post($base.'/chamada', [
            'data' => '2028-04-15',
            'presencas' => [$this->student => ['situacao' => 'present', 'observacao' => '']],
        ])->assertSessionHasErrors('data');
        $this->post($base.'/conteudo-da-aula', [
            'data' => '2028-04-15', 'conteudo' => 'Conteúdo fictício', 'versao' => 0,
        ])->assertSessionHasErrors('conteudo', null, 'lesson');
        $this->post($base.'/resultado-final/confirmar', [
            'enrollment' => $this->plannedEnrollment, 'result' => 'aprovado',
        ])->assertSessionHasErrors('result');

        $this->tenant(function (): void {
            $this->assertSame(0, GradeEntry::query()->count());
            $this->assertSame(0, AttendanceSession::query()->count());
            $this->assertSame(1, SchoolCalendarDay::query()->count());
            $this->assertSame(0, LessonRecord::query()->count());
            $this->assertSame(0, StudentFinalResult::query()->count());
        });
    }

    public function test_ano_concluido_recusa_notas_e_chamada_sem_gravacao(): void
    {
        $this->loginDirector();
        $this->tenant(fn () => SchoolYear::query()->findOrFail($this->currentYear)->update(['status' => 'completed']));
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->currentClass;

        $this->post($base.'/notas', $this->gradePayload($this->currentYear, $this->currentEnrollment))
            ->assertSessionHasErrors('periodo');
        $this->post($base.'/chamada', [
            'data' => '2027-04-15',
            'presencas' => [$this->student => ['situacao' => 'present', 'observacao' => '']],
        ])->assertSessionHasErrors('data');

        $this->tenant(function (): void {
            $this->assertSame(0, GradeEntry::query()->count());
            $this->assertSame(0, AttendanceSession::query()->count());
        });
    }

    public function test_post_de_ano_da_tela_diferente_do_ano_da_turma_e_recusado(): void
    {
        $this->loginDirector();
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->currentClass.'/notas')->assertOk();

        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->currentClass.'/notas',
            array_replace($this->gradePayload($this->currentYear, $this->currentEnrollment),
                ['school_year_id' => $this->previousYear]))->assertSessionHasErrors('school_year_id');

        $this->assertSame(0, $this->tenant(fn (): int => GradeEntry::query()->count()));
    }

    public function test_ano_anterior_nao_concluido_continua_aceitando_escritas_da_turma(): void
    {
        $this->loginDirector();
        $classUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->previousClass;
        $period = $this->tenant(fn (): string => (string) AcademicPeriod::query()
            ->where('school_year_id', $this->previousYear)->where('number', 1)->sole()->id);

        $this->post($classUrl.'/notas', $this->gradePayload($this->previousYear, $this->previousEnrollment))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->post($classUrl.'/conselho-de-classe', [
            'school_year_id' => $this->previousYear,
            'periodo' => $period, 'meeting_date' => '2027-04-15',
            'students' => [$this->previousEnrollment => ['opinion' => 'Parecer pedagógico fictício do ano anterior']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->student.'/justificativas-faltas', [
            'enrollment' => $this->previousEnrollment,
            'starts_on' => '2026-04-14', 'ends_on' => '2026-04-14',
            'document_type' => 'certificate', 'protocol' => 'FICT-2026-04', 'received_on' => '2027-04-15',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $session = AttendanceSession::query()->create([
                'id' => (string) Str::uuid(), 'school_class_id' => $this->previousClass,
                'attendance_date' => '2026-04-15', 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
            ]);
            AttendanceMark::query()->create([
                'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                'student_id' => $this->student, 'status' => 'absent',
            ]);
        });
        $this->post($classUrl.'/chamada/corrigir', [
            'school_year_id' => $this->previousYear,
            'data' => '2026-04-15', 'motivo' => 'Correção fictícia dentro da vigência do ano anterior.',
            'presencas' => [$this->student => ['situacao' => 'present', 'observacao' => '']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post($classUrl.'/resultado-final/confirmar', [
            'school_year_id' => $this->previousYear,
            'enrollment' => $this->previousEnrollment, 'result' => 'cursando',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $this->assertSame(1, GradeEntry::query()->where('student_enrollment_id', $this->previousEnrollment)->count());
            $this->assertSame(1, DB::connection('tenant')->table('class_councils')->where('school_class_id', $this->previousClass)->count());
            $this->assertSame(1, DB::connection('tenant')->table('absence_justifications')->where('student_enrollment_id', $this->previousEnrollment)->count());
            $this->assertSame('present', AttendanceMark::query()->sole()->status);
            $this->assertSame(1, StudentFinalResult::query()->where('student_enrollment_id', $this->previousEnrollment)->count());
        });
    }

    public function test_reenvio_de_chamada_nao_duplica_sessao_ou_marcacoes(): void
    {
        $this->loginDirector();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->currentClass.'/chamada';
        $payload = ['data' => '2027-04-15',
            'presencas' => [$this->student => ['situacao' => 'present', 'observacao' => '']]];

        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();

        $this->tenant(function (): void {
            $this->assertSame(1, AttendanceSession::query()->count());
            $this->assertSame(1, AttendanceMark::query()->count());
        });
    }

    public function test_conclusao_concorrente_aguarda_gravacao_de_nota_sob_lock_compartilhado(): void
    {
        $this->loginDirector();
        $this->assertCompletionWaitsForWrite('grade', '/notas', $this->gradePayload($this->currentYear, $this->currentEnrollment));
    }

    public function test_conclusao_concorrente_aguarda_gravacao_de_chamada_sob_lock_compartilhado(): void
    {
        $this->loginDirector();
        $payload = ['data' => '2027-04-15',
            'presencas' => [$this->student => ['situacao' => 'present', 'observacao' => '']]];
        $this->assertCompletionWaitsForWrite('attendance', '/chamada', $payload);
    }

    private function assertCompletionWaitsForWrite(string $kind, string $suffix, array $payload): void
    {
        $config = config('tenancy.connections.municipio_a');
        config()->set('database.connections.annual_write_contender', $config);
        $other = DB::connection('annual_write_contender')->getPdo();
        $other->exec("SET lock_timeout = '150ms'");
        $this->assertWebRole($other);
        $blocked = false;
        $armed = true;
        DB::listen(function (QueryExecuted $query) use ($other, &$blocked, &$armed): void {
            if (! $armed || $query->connectionName !== 'tenant'
                || ! str_contains($query->sql, '"school_years"')
                || ! str_contains(strtolower($query->sql), 'for share')) {
                return;
            }
            $armed = false;
            try {
                $other->prepare('UPDATE school_years SET status = ? WHERE id = ?')
                    ->execute(['completed', $this->currentYear]);
            } catch (PDOException $exception) {
                $this->assertSame('55P03', $exception->getCode());
                $blocked = true;
            }
        });

        try {
            $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->currentClass.$suffix;
            $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertTrue($blocked, 'A conclusão concorrente deveria aguardar a gravação anual.');
            $other->prepare('UPDATE school_years SET status = ? WHERE id = ?')->execute(['completed', $this->currentYear]);

            $before = $this->tenant(fn (): int => $kind === 'grade' ? GradeEntry::query()->count() : AttendanceMark::query()->count());
            $this->post($url, $payload)->assertSessionHasErrors($kind === 'grade' ? 'periodo' : 'data');
            $after = $this->tenant(fn (): int => $kind === 'grade' ? GradeEntry::query()->count() : AttendanceMark::query()->count());
            $this->assertSame($before, $after, 'O reenvio após a conclusão não deve gravar novamente.');
        } finally {
            $armed = false;
            DB::purge('annual_write_contender');
        }
    }

    private function assertWebRole(PDO $connection): void
    {
        $actor = (string) $connection->query('SELECT current_user')->fetchColumn();
        $this->assertSame((string) getenv('TENANCY_TEST_DB_USER'), $actor);
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function loginDirector(): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function gradePayload(string $yearId, string $enrollmentId): array
    {
        $period = $this->tenant(fn (): string => (string) AcademicPeriod::query()
            ->where('school_year_id', $yearId)->where('number', 1)->sole()->id);
        $component = $this->tenant(fn (): string => (string) CurricularComponent::query()
            ->where('code', 'matematica')->sole()->id);

        return ['school_year_id' => $yearId, 'periodo' => $period, 'componente' => $component,
            'grades' => [$enrollmentId => ['grade' => '8,5', 'absences' => '2']]];
    }
}
