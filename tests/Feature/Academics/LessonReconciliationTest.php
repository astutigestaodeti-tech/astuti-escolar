<?php

namespace Tests\Feature\Academics;

use App\Academics\LessonReconciliation;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class LessonReconciliationTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->tenant(function (): array {
            $today = today();
            $start = $today->copy()->subDays(40);
            $end = $today->copy()->addDays(40);
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => $start->year, 'start_date' => $start->toDateString(),
                'end_date' => $end->toDateString(), 'status' => 'active',
            ]);
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $other = CurricularComponent::query()->where('active', true)->where('id', '<>', $component->id)->firstOrFail();
            $classes = [];
            foreach (['grade' => 19, 'sem_grade' => 19, 'polivalente' => 14] as $key => $code) {
                $class = $this->createClass($year, 'Turma Fictícia '.$key, $code);
                $classes[$key] = $class->id;
            }
            $matrix = CurriculumMatrix::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'inep_stage_code' => 19,
                'version' => 1, 'components' => [
                    ['component_id' => $component->id, 'name' => $component->name, 'hours' => 80],
                    ['component_id' => $other->id, 'name' => $other->name, 'hours' => 40],
                ], 'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            foreach ([1, 2] as $version) {
                WeeklyLessonSchedule::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $classes['grade'], 'curriculum_matrix_id' => $matrix->id,
                    'version' => $version, 'starts_on' => ($version === 1 ? $start : $today)->toDateString(),
                    'ends_on' => $end->toDateString(), 'lesson_minutes' => $version === 1 ? 45 : 50,
                    'weekly_counts' => [$component->id => array_fill(0, 7, $version === 1 ? 2 : 3), $other->id => array_fill(0, 7, 1)],
                    'created_by' => $this->auditFixtureUser->id, 'created_at' => now(), 'reason' => 'Grade fictícia para apuração.',
                ]);
            }
            foreach ([-4 => 'holiday', -3 => 'extra_school_day'] as $offset => $kind) {
                SchoolCalendarDay::query()->create([
                    'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'school_id' => self::ESCOLA_A1,
                    'date' => $today->copy()->addDays($offset)->toDateString(), 'kind' => $kind,
                    'follows_weekday' => $offset === -3 ? 1 : null, 'description' => 'Calendário fictício reservado',
                ]);
            }
            $teachers = [];
            foreach (['titular', 'substituto', 'outro', 'encerrado'] as $name) {
                $teacher = StaffMember::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'role' => 'teacher',
                    'status' => 'active', 'full_name' => 'Docente Fictício Reservado '.$name, 'institutional_email' => $name.'@example.invalid',
                ]);
                $assignment = ClassTeacherAssignment::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $classes['grade'], 'staff_member_id' => $teacher->id,
                    'curricular_component_id' => $name === 'outro' ? $other->id : $component->id,
                    'starts_on' => $start->toDateString(), 'ends_on' => $name === 'encerrado' ? $today->copy()->subDay()->toDateString() : null,
                ]);
                $teachers[$name] = ['staff' => $teacher->id, 'assignment' => $assignment->id];
            }
            $period = AcademicPeriod::query()->where('school_year_id', $year->id)
                ->whereDate('starts_on', '<=', $today)->whereDate('ends_on', '>=', $today)->sole();
            $this->ids = [...$classes, 'year' => $year->id, 'component' => $component->id, 'other' => $other->id,
                'period' => $period->id, 'teachers' => $teachers];
            $this->confirmation(-5, 0, 2, 'teacher_absence');
            $this->confirmation(-4, 1, 0, review: 'confirmed', approve: true);
            $this->confirmation(-3, 2, 0, teacher: 'substituto');
            $this->confirmation(-2, 4, 0, origin: -5, approve: true);
            $this->confirmation(-1, 3, 0, review: 'pending');
            $this->confirmation(0, 3, 0);
            LessonRecord::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $classes['grade'], 'lesson_date' => $today->toDateString(),
                'curricular_component_id' => $other->id, 'content' => 'Conteúdo legado reservado fictício', 'bncc_codes' => [],
                'version' => 1, 'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
            ]);

            return $this->ids;
        });
        config()->set('tenancy.deployed_db_key', 'municipio_a');
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function createClass(SchoolYear $year, string $name, int $stage): SchoolClass
    {
        $class = SchoolClass::query()->create([
            'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'name' => $name, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $stage]);

        return $class;
    }

    private function confirmation(int $offset, int $given, int $notGiven, ?string $reason = null, string $teacher = 'titular', ?int $origin = null, string $review = 'confirmed', bool $approve = false): void
    {
        $date = today()->addDays($offset)->toDateString();
        $actor = $this->auditFixtureUser->id;
        $record = $given > 0 ? LessonRecord::query()->create([
            'id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['grade'], 'lesson_date' => $date,
            'curricular_component_id' => $this->ids['component'], 'content' => 'Conteúdo reservado fictício', 'bncc_codes' => [],
            'version' => 1, 'recorded_by' => $actor, 'updated_by' => $actor,
        ]) : null;
        $data = [
            'school_class_id' => $this->ids['grade'], 'lesson_date' => $date, 'curricular_component_id' => $this->ids['component'],
            'lesson_record_id' => $record?->id, 'given_count' => $given, 'not_given_count' => $notGiven, 'not_given_reason' => $reason,
            'replacement_date' => $origin === null ? null : today()->addDays($origin)->toDateString(),
            'replacement_count' => $origin === null ? 0 : 2, 'teacher_assignment_id' => $given > 0 ? $this->ids['teachers'][$teacher]['assignment'] : null,
            'taught_by' => $given > 0 ? $this->ids['teachers'][$teacher]['staff'] : null, 'recorded_by' => $actor,
            'request_sha256' => str_repeat('a', 64), 'correction_reason' => 'Motivo reservado fictício',
        ];
        LessonConfirmation::query()->create([
            ...$data, 'id' => Str::uuid()->toString(), 'version' => 1, 'operation_id' => Str::uuid()->toString(),
            'review_state' => $approve ? 'pending' : $review,
        ]);
        if ($approve) {
            LessonConfirmation::query()->create([
                ...$data, 'id' => Str::uuid()->toString(), 'version' => 2, 'operation_id' => Str::uuid()->toString(),
                'review_state' => 'confirmed', 'reviewed_by' => $actor, 'reviewed_at' => now(),
            ]);
        }
    }

    private function period(int $from = -5, int $until = 2): AcademicPeriod
    {
        return new AcademicPeriod(['school_year_id' => $this->ids['year'], 'starts_on' => today()->addDays($from), 'ends_on' => today()->addDays($until)]);
    }

    public function test_a12_gabarito_por_data_componente_reposicao_revisao_e_mudanca_de_grade(): void
    {
        $this->tenant(function (): void {
            $service = app(LessonReconciliation::class);
            $class = SchoolClass::query()->findOrFail($this->ids['grade']);
            $report = $service->forClass($class, $this->period(), $this->ids['component'], today());
            $rows = collect($report['rows'])->keyBy('date');
            $row = fn (int $offset): array => $rows[today()->addDays($offset)->toDateString()];
            $this->assertSame([2, 0, 2, 2, 2, 3, 3, 3], $rows->pluck('planned')->values()->all());
            $this->assertSame([0, 1, 2, 4, 0, 3, 0, 0], $rows->pluck('given')->values()->all());
            $this->assertSame(0, $report['omitted_dates']);
            $this->assertSame(2, $row(-5)['compensated']);
            $this->assertSame(today()->subDays(2)->toDateString(), $row(-5)['compensated_on']);
            $this->assertSame(1, $row(-4)['extra']);
            $this->assertSame(2, $row(-2)['replacement']);
            $this->assertSame(3, $row(-1)['pending_review_given']);
            $this->assertSame('A conferir', $row(-1)['state']);
            $this->assertSame(150, $row(0)['given_minutes']);
            $this->assertSame(17, $report['totals']['planned']);
            $this->assertSame(810, $report['totals']['planned_minutes']);
            $this->assertSame(10, $report['totals']['given']);
            $this->assertSame(465, $report['totals']['given_minutes']);
            $this->assertSame(2, $report['totals']['not_given']);
            $this->assertSame(2, $report['totals']['reasons']['teacher_absence']);
            $this->assertSame(6, $report['totals']['future_planned']);
            $this->assertSame(1, $report['totals']['extra']);
            $this->assertSame(2, $report['totals']['replacement']);
            $this->assertSame(0, $report['totals']['pending_confirmation']);
            $this->assertSame(80, (int) $report['matrix_hours']);
            $this->assertEquals($report['annual_minutes'] / 60 - 80, $report['annual_difference']);
            $origin = $service->forClass($class, $this->period(-5, -5), $this->ids['component'], today());
            $this->assertSame(0, $origin['totals']['given']);
            $this->assertSame(2, $origin['totals']['compensated']);
            $effective = $service->forClass($class, $this->period(-2, -2), $this->ids['component'], today());
            $this->assertSame(4, $effective['totals']['given']);
            $this->assertSame(2, $effective['totals']['replacement']);
            $this->assertSame(0, $effective['totals']['compensated']);
            $other = $service->forClass($class, $this->period(), $this->ids['other'], today());
            $this->assertSame(0, $other['totals']['given']);
            $this->assertSame(1, $other['omitted_dates']);
            $this->assertCount(7, $other['rows']);
            $this->assertNotContains(today()->subDays(4)->toDateString(), collect($other['rows'])->pluck('date')->all());
            $this->assertSame($other['totals'], $service->totals(collect($other['rows']), true));
            $this->assertSame(4, $other['totals']['pending_confirmation']);
            $this->assertSame(1, $other['totals']['pending_today']);
            $this->assertSame('Não confirmado', collect($other['rows'])->last(fn ($row) => $row['date'] === today()->toDateString())['state']);
            $unknown = $service->forClass(SchoolClass::query()->findOrFail($this->ids['sem_grade']), $this->period(), $this->ids['component'], today());
            $this->assertNull($unknown['totals']['planned']);
            $this->assertNull($unknown['totals']['planned_minutes']);
            $this->assertSame(1, $unknown['omitted_dates']);
            $this->assertCount(7, $unknown['rows']);
            $this->assertSame($unknown['totals'], $service->totals(collect($unknown['rows']), true));
            $daily = $service->forClass(SchoolClass::query()->findOrFail($this->ids['polivalente']), $this->period(), null, today());
            $this->assertSame('day', $daily['unit']);
            $this->assertArrayNotHasKey('given', $daily['totals']);
            $this->assertSame($report['totals'], $service->totals(collect($report['rows']), true));
        });
    }

    public function test_a12_omissao_preserva_registros_com_previsao_zero_e_pendencias(): void
    {
        $this->tenant(function (): void {
            $service = app(LessonReconciliation::class);
            $class = SchoolClass::query()->findOrFail($this->ids['grade']);
            $day = today()->subDays(4)->toDateString();
            $period = $this->period(-4, -4);
            $component = $this->ids['other'];
            $empty = $service->forClass($class, $period, $component, today());
            $this->assertSame([], $empty['rows']);
            $this->assertSame(1, $empty['omitted_dates']);
            $this->assertSame(0, $empty['totals']['planned']);
            $this->assertSame($empty['totals'], $service->totals(collect(), true));

            LessonRecord::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'lesson_date' => $day,
                'curricular_component_id' => $component, 'content' => 'Conteúdo fictício em feriado', 'bncc_codes' => [],
                'version' => 1, 'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
            ]);
            $legacy = $service->forClass($class, $period, $component, today());
            $this->assertSame(0, $legacy['omitted_dates']);
            $this->assertSame('Não confirmado', $legacy['rows'][0]['state']);
            $this->assertSame($empty['totals'], $legacy['totals']);

            LessonConfirmation::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'lesson_date' => $day,
                'curricular_component_id' => $component, 'given_count' => 0, 'not_given_count' => 0,
                'recorded_by' => $this->auditFixtureUser->id, 'version' => 1, 'operation_id' => Str::uuid()->toString(),
                'request_sha256' => str_repeat('a', 64), 'review_state' => 'confirmed',
            ]);
            $zero = $service->forClass($class, $period, $component, today());
            $this->assertSame(0, $zero['omitted_dates']);
            $this->assertSame('Confirmado', $zero['rows'][0]['state']);
            $this->assertSame($empty['totals'], $zero['totals']);
        });
    }

    public function test_a19_escola_soma_turmas_sem_n_mais_um_e_preserva_desconhecido(): void
    {
        $this->tenant(function (): void {
            $service = app(LessonReconciliation::class);
            $school = School::query()->findOrFail(self::ESCOLA_A1);
            $db = DB::connection('tenant');
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $first = $service->forSchool($school, $this->period(), $this->ids['component'], today());
                $queries = count($db->getQueryLog());
                $year = SchoolYear::query()->findOrFail($this->ids['year']);
                foreach (range(1, 12) as $index) {
                    $this->createClass($year, 'Turma fictícia adicional '.$index, 19);
                }
                $db->flushQueryLog();
                $second = $service->forSchool($school, $this->period(), $this->ids['component'], today());
                $this->assertSame($queries, count($db->getQueryLog()));
                $this->assertLessThanOrEqual(12, $queries);
            } finally {
                $db->disableQueryLog();
            }
            $this->assertCount(2, $first['classes']);
            $this->assertCount(14, $second['classes']);
            $this->assertSame(10, $second['totals']['given']);
            $this->assertNull($second['totals']['planned']);
            $this->assertSame(2, $second['totals']['replacement']);
            $this->assertSame(1, $second['excluded']);
            $this->assertEquals(160, $first['annual']['matrix_hours']);
            $this->assertEquals(1120, $second['annual']['matrix_hours']);
            $this->assertNull($second['annual']['planned_minutes']);
            $this->assertNull($second['annual']['difference']);
        });
    }

    private function login(string $role, ?string $teacher = null, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario($teacher === null ? Str::uuid()->toString().'@example.invalid' : $teacher.'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $role === 'municipal_manager' ? [] : $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    public function test_a18_matriz_get_turma_escola_componente_relatorio_cache_e_minimizacao(): void
    {
        $school = '/m/municipio-a/escolas/'.self::ESCOLA_A1;
        $url = $school.'/turmas/'.$this->ids['grade'].'/apuracao-aulas';
        $query = '?periodo='.$this->ids['period'].'&componente='.$this->ids['component'];
        foreach (['school_director', 'school_coordinator', 'school_secretary', 'municipal_manager'] as $role) {
            $this->login($role);
            foreach ([$url, $url.'/relatorio', $school.'/apuracao-aulas', $school.'/apuracao-aulas/relatorio'] as $path) {
                $response = $this->get($path.$query)->assertOk()->assertSee('Aulas dadas confirmadas')
                    ->assertDontSee('Conteúdo reservado fictício')->assertDontSee('Conteúdo legado reservado fictício')
                    ->assertDontSee('Docente Fictício Reservado')->assertDontSee('Motivo reservado fictício')->assertDontSee('Calendário fictício reservado');
                $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            }
        }
        $this->login('school_director', schools: [self::ESCOLA_A2]);
        $this->get($url.$query)->assertForbidden();
        $this->get($url.'/relatorio'.$query)->assertForbidden();
        $this->login('teacher', 'titular');
        $this->get($url.$query)->assertOk();
        $this->get($url.'/relatorio'.$query)->assertOk();
        $this->get($url.'?componente='.$this->ids['other'])->assertForbidden();
        $this->get($url.'/relatorio?componente='.$this->ids['other'])->assertForbidden();
        $this->get($school.'/turmas/'.$this->ids['sem_grade'].'/apuracao-aulas'.$query)->assertForbidden();
        $this->get($school.'/apuracao-aulas'.$query)->assertForbidden();
        $this->get($school.'/apuracao-aulas/relatorio'.$query)->assertForbidden();
        $this->login('teacher', 'outro');
        $this->get($url.$query)->assertForbidden();
        $this->get($url.'/relatorio'.$query)->assertForbidden();
        $this->get($url.'?componente='.$this->ids['other'])->assertOk();
        $this->login('teacher', 'encerrado');
        $this->get($url.$query)->assertForbidden();
        $this->get($url.'/relatorio'.$query)->assertForbidden();
    }
}
