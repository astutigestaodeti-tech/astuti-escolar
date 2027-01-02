<?php

namespace Tests\Feature\Schools;

use App\Academics\LessonReconciliation;
use App\Academics\PedagogicalPanel;
use App\Academics\SchoolYearReference;
use App\Attendance\ActiveSearchAlerts;
use App\Attendance\DailyAttendanceReconciliation;
use App\Attendance\SchoolAbsenceAlerts;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Schools\TodayAtSchool;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class SchoolYearReferenceTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $person = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício referência anual', 'birth_date' => '2018-05-01']);
            $ids = ['student' => $person->id];
            foreach ([2027 => 'active', 2028 => 'active'] as $number => $status) {
                $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => $number,
                    'start_date' => $number.'-02-01', 'end_date' => $number.'-12-17', 'status' => $status]);
                $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $year->id, 'name' => 'Turma fictícia '.$number, 'stage' => '3º Ano',
                    'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => 16]);
                $entry = StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $person->id,
                    'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'school_class_id' => $class->id,
                    'status' => 'active', 'started_at' => $number.'-02-01', 'inep_stage_code' => 16]);
                SchoolCalendarDay::query()->create(['id' => (string) Str::uuid(), 'school_year_id' => $year->id,
                    'school_id' => self::ESCOLA_A1, 'date' => $number.'-04-12', 'kind' => 'event', 'description' => 'Evento fictício '.$number]);
                $ids[$number] = ['year' => $year->id, 'class' => $class->id, 'entry' => $entry->id];
            }
            $this->mark($ids[2027]['class'], $person->id, ['2027-04-05', '2027-04-06', '2027-04-07', '2027-04-08'], ['present', 'present', 'present', 'absent']);

            return $ids;
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    public function test_relatorios_abrem_no_ultimo_ano_que_ja_comecou_quando_o_novo_ainda_nao_comecou(): void
    {
        $this->travelTo(Carbon::parse('2029-01-01 10:00:00'));
        $this->tenant(function (): void {
            foreach (SchoolYear::query()->whereIn('year', [2027, 2028])->get() as $anoAntigo) {
                $anoAntigo->update(['status' => 'completed']);
            }
            SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2029,
                'start_date' => '2029-02-05', 'end_date' => '2029-12-18', 'status' => 'planned']);
            $anos = SchoolYear::query()->orderByDesc('year')->get();
            $ano = SchoolYearReference::forReport($anos);
            self::assertSame(2028, $ano?->year);
            self::assertSame('2028-12-17', SchoolYearReference::reportCutoff($ano));
        });
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        $this->tenant(function (): void {
            $anos = SchoolYear::query()->orderByDesc('year')->get();
            $ano = SchoolYearReference::forReport($anos);
            self::assertSame(2027, $ano?->year);
            self::assertSame('2027-04-19', SchoolYearReference::reportCutoff($ano));
        });
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function mark(string $class, string $student, array $dates, array $statuses): void
    {
        foreach ($dates as $index => $date) {
            $session = AttendanceSession::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $class,
                'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
            AttendanceMark::query()->create(['id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                'student_id' => $student, 'status' => $statuses[$index]]);
        }
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function urls(): array
    {
        $network = '/m/municipio-a';
        $school = $network.'/escolas/'.self::ESCOLA_A1;

        return [
            $school.'/calendario', $school.'/apuracao-aulas',
            $school.'/conferencia-chamadas', $network.'/conferencia-chamadas',
            $school.'/frequencia-consolidada', $network.'/frequencia-consolidada',
            $school.'/gestao-pedagogica', $network.'/gestao-pedagogica',
            $network.'/busca-ativa',
        ];
    }

    public function test_a01_a02_precedencia_tipo_planejado_na_janela_e_ausencia_de_ano(): void
    {
        $this->tenant(function (): void {
            $reference = SchoolYearReference::current();
            $this->assertSame($this->ids[2027]['year'], $reference->year->id);
            $this->assertSame(SchoolYearReference::CURRENT, $reference->type);
            $this->assertSame($reference->year->id, app(SchoolAbsenceAlerts::class)->currentYear()->id);
            $this->assertSame($reference->year->id, app(ActiveSearchAlerts::class)->year()->id);
            $this->travelTo(Carbon::parse('2028-01-15 10:00:00'));
            $this->assertSame(SchoolYearReference::PREVIOUS, SchoolYearReference::current()->type);
            $this->assertSame($this->ids[2027]['year'], SchoolYearReference::current()->year->id);
            $year = SchoolYear::query()->findOrFail($this->ids[2028]['year']);
            $year->update(['status' => 'planned']);
            $this->travelTo(Carbon::parse('2028-04-19 10:00:00'));
            $reference = SchoolYearReference::current();
            $this->assertSame($year->id, $reference->year->id);
            $this->assertSame(SchoolYearReference::PLANNING, $reference->type);
            $this->assertSame('planned', $year->fresh()->status);
            $items = app(TodayAtSchool::class)->forSchool(School::query()->findOrFail(self::ESCOLA_A1), $reference->year, today());
            $this->assertArrayNotHasKey('attendance', $items);
            $this->assertArrayNotHasKey('grades', $items);
            $this->assertArrayNotHasKey('absence', $items);
            foreach (SchoolYear::query()->whereIn('id', [$this->ids[2027]['year'], $year->id])->get() as $item) {
                $item->update(['status' => 'completed']);
            }
            $this->assertSame(SchoolYearReference::NONE, SchoolYearReference::current()->type);
            $this->assertNull(SchoolYearReference::current()->year);
            $this->assertSame(SchoolYearReference::COMPLETED, SchoolYearReference::forYear($year->fresh())->type);
        });
    }

    public function test_a01_a04_a10_a11_a19_a22_a29_defaults_selecao_e_recortes_de_dois_anos(): void
    {
        $this->login('municipal_manager', []);
        foreach ($this->urls() as $url) {
            // Sem escolha guardada na navegação, vale a regra de hoje.
            $this->flushSession();
            $this->login('municipal_manager', []);
            $default = $this->get($url)->assertOk()->assertSee('Ano em aulas');
            $this->assertSame($this->ids[2027]['year'], $default->viewData('year')->id, $url);
            $number = str_ends_with($url, '/busca-ativa');
            $future = $this->get($url.'?ano='.($number ? '2028' : $this->ids[2028]['year']))
                ->assertOk()->assertSee('Em preparação, as aulas ainda não começaram');
            $this->assertSame($this->ids[2028]['year'], $future->viewData('year')->id, $url);
            if (str_ends_with($url, '/conferencia-chamadas') || str_ends_with($url, '/frequencia-consolidada')) {
                $current = $this->get($url.'?ano='.$this->ids[2027]['year'].'&mes=2027-04')->assertOk()->viewData('totals');
                $this->assertSame(4, $current['marks']);
                $this->assertSame(3, $current['present']);
                $this->assertSame(0, $future->viewData('totals')['marks']);
            }
            if (str_ends_with($url, '/calendario')) {
                $this->assertSame(['Evento fictício 2027'], $default->viewData('entries')->pluck('description')->all());
                $this->assertSame(['Evento fictício 2028'], $future->viewData('entries')->pluck('description')->all());
            }
            if (! $number) {
                $this->get($url.'?ano='.Str::uuid()->toString())->assertNotFound()
                    ->assertSee(SchoolYearReference::UNAVAILABLE_MESSAGE);
            }
        }
        $school = '/m/municipio-a/escolas/'.self::ESCOLA_A1;
        $this->flushSession();
        $this->login('municipal_manager', []);
        $report = $this->get($school.'/apuracao-aulas')->assertOk()->viewData('data');
        $this->assertSame([$this->ids[2027]['class']], array_column($report['classes'], 'class_id'));
        $report = $this->get($school.'/apuracao-aulas?ano='.$this->ids[2028]['year'])->assertOk()->viewData('data');
        $this->assertSame([$this->ids[2028]['class']], array_column($report['classes'], 'class_id'));
        $this->get($school.'/turmas/'.$this->ids[2027]['class'].'/apuracao-aulas?ano='.$this->ids[2028]['year'])->assertNotFound();
        $this->get($school.'/turmas/'.$this->ids[2027]['class'].'/conferencia-chamadas?ano='.$this->ids[2028]['year'])->assertNotFound();
        $this->get($school.'/turmas/'.$this->ids[2027]['class'].'/frequencia-consolidada?ano='.$this->ids[2028]['year'])->assertNotFound();
        $this->flushSession();
        $this->login('municipal_manager', []);
        $this->get('/m/municipio-a/painel-da-rede')->assertOk()->assertSee('Ano em aulas');
        $this->get($school)->assertOk()->assertSee('Ano em aulas');
        $this->travelTo(Carbon::parse('2028-04-19 10:00:00'));
        $this->tenant(fn () => $this->mark($this->ids[2028]['class'], $this->ids['student'],
            ['2028-04-03', '2028-04-04', '2028-04-05', '2028-04-06'], ['present', 'absent', 'absent', 'absent']));
        $this->login('municipal_manager', []);
        $url = $school.'/frequencia-consolidada';
        $this->get($url)->assertOk()->assertSee('Frequência registrada: 1/4 (25,0%)');
        $this->get($url.'?ano='.$this->ids[2027]['year'].'&mes=2027-04')->assertOk()->assertSee('Frequência registrada: 3/4 (75,0%)')
            ->assertSee('Calendário terminado, falta encerrar o ano');
        $this->get($url.'?ano='.$this->ids[2027]['year'].'&mes=2027-04&imprimir=1')->assertOk()->assertSee('Ano letivo 2027');
        $this->get($url.'?ano='.$this->ids[2027]['year'].'&mes=2028-04')->assertStatus(422);
        $this->flushSession();
        $this->login('school_director');
        $this->get($school.'/busca-ativa')->assertOk()->assertSee('Ano em aulas')->assertSee('25,00%');
        $this->get($school.'/alertas-faltas?ano='.$this->ids[2027]['year'])->assertOk()->assertSee('Calendário terminado, falta encerrar o ano');
        // O ano escolhido nos alertas passa a valer na busca ativa.
        $this->get($school.'/busca-ativa')->assertOk()->assertSee('Calendário terminado, falta encerrar o ano');
        $this->get($school.'/busca-ativa?ano=2028')->assertOk();
        $this->flushSession();
        $this->login('school_director');
        $this->get($school.'/busca-ativa')->assertOk()->assertSee('Ano em aulas')->assertSee('25,00%');
        $this->get($school.'/busca-ativa?ano=2027')->assertOk()->assertSee('Calendário terminado, falta encerrar o ano');
        $this->get($school.'/busca-ativa?ano=2099')->assertSessionHasErrors('ano');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/calendario')->assertForbidden();
        $this->get('/m/municipio-a/conferencia-chamadas')->assertForbidden();
        $before = $this->tenant(fn () => AttendanceMark::query()->count());
        $this->post($school.'/turmas/'.$this->ids[2027]['class'].'/chamada', [
            'data' => '2028-04-19', 'presencas' => [$this->ids['student'] => ['situacao' => 'present']],
        ])->assertSessionHasErrors('data');
        $this->assertSame($before, $this->tenant(fn () => AttendanceMark::query()->count()));
    }

    public function test_ano_escolhido_acompanha_a_navegacao_entre_telas(): void
    {
        // Auditoria de 02/01/2027: cada tela abria num ano. A escolha agora vale nas outras.
        $this->login('municipal_manager', []);
        $urls = $this->urls();
        $this->get($urls[0].'?ano='.$this->ids[2028]['year'])->assertOk();
        foreach (array_slice($urls, 1) as $url) {
            if (str_ends_with($url, '/busca-ativa')) {
                continue;
            }
            $this->assertSame($this->ids[2028]['year'], $this->get($url)->assertOk()->viewData('year')->id, $url);
        }
        $this->get($urls[0].'?ano='.$this->ids[2027]['year'])->assertOk();
        $this->assertSame($this->ids[2027]['year'], $this->get($urls[1])->assertOk()->viewData('year')->id);
    }

    public function test_pareceres_nao_chamam_dois_anos_de_vigentes(): void
    {
        // Auditoria de 02/01/2027 (AU-014).
        $this->login('school_director');
        $page = $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/pareceres')->assertOk()->assertDontSee('· Vigente');
        $this->assertLessThanOrEqual(1, substr_count($page->getContent(), 'Ano em aulas'));
    }

    public function test_a02_sem_referencia_nao_agrega_e_ano_concluido_explicito_permanece_consultavel(): void
    {
        $this->tenant(function (): void {
            foreach (SchoolYear::query()->whereIn('id', [$this->ids[2027]['year'], $this->ids[2028]['year']])->get() as $year) {
                $year->update(['status' => 'completed']);
            }
        });
        $this->login('municipal_manager', []);
        foreach ($this->urls() as $url) {
            $this->flushSession();
            $this->login('municipal_manager', []);
            $response = $this->get($url)->assertOk()->assertSee('Sem ano de referência');
            $this->assertNull($response->viewData('year'), $url);
            if (str_ends_with($url, '/conferencia-chamadas') || str_ends_with($url, '/frequencia-consolidada')) {
                $this->assertSame(0, $response->viewData('totals')['marks']);
            }
            $this->get($url.'?ano='.(str_ends_with($url, '/busca-ativa') ? '2027' : $this->ids[2027]['year']))
                ->assertOk()->assertSee('Ano encerrado (consulta)');
        }
    }

    public function test_a10_a11_a22_a29_uma_e_mil_matriculas_sem_n_mais_um(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $counts = [];
            $year = SchoolYear::query()->findOrFail($this->ids[2027]['year']);
            $class = SchoolClass::query()->with('schoolYear')->findOrFail($this->ids[2027]['class']);
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)->orderBy('number')->firstOrFail();
            $session = AttendanceSession::query()->where('school_class_id', $class->id)->orderBy('attendance_date')->firstOrFail();
            foreach ([1, 1000] as $size) {
                if ($size === 1000) {
                    $students = $entries = $marks = [];
                    for ($i = 1; $i < $size; $i++) {
                        $id = (string) Str::uuid();
                        $students[] = ['id' => $id, 'full_name' => 'Aluno fictício escala anual '.$i, 'birth_date' => '2018-05-01', 'created_at' => now(), 'updated_at' => now()];
                        $entries[] = ['id' => (string) Str::uuid(), 'student_id' => $id, 'school_id' => $school->id,
                            'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'active',
                            'inep_stage_code' => 16, 'started_at' => '2027-02-01', 'created_at' => now(), 'updated_at' => now()];
                        $marks[] = ['id' => (string) Str::uuid(), 'student_id' => $id, 'attendance_session_id' => $session->id,
                            'status' => 'present', 'created_at' => now(), 'updated_at' => now()];
                    }
                    foreach (['students' => $students, 'student_enrollments' => $entries, 'attendance_marks' => $marks] as $table => $rows) {
                        foreach (array_chunk($rows, 200) as $chunk) {
                            $db->table($table)->insert($chunk);
                        }
                    }
                }
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $reference = SchoolYearReference::current();
                    $this->assertSame($year->id, $reference->year->id);
                    $counts[$size]['reference'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $reports = app(DailyAttendanceReconciliation::class)->forClasses(collect([$class]), $reference->year,
                        Carbon::parse('2027-04-01'), Carbon::parse('2027-04-30'), today(), false);
                    $this->assertSame($size + 3, DailyAttendanceReconciliation::aggregate($reports)['marks']);
                    $counts[$size]['attendance'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $lesson = app(LessonReconciliation::class)->forSchool($school, $period, null, today());
                    $this->assertSame([$class->id], array_column($lesson['classes'], 'class_id'));
                    $counts[$size]['lesson'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $alerts = app(ActiveSearchAlerts::class);
                    $enrollments = $alerts->enrollments($school, $reference->year, summaryOnly: true);
                    $this->assertCount($size, $enrollments);
                    $this->assertCount($size, $alerts->summaries($school, $reference->year, $enrollments, today()));
                    $counts[$size]['alerts'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    $panel = app(PedagogicalPanel::class)->forYear($reference->year, $school);
                    $this->assertCount(1, $panel['schools'][0]['classes']);
                    $counts[$size]['panel'] = count($db->getQueryLog());
                    $db->flushQueryLog();
                    app(TodayAtSchool::class)->forSchool($school, $reference->year, today());
                    $counts[$size]['today'] = count($db->getQueryLog());
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            }
            $this->assertSame(1, $counts[1]['reference']);
            $this->assertSame($counts[1], $counts[1000]);
        });
    }
}
