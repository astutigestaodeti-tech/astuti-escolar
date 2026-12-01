<?php

namespace Tests\Feature\Schools;

use App\Attendance\ActiveSearchAlerts;
use App\Attendance\AttendanceAlertPolicy;
use App\Models\Tenant\ActiveSearchCase;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentGuardian;
use App\Schools\TodayAtSchool;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AttendanceAlertLayersTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-11-05', 'status' => 'active']);
            $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'name' => 'Turma fictícia F11', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício F11']);
            $entry = StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                'school_class_id' => $class->id, 'school_year_id' => $year->id, 'inep_stage_code' => 14, 'status' => 'active', 'started_at' => '2027-02-01']);
            foreach (['2027-02-05' => 'holiday', '2027-02-06' => 'extra_school_day'] as $date => $kind) {
                SchoolCalendarDay::query()->create(['id' => (string) Str::uuid(), 'school_year_id' => $year->id, 'school_id' => self::ESCOLA_A1,
                    'date' => $date, 'kind' => $kind, 'description' => 'Calendário fictício']);
            }

            return ['year' => $year->id, 'class' => $class->id, 'student' => $student->id, 'entry' => $entry->id];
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
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function mark(string $date, string $status): void
    {
        $this->tenant(function () use ($date, $status): void {
            $session = AttendanceSession::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $this->ids['class'],
                'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
            AttendanceMark::query()->create(['id' => (string) Str::uuid(), 'student_id' => $this->ids['student'],
                'attendance_session_id' => $session->id, 'status' => $status]);
        });
    }

    private function summary(): array
    {
        return $this->tenant(function (): array {
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $year = SchoolYear::query()->findOrFail($this->ids['year']);
            $alerts = app(ActiveSearchAlerts::class);

            return $alerts->summaries($school, $year, $alerts->enrollments($school, $year), today())[$this->ids['entry']];
        });
    }

    public function test_f11_f12_f14_faltas_comprovadas_gatilho_e_caso_existente(): void
    {
        $this->mark('2027-02-01', 'absent');
        $this->mark('2027-02-02', 'absent');
        $this->mark('2027-02-03', 'justified');
        $this->mark('2027-02-04', 'absent');
        $this->mark('2027-02-05', 'absent'); // Feriado, não integra o calendário letivo.
        $first = $this->summary();
        $this->assertSame(1, $first['streak']);
        $this->assertSame(3, $first['annual']['absent']);
        $this->assertSame(1, $first['annual']['justified']);
        $this->assertSame(200, $first['annual']['planned']);
        $this->assertFalse($first['legal_trigger']);
        foreach (['06', '08', '09', '10', '11', '12', '15', '16', '17', '18', '19'] as $date) {
            $this->mark('2027-02-'.$date, 'absent');
        }
        $atLimit = $this->summary();
        $this->assertSame(15, $atLimit['annual']['marks']);
        $this->assertFalse($atLimit['legal_trigger']);
        $this->mark('2027-02-22', 'absent');
        $above = $this->summary();
        $this->assertTrue($above['legal_trigger']);
        $this->assertSame(16, $above['annual']['marks']);
        $this->assertGreaterThan(16, $above['annual']['expected']);
        $this->login('school_director');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/busca-ativa';
        $this->get($url.'?ano=2027')->assertOk()->assertSee('Gatilho legal')->assertSee('Aluno fictício F11');
        $this->tenant(fn () => $this->assertSame(0, ActiveSearchCase::query()->count()));
        $this->post($url.'/'.$this->ids['entry'], ['situacao' => 'open'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'?ano=2027')->assertOk()->assertSee('Gatilho legal');
        $this->post($url.'/'.$this->ids['entry'], ['situacao' => 'open'])->assertRedirect()->assertSessionHasNoErrors();
        $recipient = $this->tenant(function (): string {
            $guardian = Guardian::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Responsável Fictício F14', 'phone' => '00000000000']);
            StudentGuardian::query()->create(['id' => (string) Str::uuid(), 'student_id' => $this->ids['student'],
                'guardian_id' => $guardian->id, 'relationship' => 'mother', 'is_legal_guardian' => true]);

            return $guardian->id;
        });
        $this->post($url.'/'.$this->ids['entry'].'/contatos', ['data' => '2027-03-01', 'meio' => 'phone', 'resultado' => 'contacted',
            'responsavel' => $recipient, 'operacao' => (string) Str::uuid()])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url.'?ano=2027&sem_contato=1')->assertOk()->assertSee('Gatilho legal')->assertSee('Aluno fictício F11');
        $this->tenant(fn () => $this->assertSame(1, ActiveSearchCase::query()->count()));
        $this->login('school_coordinator');
        $this->get($url.'?ano=2027')->assertOk()->assertSee('Gatilho legal')->assertDontSee('Casos registrados');
        $this->get($url.'/'.$this->ids['entry'])->assertForbidden();
        $this->login('municipal_manager', []);
        $this->get('/m/municipio-a/busca-ativa?ano=2027')->assertOk()->assertSee('Gatilho legal')->assertDontSee('Aluno fictício F11');
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($url.'?ano=2027')->assertForbidden();
        $this->login('teacher');
        $this->get($url.'?ano=2027')->assertForbidden();
    }

    public function test_painel_diario_usa_politica_da_modalidade_sem_apurar_trajetoria_anual(): void
    {
        $this->mark('2027-02-01', 'absent');
        $this->mark('2027-02-02', 'absent');
        $this->mark('2027-02-03', 'justified');
        $this->mark('2027-02-04', 'absent');
        $this->tenant(function (): void {
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $year = SchoolYear::query()->findOrFail($this->ids['year']);
            // O código da turma prevalece sobre o individual em turma regular.
            SchoolClassCensus::query()->create(['school_class_id' => $this->ids['class'], 'inep_stage_code' => 2]);
            $policy = app(AttendanceAlertPolicy::class);
            $policy->append($year, 'pre_school', ['dias' => 1, 'frequencia' => 75, 'percentual_legal' => 30], $this->auditFixtureUser->id);
            $alerts = app(ActiveSearchAlerts::class);
            $db = DB::connection('tenant');
            $db->flushQueryLog();
            $db->enableQueryLog();
            try {
                $entries = $alerts->enrollments($school, $year, summaryOnly: true);
                $summary = $alerts->pedagogicalSummaries($school, $year, $entries, today())[$this->ids['entry']];
                $queries = collect($db->getQueryLog())->pluck('query');
                $this->assertLessThanOrEqual(6, $queries->count());
                $this->assertFalse($queries->contains(fn (string $sql): bool => str_contains($sql, 'enrollment_transfer_links') || str_contains($sql, 'external_assessments') || str_contains($sql, 'assessment_policies')));
                $this->assertTrue($summary['alert']);
                $this->assertNull($summary['annual']);
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertSame(1, app(TodayAtSchool::class)->forSchool($school, $year, today())['absence']['count']);
            $policy->append($year, 'pre_school', ['dias' => 5, 'frequencia' => 75, 'percentual_legal' => 30], $this->auditFixtureUser->id);
            $this->assertArrayNotHasKey('absence', app(TodayAtSchool::class)->forSchool($school, $year, today()));
            $full = $alerts->summaries($school, $year, $alerts->enrollments($school, $year), today())[$this->ids['entry']];
            $this->assertFalse($full['pedagogical_alert']);
            $this->assertSame('pre_school', $full['annual']['modality']);
            $this->assertSame(2, $full['annual']['policy_version']);
            $this->assertTrue($full['annual']['no_retention']);
        });
    }

    public function test_parametro_versionado_por_modalidade_com_2fa_e_limite_legal(): void
    {
        $url = '/m/municipio-a/busca-ativa/parametros';
        $data = ['ano_id' => $this->ids['year'], 'modalidade' => 'fundamental', 'dias' => 5, 'frequencia' => 75, 'percentual_legal' => 31];
        $this->login('municipal_manager', []);
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('percentual_legal');
        $this->post($url, [...$data, 'percentual_legal' => 20])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, [...$data, 'percentual_legal' => 15])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $rows = DB::connection('tenant')->table('attendance_alert_policies')->orderBy('version')->get();
            $this->assertCount(2, $rows);
            $this->assertSame([20, 15], $rows->pluck('legal_percentage')->map(fn ($value): int => (int) $value)->all());
        });
        $this->travel(16)->minutes();
        $this->postJson($url, [...$data, 'percentual_legal' => 10])->assertForbidden();
        $this->login('school_secretary');
        $this->postJson($url, [...$data, 'percentual_legal' => 10])->assertForbidden();
        $this->tenant(fn () => $this->assertSame(2, DB::connection('tenant')->table('attendance_alert_policies')->count()));
    }
}
