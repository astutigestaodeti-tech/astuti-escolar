<?php

namespace Tests\Feature\Academics;

use App\Academics\GradeAccess;
use App\Academics\SchoolTranscriptBuilder;
use App\Academics\SchoolYearReference;
use App\Attendance\MonthlyAttendanceReport;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AnnualDocumentConsumersTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $studentId;

    private string $currentEnrollmentId;

    private string $plannedEnrollmentId;

    private string $currentYearId;

    private string $plannedYearId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-08-15 09:00:00'));

        [$this->studentId, $this->currentEnrollmentId, $this->plannedEnrollmentId,
            $this->currentYearId, $this->plannedYearId] = $this->tenant(function (): array {
                $current = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2026,
                    'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active',
                ]);
                $planned = SchoolYear::query()->create([
                    'id' => (string) Str::uuid(), 'year' => 2027,
                    'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'planned',
                ]);
                $currentClass = $this->classFor($current, '3º Ano A');
                $plannedClass = $this->classFor($planned, '4º Ano A');
                $student = Student::query()->create([
                    'id' => (string) Str::uuid(), 'full_name' => 'Ana Aluna de Teste',
                ]);
                $currentEnrollment = $this->enrollment($student, $current, $currentClass);
                $plannedEnrollment = $this->enrollment($student, $planned, $plannedClass);

                return [$student->id, $currentEnrollment->id, $plannedEnrollment->id, $current->id, $planned->id];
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

    private function classFor(SchoolYear $year, string $name): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular',
            'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function enrollment(Student $student, SchoolYear $year, SchoolClass $class): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $student->id,
            'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'school_class_id' => $class->id, 'status' => 'active',
        ]);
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

    private function loadedEnrollments(): Collection
    {
        return $this->tenant(fn () => StudentEnrollment::query()->where('student_id', $this->studentId)
            ->with(['schoolYear', 'schoolClass'])->get());
    }

    public function test_boletim_defaulta_ano_de_referencia_e_aceita_escolha_explicita_do_planejado(): void
    {
        $school = $this->tenant(fn () => School::query()->findOrFail(self::ESCOLA_A1));
        $enrollments = $this->loadedEnrollments();
        $access = app(GradeAccess::class);

        $this->assertSame($this->currentYearId, $this->tenant(fn () => SchoolYearReference::current()->year?->id));
        $this->assertSame($this->currentEnrollmentId,
            $this->tenant(fn () => $access->reportEnrollment($enrollments, $school)?->id));
        $this->assertSame($this->plannedEnrollmentId,
            $this->tenant(fn () => $access->reportEnrollment($enrollments, $school, $this->plannedEnrollmentId)?->id));
    }

    public function test_referencia_em_planejamento_nao_abre_boletim_automaticamente(): void
    {
        $this->tenant(function (): void {
            $year = SchoolYear::query()->findOrFail($this->currentYearId);
            $year->status = 'completed';
            $year->save();
        });
        $school = $this->tenant(fn () => School::query()->findOrFail(self::ESCOLA_A1));
        $enrollments = $this->loadedEnrollments();

        $this->assertSame(SchoolYearReference::PLANNING, $this->tenant(fn () => SchoolYearReference::current()->type));
        $this->assertNull($this->tenant(fn () => app(GradeAccess::class)->reportEnrollment($enrollments, $school)));
        $this->assertSame($this->plannedEnrollmentId,
            $this->tenant(fn () => app(GradeAccess::class)->reportEnrollment($enrollments, $school, $this->plannedEnrollmentId)?->id));
    }

    public function test_unico_vinculo_nao_planejado_abre_o_boletim_diretamente(): void
    {
        $this->tenant(function (): void {
            $current = SchoolYear::query()->findOrFail($this->currentYearId);
            $current->status = 'completed';
            $current->save();
            $plannedEnrollment = StudentEnrollment::query()->findOrFail($this->plannedEnrollmentId);
            $plannedEnrollment->status = 'completed';
            $plannedEnrollment->save();
        });
        $this->loginDirector();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId.'/boletim';

        $this->get($url)->assertOk()->assertSee('Boletim parcial do ano letivo 2026')
            ->assertDontSee('Escolha a matrícula e o ano letivo');
    }

    public function test_tela_do_boletim_abre_o_ano_de_referencia_e_muda_somente_com_escolha_explicita(): void
    {
        $this->loginDirector();
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId.'/boletim';

        $html = $this->get($url)->assertOk()->assertSee('Boletim parcial do ano letivo 2026')
            ->assertSee('2027 · 4º Ano A')->assertSee('name="matricula"', false)->getContent();
        // AU-042: o seletor de ano fica no alto, junto de Voltar e Imprimir, e marca o ano de referência.
        $acoes = substr($html, (int) strpos($html, 'documento-acoes'), (int) strpos($html, '</nav>', (int) strpos($html, 'documento-acoes')) - (int) strpos($html, 'documento-acoes'));
        $this->assertStringContainsString('id="boletim-ano"', $acoes);
        $this->assertStringContainsString('2027 · 4º Ano A', $acoes);
        $this->assertMatchesRegularExpression('/2026 · [^<]*\(ano de referência\)/u', $acoes);
        $this->get($url.'?matricula='.$this->plannedEnrollmentId)->assertOk()
            ->assertSee('Boletim parcial do ano letivo 2027')->assertSee('4º Ano A');
    }

    public function test_relatorio_mensal_separa_turmas_anos_e_janelas_do_mes(): void
    {
        [$currentClass, $plannedClass] = $this->tenant(function (): array {
            $currentEnrollment = StudentEnrollment::query()->with(['schoolYear', 'schoolClass'])->findOrFail($this->currentEnrollmentId);
            $plannedEnrollment = StudentEnrollment::query()->with(['schoolYear', 'schoolClass'])->findOrFail($this->plannedEnrollmentId);
            foreach ([[$currentEnrollment, '2026-04-02', 'present'], [$plannedEnrollment, '2027-04-02', 'absent']] as [$enrollment, $date, $status]) {
                $session = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $enrollment->school_class_id,
                    'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
                ]);
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $this->studentId, 'status' => $status,
                ]);
            }

            return [$currentEnrollment->schoolClass, $plannedEnrollment->schoolClass];
        });
        $report = app(MonthlyAttendanceReport::class);
        $current = $this->tenant(fn () => $report->forClass($currentClass, Carbon::parse('2026-04-01')));
        $planned = $this->tenant(fn () => $report->forClass($plannedClass, Carbon::parse('2027-04-01')));

        $this->assertCount(1, $current['sessions']);
        $this->assertCount(1, $planned['sessions']);
        $this->assertSame(1, $current['students']->sole()['totals']['present']);
        $this->assertSame(1, $planned['students']->sole()['totals']['absent']);
    }

    public function test_declaracoes_usam_o_vinculo_explicito_mesmo_com_ano_planejado(): void
    {
        $this->loginDirector();
        $base = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->studentId.'/declaracoes';
        $this->get($base.'/nova?matricula='.$this->currentEnrollmentId)->assertOk()->assertSee('2026 - Ensino Fundamental - 3º Ano A');
        $this->post($base, ['matricula' => $this->currentEnrollmentId, 'purpose' => 'Comprovação do ano de referência'])->assertRedirect();
        $this->get($base.'/nova?matricula='.$this->plannedEnrollmentId)->assertOk()->assertSee('2027 - Ensino Fundamental - 4º Ano A');
        $this->post($base, ['matricula' => $this->plannedEnrollmentId, 'purpose' => 'Comprovação do ano planejado'])->assertRedirect();

        $documents = $this->tenant(fn () => IssuedDocument::query()->where('student_id', $this->studentId)->orderBy('snapshot_school_year')->get());
        $this->assertSame([2026, 2027], $documents->pluck('snapshot_school_year')->all());
        $this->assertSame([$this->currentEnrollmentId, $this->plannedEnrollmentId], $documents->pluck('enrollment_id')->all());
        $this->assertSame([self::ESCOLA_A1], $documents->pluck('school_id')->unique()->all());
    }

    public function test_ano_planejado_na_mesma_escola_nao_altera_escola_emissora_do_historico(): void
    {
        $school = $this->tenant(fn () => School::query()->findOrFail(self::ESCOLA_A1));
        $student = $this->tenant(fn () => Student::query()->findOrFail($this->studentId));
        $builder = app(SchoolTranscriptBuilder::class);

        $this->assertSame($school->id, $this->tenant(fn () => $builder->latestEnrollment($student)?->school_id));
    }

    public function test_selecao_de_boletim_nao_faz_consultas_por_vinculo(): void
    {
        $school = $this->tenant(fn () => School::query()->findOrFail(self::ESCOLA_A1));
        $enrollments = $this->loadedEnrollments();
        $access = app(GradeAccess::class);
        $baseline = $this->countQueries(fn () => $this->tenant(fn () => $access->reportEnrollment($enrollments, $school)));

        $items = $this->tenant(function (): array {
            $year = SchoolYear::query()->findOrFail($this->currentYearId);
            $class = StudentEnrollment::query()->findOrFail($this->currentEnrollmentId)->schoolClass;
            $items = [];
            for ($index = 0; $index < 1000; $index++) {
                $item = new StudentEnrollment([
                    'id' => (string) Str::uuid(), 'student_id' => $this->studentId,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                    'school_class_id' => $class->id, 'status' => 'active',
                ]);
                $item->setRelation('schoolYear', $year);
                $item->setRelation('schoolClass', $class);
                $items[] = $item;
            }

            return $items;
        });
        $many = collect($items);
        $scaled = $this->countQueries(fn () => $this->tenant(fn () => $access->reportEnrollment($many, $school)));

        $this->assertSame($baseline, $scaled);
    }

    private function countQueries(callable $callback): int
    {
        $count = 0;
        DB::listen(function (QueryExecuted $query) use (&$count): void {
            if ($query->connectionName === 'tenant') {
                $count++;
            }
        });
        $callback();

        return $count;
    }
}
