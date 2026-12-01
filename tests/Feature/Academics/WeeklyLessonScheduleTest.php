<?php

namespace Tests\Feature\Academics;

use App\Academics\LessonForecast;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class WeeklyLessonScheduleTest extends TwoMunicipalityTestCase
{
    private function fixture(int $code = 19, bool $withMatrix = true, ?Carbon $start = null): array
    {
        $start ??= today()->addYears(2)->startOfYear()->addMonth()->next(Carbon::MONDAY);
        $year = SchoolYear::query()->create([
            'id' => Str::uuid()->toString(), 'year' => $start->year,
            'start_date' => $start->toDateString(), 'end_date' => $start->copy()->addDays(27)->toDateString(), 'status' => 'active',
        ]);
        $class = SchoolClass::query()->create([
            'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
            'name' => 'Turma Fictícia Aulas', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $code]);
        $component = CurricularComponent::query()->where('code', 'matematica')->sole();
        $matrix = $withMatrix ? CurriculumMatrix::query()->create([
            'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'inep_stage_code' => $code,
            'version' => 1, 'components' => [['component_id' => $component->id, 'name' => $component->name, 'hours' => 20]],
            'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
        ]) : null;

        return [$class, $component, $matrix, $start];
    }

    private function grade(SchoolClass $class, CurricularComponent $component, CurriculumMatrix $matrix, Carbon $start, int $version = 1, int $minutes = 45, array $counts = [2, 1, 0, 0, 0, 0, 0], ?string $reason = null): WeeklyLessonSchedule
    {
        return WeeklyLessonSchedule::query()->create([
            'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'curriculum_matrix_id' => $matrix->id,
            'version' => $version, 'starts_on' => $start->toDateString(), 'ends_on' => $class->schoolYear->end_date->toDateString(),
            'lesson_minutes' => $minutes, 'weekly_counts' => [$component->id => $counts],
            'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            'reason' => $reason ?? ($version > 1 ? 'Nova distribuição fictícia.' : null),
        ]);
    }

    private function calendar(SchoolClass $class, Carbon $date, string $kind, ?int $follows = null, bool $network = false): void
    {
        SchoolCalendarDay::query()->create([
            'id' => Str::uuid()->toString(), 'school_year_id' => $class->school_year_id,
            'school_id' => $network ? null : $class->school_id, 'date' => $date->toDateString(),
            'kind' => $kind, 'description' => 'Data fictícia', 'follows_weekday' => $follows,
        ]);
    }

    public function test_a01_a02_interrupcao_prevalece_e_extra_exige_dia_explicito(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            [$class, $component, $matrix, $start] = $this->fixture();
            $this->grade($class, $component, $matrix, $start);
            $this->calendar($class, $start, 'holiday', network: true);
            $this->calendar($class, $start, 'extra_school_day', 1);
            $this->calendar($class, $start->copy()->addDay(), 'event');
            $this->calendar($class, $start->copy()->addDays(5), 'extra_school_day', 1);
            $this->calendar($class, $start->copy()->addDays(6), 'extra_school_day');
            $period = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->where('number', 1)->sole();
            $data = app(LessonForecast::class)->forPeriod($class, $component->id, $period);
            $this->assertSame('known', $data['state']);
            $this->assertSame(3, $data['planned_lessons']);
            $this->assertSame(135, $data['minutes']);
            $this->assertEquals(2.25, $data['hours']);
            $this->assertSame(0, $data['dates'][$start->toDateString()]['lessons']);
            $this->assertSame(2, $data['dates'][$start->copy()->addDays(5)->toDateString()]['lessons']);
            $this->assertSame(0, $data['dates'][$start->copy()->addDays(6)->toDateString()]['lessons']);
        });
    }

    public function test_a03_sem_grade_e_desconhecido_e_sem_matriz_ou_polivalente_unidade_diaria(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            [$class, $component, $matrix, $start] = $this->fixture();
            $forecast = app(LessonForecast::class);
            $data = $forecast->forRange($class, $component->id, $start, $start->copy()->addDays(6));
            $this->assertSame('unknown', $data['state']);
            $this->assertNull($data['planned_lessons']);
            $this->assertNull($data['hours']);
            foreach ([16, 20] as $code) {
                $other = SchoolClass::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $class->school_year_id,
                    'name' => 'Outra turma fictícia '.$code, 'stage' => 'Ensino Fundamental',
                    'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $other->id, 'inep_stage_code' => $code]);
                if ($code === 16) {
                    CurriculumMatrix::query()->create([
                        'id' => Str::uuid()->toString(), 'school_year_id' => $class->school_year_id, 'inep_stage_code' => 16,
                        'version' => 1, 'components' => $matrix->components,
                        'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
                    ]);
                }
                $daily = $forecast->forRange($other, null, $start, $start->copy()->addDays(6));
                $this->assertSame('day', $daily['unit']);
                $this->assertSame(5, $daily['planned_days']);
                $this->assertNull($daily['planned_lessons']);
                $this->assertNull($daily['hours']);
            }
        });
    }

    public function test_a05_nova_vigencia_preserva_previsao_anterior_e_duracao_e_bloqueia_mutacao(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            [$class, $component, $matrix, $start] = $this->fixture();
            $first = $this->grade($class, $component, $matrix, $start);
            $forecast = app(LessonForecast::class);
            $firstWeek = $forecast->forRange($class, $component->id, $start, $start->copy()->addDays(6));
            $nextStart = $start->copy()->addWeek();
            $this->grade($class, $component, $matrix, $nextStart, 2, 50, [3, 1, 0, 0, 0, 0, 0]);
            $this->assertSame($firstWeek, $forecast->forRange($class, $component->id, $start, $start->copy()->addDays(6)));
            $data = $forecast->forRange($class, $component->id, $start, $nextStart->copy()->addDays(6));
            $this->assertSame(7, $data['planned_lessons']);
            $this->assertSame(335, $data['minutes']);
            $this->assertSame(2, $data['dates'][$nextStart->toDateString()]['version']);
            foreach ([
                fn () => DB::connection('tenant')->table('weekly_lesson_schedules')->where('id', $first->id)->update(['lesson_minutes' => 60]),
                fn () => DB::connection('tenant')->table('weekly_lesson_schedules')->where('id', $first->id)->delete(),
                fn () => $this->grade($class, $component, $matrix, $start->copy()->addDay(), 3),
            ] as $mutation) {
                try {
                    $mutation();
                    $this->fail('Uma vigência anterior foi modificada.');
                } catch (QueryException $exception) {
                    $this->assertSame('23514', $exception->getCode());
                }
            }
            $this->assertSame(45, $first->fresh()->lesson_minutes);
            $this->assertSame(1, $matrix->fresh()->version);
        });
    }

    public function test_a05_primeira_vigencia_retroativa_exige_motivo_e_segunda_pode_comecar_hoje(): void
    {
        // Use o mesmo dia civil do PostgreSQL: o relógio simulado do PHP
        // não altera now() no servidor de banco.
        $today = Carbon::today('America/Sao_Paulo');
        $start = $today->copy()->subDays(14);
        [$classId, $componentId, $matrixId, $end] = app(TenantContext::class)->runFor($this->municipioA, function () use ($start): array {
            [$class, $component, $matrix] = $this->fixture(start: $start);
            try {
                $this->grade($class, $component, $matrix, $start);
                $this->fail('Primeira vigência retroativa sem motivo aceita pelo banco.');
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }
            $this->assertSame(0, WeeklyLessonSchedule::query()->count());

            return [$class->id, $component->id, $matrix->id, $class->schoolYear->end_date->toDateString()];
        });

        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$classId.'/grade-semanal';
        $director = $this->criarUsuario('direcao-vigencia@example.invalid');
        $this->vincular($director, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $secret = app(Totp::class)->generateSecret();
        $director->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();

        $payload = [
            'matrix_id' => $matrixId, 'expected_version' => 0,
            'starts_on' => $start->toDateString(), 'ends_on' => $end,
            'lesson_minutes' => 45, 'counts' => [$componentId => array_fill(0, 7, 1)],
        ];
        $this->get($url)->assertOk()->assertSee('min="'.$start->toDateString().'"', false);
        $this->post($url, $payload)->assertSessionHasErrors('reason');
        $this->post($url, [...$payload, 'reason' => 'Implantação fictícia no decorrer do ano.'])
            ->assertRedirect($url)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('Versão 1')->assertSee('min="'.$today->toDateString().'"', false);

        $next = [
            ...$payload, 'expected_version' => 1, 'starts_on' => $today->toDateString(),
            'lesson_minutes' => 50, 'counts' => [$componentId => array_fill(0, 7, 2)],
            'reason' => 'Alteração fictícia válida a partir de hoje.',
        ];
        $this->post($url, [...$next, 'starts_on' => $today->copy()->subDay()->toDateString()])->assertSessionHasErrors('starts_on');
        $this->post($url, $next)->assertRedirect($url)->assertSessionHasNoErrors();

        app(TenantContext::class)->runFor($this->municipioA, function () use ($classId, $componentId, $start, $today): void {
            $class = SchoolClass::query()->findOrFail($classId);
            $versions = WeeklyLessonSchedule::query()->orderBy('version')->get();
            $this->assertSame([1, 2], $versions->pluck('version')->all());
            $this->assertSame($start->toDateString(), $versions[0]->starts_on->toDateString());
            $this->assertSame('Implantação fictícia no decorrer do ano.', $versions[0]->reason);
            $this->assertSame($today->toDateString(), $versions[1]->starts_on->toDateString());
            $forecast = app(LessonForecast::class);
            $before = $forecast->forRange($class, $componentId, $start, $today->copy()->subDay());
            $this->assertSame(14, $before['planned_lessons']);
            $this->assertSame(630, $before['minutes']);
            $current = $forecast->forRange($class, $componentId, $today, $today);
            $this->assertSame(2, $current['planned_lessons']);
            $this->assertSame(100, $current['minutes']);
            $this->assertSame(2, $current['dates'][$today->toDateString()]['version']);
        });
    }

    public function test_a05_primeira_vigencia_em_periodo_fechado_e_recusada_no_banco_e_na_tela(): void
    {
        $start = Carbon::today('America/Sao_Paulo')->subDays(14);
        [$classId, $componentId, $matrixId, $end, $openStart] = app(TenantContext::class)->runFor($this->municipioA, function () use ($start): array {
            [$class, $component, $matrix] = $this->fixture(start: $start);
            $period = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)->where('number', 1)->sole();
            $period->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do período.',
            ])->save();
            try {
                $this->grade($class, $component, $matrix, $start, reason: 'Implantação fictícia em período fechado.');
                $this->fail('Primeira vigência em período fechado aceita pelo banco.');
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }

            return [$class->id, $component->id, $matrix->id, $class->schoolYear->end_date->toDateString(), $period->ends_on->copy()->addDay()->toDateString()];
        });

        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$classId.'/grade-semanal';
        $director = $this->criarUsuario('direcao-vigencia-fechada@example.invalid');
        $this->vincular($director, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $secret = app(Totp::class)->generateSecret();
        $director->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();

        $payload = [
            'matrix_id' => $matrixId, 'expected_version' => 0,
            'starts_on' => $start->toDateString(), 'ends_on' => $end,
            'lesson_minutes' => 45, 'counts' => [$componentId => array_fill(0, 7, 1)],
            'reason' => 'Implantação fictícia em período aberto.',
        ];
        $this->post($url, $payload)->assertSessionHasErrors('starts_on');
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $this->assertSame(0, WeeklyLessonSchedule::query()->count());
        });
        $this->post($url, [...$payload, 'starts_on' => $openStart])->assertRedirect($url)->assertSessionHasNoErrors();
        app(TenantContext::class)->runFor($this->municipioA, function () use ($openStart): void {
            $this->assertSame($openStart, WeeklyLessonSchedule::query()->sole()->starts_on->toDateString());
        });
    }

    public function test_grade_http_escopo_2fa_auditoria_e_calendario_extra(): void
    {
        [$classId, $componentId, $matrixId, $start, $end, $yearId] = app(TenantContext::class)->runFor($this->municipioA, function (): array {
            [$class, $component, $matrix, $start] = $this->fixture();

            return [$class->id, $component->id, $matrix->id, $start->toDateString(), $class->schoolYear->end_date->toDateString(), $class->school_year_id];
        });
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$classId.'/grade-semanal';
        $payload = ['matrix_id' => $matrixId, 'expected_version' => 0, 'starts_on' => $start, 'ends_on' => $end,
            'lesson_minutes' => 45, 'counts' => [$componentId => [2, 1, 0, 0, 0, 0, 0]], 'reason' => 'Motivo fictício de planejamento.'];
        $director = $this->criarUsuario('direcao-grade@example.invalid');
        $this->vincular($director, $this->municipioA, 'school_director', [self::ESCOLA_A1]);
        $secret = app(Totp::class)->generateSecret();
        $director->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($director)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
        $this->get($url)->assertOk()->assertSee('Desconhecido')->assertSee('Registrar vigência');
        $this->travel(16)->minutes();
        $this->postJson($url, $payload)->assertForbidden();
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
        $this->post($url, $payload)->assertRedirect($url)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSee('Versão 1')->assertSee('9,00')->assertSee('-11,00');
        $this->post($url, $payload)->assertSessionHasErrors('matrix_id');
        $calendarUrl = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/calendario';
        $extra = ['school_year_id' => $yearId, 'date' => $start, 'kind' => 'extra_school_day',
            'description' => 'Extra fictício', 'scope' => 'school', 'follows_weekday' => 1];
        $this->post($calendarUrl, $extra)->assertRedirect()->assertSessionHasNoErrors();
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $this->assertSame(1, WeeklyLessonSchedule::query()->count());
            $this->assertSame(1, SchoolCalendarDay::query()->where('kind', 'extra_school_day')->sole()->follows_weekday);
            $log = AuditLog::query()->where('action', 'academic.weekly_lesson_schedule.created')->sole();
            $this->assertStringNotContainsString('weekly_counts', json_encode($log->getAttributes()));
            $this->assertStringNotContainsString('Motivo fictício de planejamento.', json_encode($log->getAttributes()));
        });

        foreach (['municipal_manager', 'school_coordinator', 'school_director'] as $role) {
            $user = $this->criarUsuario($role.'-grade@example.invalid');
            $this->vincular($user, $this->municipioA, $role, $role === 'municipal_manager' ? [] : [$role === 'school_director' ? self::ESCOLA_A2 : self::ESCOLA_A1]);
            $secret = app(Totp::class)->generateSecret();
            $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
            $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
            if ($role === 'school_coordinator') {
                $this->get($url)->assertOk()->assertSee('Registrar vigência');
                $this->post($url, [
                    ...$payload, 'expected_version' => 1, 'starts_on' => Carbon::parse($start)->addWeek()->toDateString(),
                ])->assertRedirect($url)->assertSessionHasNoErrors();
            } elseif ($role === 'municipal_manager') {
                $this->get($url)->assertOk()->assertDontSee('Registrar vigência');
                $this->post($url, $payload)->assertForbidden();
            } else {
                $this->get($url)->assertForbidden();
                $this->post($url, $payload)->assertForbidden();
            }
        }
    }
}
