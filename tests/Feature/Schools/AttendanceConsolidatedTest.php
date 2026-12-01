<?php

namespace Tests\Feature\Schools;

use App\Attendance\DailyAttendanceReconciliation;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AttendanceConsolidatedTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-18 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create(['id' => Str::uuid()->toString(), 'year' => 2027,
                'start_date' => '2027-04-05', 'end_date' => '2027-12-17', 'status' => 'active']);
            $ids = ['year' => $year->id];
            foreach (['a' => [self::ESCOLA_A1, 14], 'b' => [self::ESCOLA_A2, 2]] as $key => [$school, $stage]) {
                $class = $this->createClass($year->id, $school, 'Turma fictícia '.$key, $stage);
                $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno reservado '.$key]);
                $entry = StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
                    'school_id' => $school, 'school_year_id' => $year->id, 'school_class_id' => $class->id,
                    'inep_stage_code' => $stage, 'status' => 'active', 'started_at' => '2027-04-05']);
                $dates = $key === 'a' ? [5, 6, 7, 8, 9, 12, 13, 14, 15, 16] : [5, 6];
                foreach ($dates as $index => $day) {
                    $session = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $class->id,
                        'attendance_date' => sprintf('2027-04-%02d', $day), 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id]);
                    AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                        'student_id' => $student->id, 'status' => $index === count($dates) - 1 ? ($key === 'a' ? 'justified' : 'absent') : 'present',
                        'observation' => 'Texto clínico fictício protegido']);
                }
                $ids[$key] = $class->id;
                $ids[$key.'_entry'] = $entry->id;
            }

            return $ids;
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

    private function createClass(string $year, string $school, string $name, int $stage): SchoolClass
    {
        $class = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_id' => $school, 'school_year_id' => $year,
            'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $stage]);

        return $class;
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1], bool $assigned = false): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        if ($assigned) {
            $this->tenant(function () use ($user): void {
                $staff = StaffMember::query()->create(['id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1,
                    'role' => 'teacher', 'status' => 'active', 'full_name' => 'Docente fictício', 'institutional_email' => $user->email]);
                ClassTeacherAssignment::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['a'],
                    'staff_member_id' => $staff->id, 'starts_on' => '2027-04-05']);
            });
        }
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function url(?string $school = null, ?string $class = null): string
    {
        return '/m/municipio-a'.($school === null ? '' : '/escolas/'.$school).($class === null ? '' : '/turmas/'.$class).'/frequencia-consolidada';
    }

    public function test_f03_f16_soma_numeradores_denominadores_filtros_e_sem_presumir_faltas(): void
    {
        $this->login('municipal_manager', []);
        $query = ['ano' => $this->ids['year'], 'periodo' => 'mes', 'mes' => '2027-04'];
        $url = $this->url();
        $response = $this->get($url.'?'.http_build_query($query))->assertOk()
            ->assertSee('Frequência registrada: 10/12 (83,3%)')->assertSee('Cobertura: 12/20 (60,0%)')
            ->assertSee('P: 10 | F: 1 | J: 1 | Marcas: 12')->assertSee('Sem chamada: 8')
            ->assertDontSee('Aluno reservado')->assertDontSee('Texto clínico fictício')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertCount(2, $response->viewData('rows'));
        $this->assertNull($response->viewData('detail'));
        $totals = $response->viewData('totals');
        $this->assertSame(10, $totals['present']);
        $this->assertEquals(100 * 10 / 12, $totals['frequency']);
        $this->assertSame(20, $totals['expected']);
        $this->get($url.'?'.http_build_query([...$query, 'etapa' => 'infant']))->assertOk()
            ->assertSee('Frequência registrada: 1/2 (50,0%)')->assertSee('Cobertura: 2/10 (20,0%)');
        $this->get($url.'?'.http_build_query([...$query, 'escola_id' => self::ESCOLA_A1, 'turma_id' => $this->ids['a']]))->assertOk()
            ->assertSee('Frequência registrada: 9/10 (90,0%)')->assertDontSee('Aluno reservado');
        $this->get($url.'?'.http_build_query([...$query, 'escola_id' => self::ESCOLA_A1, 'turma_id' => $this->ids['b']]))->assertNotFound();
        $this->get($url.'?'.http_build_query([...$query, 'mes' => '2027-05']))->assertOk()
            ->assertSee('Frequência registrada: 0/0 (Não informado)')->assertSee('Cobertura: 0/0 (Não informado)');
        $this->get($url.'?'.http_build_query([...$query, 'periodo' => 'ano']))->assertOk()->assertSee('Frequência registrada: 10/12 (83,3%)');
        $this->get($url.'?'.http_build_query([...$query, 'periodo' => 'bimestre', 'bimestre' => 1]))->assertOk()
            ->assertSee('1º bimestre')->assertSee('Frequência registrada: 10/12 (83,3%)');
    }

    public function test_f15_f24_escopo_nominal_percurso_separado_e_impressao_agregada(): void
    {
        $url = $this->url(self::ESCOLA_A1, $this->ids['a']).'?mes=2027-04';
        $this->login('teacher', [self::ESCOLA_A1], true);
        $response = $this->get($url)->assertOk()->assertSee('Aluno reservado a')->assertDontSee('Aluno reservado b')
            ->assertDontSee('Texto clínico fictício');
        $link = $response->viewData('detail')['links'][$this->ids['a_entry']];
        $this->assertSame(9, $link['present']);
        $this->assertSame(10, $link['marks']);
        $this->assertSame('complete', $link['annual_path']['state']);
        $this->assertSame(0, $link['annual_path']['origin_marks']);
        $days = collect($response->viewData('days'))->keyBy('date');
        $this->assertSame('future', $days['2027-04-19']['state']);
        $this->assertSame('interrupted', $days['2027-04-17']['state']);
        $this->assertSame(1, $days['2027-04-16']['justified']);
        $this->get($this->url(self::ESCOLA_A1))->assertForbidden();
        $this->get($this->url(self::ESCOLA_A2, $this->ids['b']))->assertForbidden();
        $this->get($url.'&imprimir=1')->assertOk()->assertSee('Relatório de frequência consolidada')->assertSee('Conferência diária da turma')->assertDontSee('Aluno reservado');
        $this->login('school_coordinator');
        $this->get($url)->assertOk()->assertSee('Aluno reservado a');
        $this->login('school_secretary');
        $this->get($url)->assertOk()->assertSee('Aluno reservado a');
        $this->get($this->url())->assertForbidden();
        $this->get($this->url(self::ESCOLA_A1).'?turma_id='.$this->ids['b'])->assertNotFound();
        $this->login('municipal_manager', []);
        $this->get($url)->assertOk()->assertDontSee('Aluno reservado a')->assertViewHas('detail', null);
    }

    public function test_f25_consultas_constantes_para_uma_e_muitas_turmas(): void
    {
        $this->tenant(function (): void {
            $year = SchoolYear::query()->findOrFail($this->ids['year']);
            $one = SchoolClass::query()->whereKey($this->ids['a'])->get();
            for ($index = 0; $index < 30; $index++) {
                $class = $this->createClass($year->id, self::ESCOLA_A1, 'Turma fictícia de escala '.$index, 14);
                $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno de escala '.$index]);
                StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'school_class_id' => $class->id,
                    'inep_stage_code' => 14, 'status' => 'active', 'started_at' => '2027-04-05']);
                $session = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $class->id,
                    'attendance_date' => '2027-04-05', 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id]);
                AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id,
                    'student_id' => $student->id, 'status' => 'present']);
            }
            $many = SchoolClass::query()->where('school_year_id', $year->id)->get();
            $this->assertCount(32, $many);
            $db = DB::connection('tenant');
            $counts = [];
            foreach ([$one, $many] as $classes) {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $reports = app(DailyAttendanceReconciliation::class)->forClasses($classes, $year,
                        Carbon::parse('2027-04-05'), Carbon::parse('2027-04-30'), today(), false);
                    $counts[] = count($db->getQueryLog());
                    $this->assertCount($classes->count(), $reports);
                    $this->assertSame($classes->count() === 1 ? 10 : 42, DailyAttendanceReconciliation::aggregate($reports)['marks']);
                    $this->assertStringNotContainsString('Aluno reservado', json_encode($reports, JSON_THROW_ON_ERROR));
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            }
            $this->assertLessThanOrEqual(8, $counts[0]);
            $this->assertSame($counts[0], $counts[1]);
        });
    }
}
