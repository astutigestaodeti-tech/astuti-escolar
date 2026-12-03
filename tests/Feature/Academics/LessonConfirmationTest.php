<?php

namespace Tests\Feature\Academics;

use App\Academics\LessonConfirmations;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\LessonConfirmation;
use App\Models\Tenant\LessonRecord;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDOException;
use Tests\Support\TwoMunicipalityTestCase;

class LessonConfirmationTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ids = $this->tenant(function (): array {
            $today = Carbon::today('America/Sao_Paulo');
            $start = $today->copy()->subDays(40);
            $end = $today->copy()->addDays(40);
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => $start->year,
                'start_date' => $start->toDateString(), 'end_date' => $end->toDateString(), 'status' => 'active',
            ]);
            $component = CurricularComponent::query()->where('code', 'matematica')->sole();
            $otherComponent = CurricularComponent::query()->where('id', '<>', $component->id)->where('active', true)->firstOrFail();
            $classes = [];
            foreach (['grade' => 19, 'sem_grade' => 19, 'polivalente' => 14] as $key => $code) {
                $class = SchoolClass::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                    'name' => 'Turma Fictícia '.$key, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $code]);
                $classes[$key] = $class;
            }
            $matrix = CurriculumMatrix::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $year->id, 'inep_stage_code' => 19,
                'version' => 1, 'components' => [['component_id' => $component->id, 'name' => $component->name, 'hours' => 80]],
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);
            WeeklyLessonSchedule::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $classes['grade']->id, 'curriculum_matrix_id' => $matrix->id,
                'version' => 1, 'starts_on' => $start->toDateString(), 'ends_on' => $end->toDateString(),
                'lesson_minutes' => 45, 'weekly_counts' => [$component->id => array_fill(0, 7, 2)],
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now(), 'reason' => 'Grade fictícia inicial retroativa.',
            ]);
            $teachers = [];
            foreach (['titular', 'substituto', 'legado'] as $name) {
                $teacher = StaffMember::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'role' => 'teacher', 'status' => 'active',
                    'full_name' => 'Professor Fictício '.$name, 'institutional_email' => $name.'@example.invalid',
                ]);
                $assignment = ClassTeacherAssignment::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $classes['grade']->id, 'staff_member_id' => $teacher->id,
                    'curricular_component_id' => $name === 'legado' ? null : $component->id, 'subject' => 'Matemática',
                    'starts_on' => ($name === 'substituto' ? $today : $start)->toDateString(), 'is_main' => $name === 'titular',
                ]);
                $teachers[$name] = ['staff' => $teacher->id, 'assignment' => $assignment->id];
            }
            foreach (['sem_grade', 'polivalente'] as $key) {
                ClassTeacherAssignment::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $classes[$key]->id, 'staff_member_id' => $teachers['titular']['staff'],
                    'curricular_component_id' => $key === 'sem_grade' ? $component->id : null, 'starts_on' => $start->toDateString(), 'is_main' => true,
                ]);
            }

            return [
                'class' => $classes['grade']->id, 'sem_grade' => $classes['sem_grade']->id, 'polivalente' => $classes['polivalente']->id,
                'year' => $year->id, 'component' => $component->id, 'other_component' => $otherComponent->id,
                'today' => $today->toDateString(), 'origin' => $start->copy()->addDays(2)->toDateString(),
                'teachers' => $teachers,
            ];
        });
        config()->set('tenancy.deployed_db_key', 'municipio_a');
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, ?string $name = null, ?array $schools = null): User
    {
        $user = $this->criarUsuario($name === null ? Str::uuid()->toString().'@example.invalid' : $name.'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools ?? ($role === 'municipal_manager' ? [] : [self::ESCOLA_A1]));
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();

        return $user;
    }

    private function url(string $suffix, string $class = 'class'): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->ids[$class].$suffix;
    }

    private function payload(array $changes = []): array
    {
        return array_replace([
            'data' => $this->ids['today'], 'componente' => $this->ids['component'], 'conteudo' => 'Conteúdo fictício',
            'versao' => 0, 'confirmation_version' => 0, 'confirmation_operation_id' => Str::uuid()->toString(),
            'aulas_dadas' => 2, 'aulas_nao_dadas' => 0,
        ], $changes);
    }

    public function test_a04_a06_a20_previsao_nao_confirma_legado_e_replay_nao_duplica(): void
    {
        $teacher = $this->login('teacher', 'titular');
        $url = $this->url('/conteudo-da-aula');
        $this->tenant(function (): void {
            LessonRecord::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['class'], 'lesson_date' => $this->ids['today'],
                'curricular_component_id' => $this->ids['component'], 'content' => 'Conteúdo fictício', 'bncc_codes' => [],
                'version' => 1, 'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
            ]);
        });
        $this->get($this->url('/chamada?componente_aula='.$this->ids['component']))->assertOk()
            ->assertSee('Aulas não confirmadas')->assertSee('Previsão para esta data: 2')->assertSee('name="aulas_dadas"', false);
        $this->tenant(fn () => $this->assertSame(0, LessonConfirmation::query()->count()));
        $data = $this->payload(['versao' => 1]);
        $this->post($url, array_diff_key($data, ['aulas_dadas' => true]))->assertSessionHasErrors('aulas_dadas', null, 'lesson');
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, [...$data, 'aulas_dadas' => 3])->assertSessionHasErrors('confirmation_operation_id', null, 'lesson');
        $this->post($url, [...$data, 'confirmation_operation_id' => Str::uuid()->toString()])->assertSessionHasErrors('confirmation_version', null, 'lesson');
        $this->tenant(function () use ($teacher): void {
            $row = LessonConfirmation::query()->sole();
            $lesson = LessonRecord::query()->sole();
            $this->assertSame(2, $row->given_count);
            $this->assertSame(0, $row->not_given_count);
            $this->assertSame('confirmed', $row->review_state);
            $this->assertSame($lesson->id, $row->lesson_record_id);
            $this->assertSame(1, $lesson->version);
            $this->assertNull($lesson->operation_id);
            $this->assertSame($teacher->id, $row->recorded_by);
            $this->assertSame($this->ids['teachers']['titular']['staff'], $row->taught_by);
            foreach ([
                ['replacement_count' => 1],
                ['reviewed_by' => $this->auditFixtureUser->id, 'reviewed_at' => now()],
            ] as $mutation) {
                try {
                    LessonConfirmation::query()->create([
                        ...$row->getAttributes(), ...$mutation, 'id' => Str::uuid()->toString(),
                        'version' => 2, 'operation_id' => Str::uuid()->toString(),
                    ]);
                    $this->fail('Revisão inconsistente aceita pelo banco.');
                } catch (QueryException $exception) {
                    $this->assertSame('23514', $exception->getCode());
                }
            }
            $audit = AuditLog::query()->where('action', 'lesson_confirmation.created')->sole();
            $this->assertStringNotContainsString('Conteúdo fictício', json_encode($audit->after));
            $this->assertStringNotContainsString('request_sha256', json_encode($audit->after));
        });

        $this->get($this->url('/chamada?componente_aula='.$this->ids['component'], 'sem_grade'))->assertOk()->assertSee('Desconhecida');
        $this->post($this->url('/conteudo-da-aula', 'sem_grade'), $this->payload(['aulas_dadas' => 1]))->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $class = SchoolClass::query()->findOrFail($this->ids['sem_grade']);
            $matrix = CurriculumMatrix::query()->where('school_year_id', $class->school_year_id)->sole();
            WeeklyLessonSchedule::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $class->id, 'curriculum_matrix_id' => $matrix->id,
                'version' => 1, 'starts_on' => $class->schoolYear->start_date->toDateString(), 'ends_on' => $class->schoolYear->end_date->toDateString(),
                'lesson_minutes' => 45, 'weekly_counts' => [$this->ids['component'] => array_fill(0, 7, 1)],
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now(), 'reason' => 'Grade fictícia incluída após o lançamento.',
            ]);
        });
        $this->post($this->url('/conteudo-da-aula', 'sem_grade'), $this->payload([
            'versao' => 1, 'confirmation_version' => 1, 'aulas_dadas' => 1,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->get($this->url('/chamada', 'polivalente'))->assertOk()->assertDontSee('name="aulas_dadas"', false);
        $this->post($this->url('/conteudo-da-aula', 'polivalente'), [
            'data' => $this->ids['today'], 'componente' => null, 'conteudo' => 'Conteúdo polivalente fictício', 'versao' => 0,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $this->assertSame('pending', LessonConfirmation::query()->where('school_class_id', $this->ids['sem_grade'])->orderByDesc('version')->firstOrFail()->review_state);
            $this->assertSame(0, LessonConfirmation::query()->where('school_class_id', $this->ids['polivalente'])->count());
        });
    }

    public function test_a07_a08_a09_reposicao_a_conferir_substituto_com_atribuicao_e_motivo_fechado(): void
    {
        $this->login('teacher', 'titular');
        $url = $this->url('/conteudo-da-aula');
        $missing = $this->payload([
            'data' => $this->ids['origin'], 'conteudo' => null, 'aulas_dadas' => 0, 'aulas_nao_dadas' => 2,
            'motivo' => 'Conferência fictícia de dia anterior.',
        ]);
        $this->post($url, $missing)->assertSessionHasErrors('motivo_nao_dadas', null, 'lesson');
        $this->post($url, [...$missing, 'motivo_nao_dadas' => 'texto sensível proibido'])->assertSessionHasErrors('motivo_nao_dadas', null, 'lesson');
        $this->post($url, [...$missing, 'motivo_nao_dadas' => 'teacher_absence'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $row = LessonConfirmation::query()->sole();
            $this->assertNull($row->lesson_record_id);
            $this->assertSame(0, $row->given_count);
            $this->assertSame(2, $row->not_given_count);
        });
        $this->post($url, $this->payload(['componente' => $this->ids['other_component']]))->assertForbidden();
        $this->post($url, $this->payload(['docente_atribuicao' => $this->ids['teachers']['substituto']['assignment']]))->assertForbidden();
        $this->login('teacher', 'legado');
        $this->post($url, $this->payload())->assertForbidden();
        $this->login('teacher', 'substituto');
        $this->post($url, $this->payload(['data' => $this->ids['origin'], 'motivo' => 'Registro fictício anterior à atribuição.']))->assertForbidden();
        $replacement = $this->payload(['aulas_dadas' => 4, 'reposicao_data' => $this->ids['origin']]);
        $this->post($url, $replacement)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $this->payload(['versao' => 1, 'confirmation_version' => 1, 'aulas_dadas' => 4,
            'reposicao_data' => $this->ids['origin'], 'conferir_aulas' => 1]))->assertForbidden();
        $this->get($this->url('/chamada?componente_aula='.$this->ids['component']))->assertOk()->assertSee('A conferir pela direção');
        $director = $this->login('school_director');
        $review = $this->payload([
            'versao' => 1, 'confirmation_version' => 1, 'aulas_dadas' => 4, 'reposicao_data' => $this->ids['origin'],
            'docente_atribuicao' => $this->ids['teachers']['substituto']['assignment'], 'conferir_aulas' => 1,
            'motivo' => 'Conferência fictícia da reposição.',
        ]);
        $this->post($url, $review)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $review)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($director): void {
            $class = SchoolClass::query()->findOrFail($this->ids['class']);
            $row = app(LessonConfirmations::class)->current($class, Carbon::parse($this->ids['today']), $this->ids['component']);
            $this->assertSame('confirmed', $row->review_state);
            $this->assertSame(2, $row->version);
            $this->assertSame(4, $row->given_count);
            $this->assertSame(2, $row->replacement_count);
            $this->assertSame($this->ids['origin'], $row->replacement_date->toDateString());
            $this->assertSame($director->id, $row->reviewed_by);
            $this->assertSame($this->ids['teachers']['substituto']['staff'], $row->taught_by);
            $this->assertSame($director->id, $row->recorded_by);
            $this->assertSame(3, LessonConfirmation::query()->count());
            $period = fn ($day) => AcademicPeriod::query()->where('school_year_id', $class->school_year_id)
                ->whereDate('starts_on', '<=', $day)->whereDate('ends_on', '>=', $day)->sole()->id;
            $this->assertNotSame($period($this->ids['origin']), $period($this->ids['today']));
        });
        $this->post($url, $this->payload([
            'data' => Carbon::parse($this->ids['today'])->subDay()->toDateString(), 'aulas_dadas' => 4,
            'reposicao_data' => $this->ids['origin'], 'docente_atribuicao' => $this->ids['teachers']['titular']['assignment'],
            'motivo' => 'Segunda reposição fictícia indevida.',
        ]))->assertSessionHasErrors('reposicao_data', null, 'lesson');
        $extraDate = Carbon::parse($this->ids['today'])->subDays(2)->toDateString();
        $this->post($url, $this->payload([
            'data' => $extraDate, 'aulas_dadas' => 3, 'docente_atribuicao' => $this->ids['teachers']['titular']['assignment'],
            'motivo' => 'Registro fictício de aula extra.',
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertSame('pending', LessonConfirmation::query()->whereDate('lesson_date', $extraDate)->sole()->review_state));
    }

    public function test_a08_atribuicao_por_id_e_configurada_sem_inferir_do_texto_legado(): void
    {
        $this->login('school_director');
        $url = $this->url('/professores');
        $payload = [
            'staff_member_id' => $this->ids['teachers']['legado']['staff'],
            'subject' => 'Disciplina textual fictícia', 'starts_on' => $this->ids['today'],
            'curricular_component_id' => $this->ids['component'],
        ];
        $this->get($this->url(''))->assertOk()->assertSee('Componente curricular (opcional)')->assertSee('texto legado');
        $this->post($url, [...$payload, 'curricular_component_id' => Str::uuid()->toString()])->assertSessionHasErrors('curricular_component_id');
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $assignments = ClassTeacherAssignment::query()->where('staff_member_id', $this->ids['teachers']['legado']['staff'])->get();
            $this->assertCount(2, $assignments);
            $this->assertSame('Matemática', $assignments->firstWhere('curricular_component_id', null)->subject);
            $explicit = $assignments->firstWhere('curricular_component_id', $this->ids['component']);
            $this->assertSame('Disciplina textual fictícia', $explicit->subject);
        });
        $this->login('teacher', 'legado');
        $this->post($this->url('/conteudo-da-aula'), $this->payload())->assertRedirect()->assertSessionHasNoErrors();
        $this->post($this->url('/conteudo-da-aula'), $this->payload(['componente' => $this->ids['other_component']]))->assertForbidden();
    }

    public function test_a10_concorrencia_postgresql_e_replay_de_revisao_anterior(): void
    {
        $this->login('teacher', 'titular');
        $data = $this->payload();
        config()->set('database.connections.lesson_contender', config('tenancy.connections.municipio_a'));
        $other = DB::connection('lesson_contender')->getPdo();
        $other->exec("SET lock_timeout = '150ms'");
        $blocked = false;
        $armed = true;
        $ids = $this->ids;
        $actor = $this->auditFixtureUser->id;
        $insert = fn () => $other->prepare("INSERT INTO lesson_confirmations (id, school_class_id, lesson_date, curricular_component_id, given_count, not_given_count, not_given_reason, recorded_by, version, operation_id, request_sha256, review_state) VALUES (?, ?, ?, ?, 0, 1, 'other', ?, 1, ?, ?, 'confirmed')")
            ->execute([Str::uuid()->toString(), $ids['class'], $ids['today'], $ids['component'], $actor, Str::uuid()->toString(), str_repeat('a', 64)]);
        DB::listen(function (QueryExecuted $query) use ($insert, &$blocked, &$armed): void {
            if (! $armed || $query->connectionName !== 'tenant' || ! str_contains($query->sql, '"school_classes"')
                || ! str_contains(strtolower($query->sql), 'for update')) {
                return;
            }
            $armed = false;
            try {
                $insert();
            } catch (PDOException $exception) {
                $this->assertSame('55P03', $exception->getCode());
                $blocked = true;
            }
        });
        try {
            $url = $this->url('/conteudo-da-aula');
            $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
            $this->assertTrue($blocked);
            try {
                $insert();
                $this->fail('Revisão concorrente antiga aceita.');
            } catch (PDOException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }
            $next = $this->payload(['versao' => 1, 'confirmation_version' => 1, 'aulas_dadas' => 1,
                'aulas_nao_dadas' => 1, 'motivo_nao_dadas' => 'school_activity']);
            $this->post($url, $next)->assertRedirect()->assertSessionHasNoErrors();
            $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
            $this->tenant(function (): void {
                $this->assertSame(2, LessonConfirmation::query()->count());
                $this->assertSame(1, LessonConfirmation::query()->orderByDesc('version')->firstOrFail()->given_count);
                $this->assertSame(1, LessonRecord::query()->sole()->version);
            });
        } finally {
            $armed = false;
            DB::purge('lesson_contender');
        }
    }

    public function test_a11_periodo_fechado_coordenacao_2fa_recente_e_ano_fechado(): void
    {
        $this->tenant(function (): void {
            AcademicPeriod::query()->where('school_year_id', $this->ids['year'])
                ->whereDate('starts_on', '<=', $this->ids['today'])->whereDate('ends_on', '>=', $this->ids['today'])
                ->update(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício.']);
        });
        $url = $this->url('/conteudo-da-aula');
        $this->login('teacher', 'titular');
        $this->post($url, $this->payload())->assertSessionHasErrors('periodo', null, 'lesson');
        $coordinator = $this->login('school_coordinator');
        $this->get($this->url('/chamada?componente_aula='.$this->ids['component']))->assertOk()->assertSee('Período fechado')
            ->assertDontSee('Salvar chamada')->assertDontSee('Foto de identificação');
        $payload = $this->payload(['docente_atribuicao' => $this->ids['teachers']['titular']['assignment'], 'motivo' => 'Correção fictícia do período.']);
        $this->post($url, array_diff_key($payload, ['motivo' => true]))->assertSessionHasErrors('motivo', null, 'lesson');
        $this->travel(16)->minutes();
        $this->post($url, $payload)->assertForbidden();
        $this->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($coordinator->two_factor_secret, now()->getTimestamp())])->assertRedirect();
        $this->post($url, $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($coordinator): void {
            $row = LessonConfirmation::query()->sole();
            $this->assertSame($coordinator->id, $row->closed_period_correction_by);
            $this->assertSame('Correção fictícia do período.', $row->correction_reason);
            ClassYearClosure::query()->whereKey($this->ids['class'])->update([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Ano fechado fictício.',
            ]);
            try {
                LessonConfirmation::query()->create([
                    ...$row->getAttributes(), 'id' => Str::uuid()->toString(), 'version' => 2,
                    'operation_id' => Str::uuid()->toString(),
                ]);
                $this->fail('Ano fechado aceitou revisão por SQL.');
            } catch (QueryException $exception) {
                $this->assertSame('23514', $exception->getCode());
            }
        });
        $this->post($url, $this->payload(['versao' => 1, 'confirmation_version' => 1,
            'docente_atribuicao' => $this->ids['teachers']['titular']['assignment'], 'motivo' => 'Correção fictícia após encerramento.',
        ]))->assertSessionHasErrors('conteudo', null, 'lesson');
        $this->login('municipal_manager');
        $this->post($url, $payload)->assertForbidden();
        $this->login('school_director', schools: [self::ESCOLA_A2]);
        $this->post($url, $payload)->assertForbidden();
    }
}
