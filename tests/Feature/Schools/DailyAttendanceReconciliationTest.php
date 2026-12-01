<?php

namespace Tests\Feature\Schools;

use App\Academics\AssessmentCalculation;
use App\Attendance\DailyAttendanceReconciliation;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceOperation;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\SchoolCalendarDay;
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

class DailyAttendanceReconciliationTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create([
                'id' => Str::uuid()->toString(), 'year' => 2027, 'start_date' => '2027-04-05', 'end_date' => '2027-12-17', 'status' => 'active',
            ]);
            $classes = [];
            foreach (['main' => [self::ESCOLA_A1, 19], 'pre' => [self::ESCOLA_A1, 2], 'other' => [self::ESCOLA_A2, 19], 'eja' => [self::ESCOLA_A1, 70]] as $key => [$school, $code]) {
                $class = SchoolClass::query()->create([
                    'id' => Str::uuid()->toString(), 'school_id' => $school, 'school_year_id' => $year->id,
                    'name' => 'Turma fictícia '.$key, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ]);
                SchoolClassCensus::query()->create(['school_class_id' => $class->id, 'inep_stage_code' => $code]);
                $classes[$key] = $class->id;
            }
            $this->ids = ['year' => $year->id, 'classes' => $classes];
            $first = $this->entry('main', 'Aluno fictício principal', '2027-04-05');
            $second = $this->entry('main', 'Aluno fictício incompleto', '2027-04-14');
            $pre = $this->entry('pre', 'Aluno fictício pré-escola', '2027-04-05');
            $eja = $this->entry('eja', 'Aluno fictício EJA', '2027-04-05');
            $this->entry('other', 'Aluno reservado da outra escola', '2027-04-05');
            foreach (['05', '06', '07', '08', '09', '12', '13', '14'] as $index => $day) {
                $this->mark('main', '2027-04-'.$day, $first->student_id, $index < 6 ? 'present' : ($index === 6 ? 'absent' : 'justified'));
            }
            foreach (['05', '06', '07'] as $index => $day) {
                $this->mark('eja', '2027-04-'.$day, $eja->student_id, $index < 2 ? 'present' : 'absent');
            }
            AssessmentPolicy::query()->create([
                ...AssessmentCalculation::compatible('eja'), 'id' => Str::uuid()->toString(), 'school_year_id' => $year->id,
                'stage_group' => 'eja', 'version' => 1, 'compatible' => false, 'attendance_minimum' => 66.67,
                'created_by' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);

            return [...$this->ids, 'first' => $first->id, 'second' => $second->id, 'pre' => $pre->id, 'eja' => $eja->id];
        });
        config()->set('tenancy.deployed_db_key', 'municipio_a');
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

    private function entry(string $class, string $name, string $from): StudentEnrollment
    {
        $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => $name]);

        return StudentEnrollment::query()->create([
            'id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['classes'][$class],
            'school_year_id' => $this->ids['year'], 'school_id' => $class === 'other' ? self::ESCOLA_A2 : self::ESCOLA_A1,
            'student_id' => $student->id, 'status' => 'active', 'started_at' => $from,
        ]);
    }

    private function mark(string $class, string $date, string $studentId, string $status): void
    {
        $session = AttendanceSession::query()->create([
            'id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['classes'][$class], 'attendance_date' => $date,
            'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
        ]);
        AttendanceMark::query()->create([
            'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $studentId,
            'status' => $status, 'observation' => 'Texto clínico fictício reservado',
        ]);
    }

    private function report(string $class = 'main', string $until = '2027-04-18'): array
    {
        $model = SchoolClass::query()->with('schoolYear')->findOrFail($this->ids['classes'][$class]);

        return app(DailyAttendanceReconciliation::class)->forClasses(collect([$model]), $model->schoolYear,
            Carbon::parse('2027-04-05'), Carbon::parse($until), today(), true)[$model->id];
    }

    public function test_f01_f03_f09_dez_dias_oito_chamadas_oito_marcas_e_j_conta_como_ausencia(): void
    {
        $this->tenant(function (): void {
            $report = $this->report();
            $totals = $report['totals'];
            $this->assertSame(10, $totals['expected']);
            $this->assertSame(8, $totals['registered']);
            $this->assertEquals(80, $totals['coverage']);
            $this->assertSame(7, $totals['complete']);
            $this->assertSame(2, $totals['missing']);
            $this->assertSame(1, $totals['incomplete']);
            $this->assertSame([6, 1, 1, 8], [$totals['present'], $totals['absent'], $totals['justified'], $totals['marks']]);
            $this->assertEquals(75, $totals['frequency']);
            $first = $report['links'][$this->ids['first']];
            $this->assertEquals(75, $first['frequency']);
            $this->assertFalse($first['below_minimum']);
            $this->assertEquals(75, $first['minimum']);
            $second = $report['links'][$this->ids['second']];
            $this->assertNull($second['frequency']);
            $this->assertSame('incomplete', $second['days']['2027-04-14']['state']);
            $this->assertNull($second['days']['2027-04-14']['mark']);
            $this->assertArrayNotHasKey('2027-04-13', $second['days']);
            $this->assertStringNotContainsString('Texto clínico', json_encode($report));
            $this->assertSame(11, AttendanceSession::query()->count());
            $this->assertSame(11, AttendanceMark::query()->count());
        });
    }

    public function test_f02_f04_calendario_prevalece_hoje_tolerado_e_revisao_nao_cria_marcas(): void
    {
        $this->tenant(function (): void {
            foreach ([
                ['2027-04-09', 'holiday', null],
                ['2027-04-09', 'extra_school_day', self::ESCOLA_A1],
                ['2027-04-10', 'extra_school_day', self::ESCOLA_A1],
            ] as [$date, $kind, $school]) {
                SchoolCalendarDay::query()->create([
                    'id' => Str::uuid()->toString(), 'school_year_id' => $this->ids['year'], 'school_id' => $school,
                    'date' => $date, 'kind' => $kind, 'description' => 'Calendário fictício',
                ]);
            }
            foreach (['2027-04-14', '2027-04-15'] as $day) {
                AttendanceOperation::query()->create([
                    'operation_id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['classes']['main'],
                    'attendance_date' => $day, 'user_id' => $this->auditFixtureUser->id, 'status' => 'review',
                    'known_version' => 0, 'declared_at' => now(), 'received_at' => now(), 'result_code' => 'conflict', 'http_status' => 409,
                    'review_marks' => [['student_id' => StudentEnrollment::query()->findOrFail($this->ids['first'])->student_id, 'status' => 'absent']],
                ]);
            }
            $report = $this->report(until: '2027-04-20');
            $days = collect($report['days'])->keyBy('date');
            $this->assertSame('interrupted', $days['2027-04-09']['state']);
            $this->assertSame('missing', $days['2027-04-10']['state']);
            $this->assertSame('review', $days['2027-04-14']['state']);
            $this->assertSame('review', $days['2027-04-15']['state']);
            $this->assertSame('expected', $days['2027-04-19']['state']);
            $this->assertSame('future', $days['2027-04-20']['state']);
            $this->assertSame(2, $report['totals']['review']);
            $this->assertSame(1, $report['totals']['outside_calendar']);
            $this->assertSame(1, $report['totals']['today_pending']);
            $this->assertSame(8, $report['totals']['marks']);
            $this->assertEquals(75, $report['totals']['frequency']);
            $this->assertSame(7, $report['totals']['registered']);
        });
    }

    public function test_conferencia_lista_apenas_dias_relevantes_sem_alterar_totais(): void
    {
        $this->tenant(function (): void {
            SchoolCalendarDay::query()->create([
                'id' => Str::uuid()->toString(), 'school_year_id' => $this->ids['year'],
                'date' => '2027-04-09', 'kind' => 'holiday', 'description' => 'Feriado fictício',
            ]);
            AttendanceOperation::query()->create([
                'operation_id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['classes']['main'],
                'attendance_date' => '2027-04-15', 'user_id' => $this->auditFixtureUser->id, 'status' => 'review',
                'known_version' => 0, 'declared_at' => now(), 'received_at' => now(), 'result_code' => 'conflict', 'http_status' => 409,
                'review_marks' => [['student_id' => StudentEnrollment::query()->findOrFail($this->ids['first'])->student_id, 'status' => 'absent']],
            ]);
        });
        $before = $this->tenant(fn (): array => $this->report(until: '2027-04-30'));
        $this->login('school_director');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->ids['classes']['main'].'/conferencia-chamadas';
        $response = $this->get($url.'?mes=2027-04')->assertOk()
            ->assertSee('Cobertura: 7/10 (70,0%)')->assertSee('Frequência registrada: 75,0%')
            ->assertSee('P: 6 | F: 1 | J: 1 | Marcas: 8')
            ->assertSee('data-omitted-days="15"', false)
            ->assertSee('15 dias omitidos');
        // Completa, registro fora do calendário, incompleta, revisão, sem chamada, hoje.
        foreach (['05', '09', '14', '15', '16', '19'] as $day) {
            $response->assertSee('data-conference-date="2027-04-'.$day.'"', false);
        }
        foreach (['10', '11', '17', '18', '20', '30'] as $day) {
            $response->assertDontSee('data-conference-date="2027-04-'.$day.'"', false);
        }
        $this->assertSame(11, substr_count($response->getContent(), 'data-conference-date='));
        $this->assertCount(26, $before['days']);
        $this->assertSame($before, $this->tenant(fn (): array => $this->report(until: '2027-04-30')));
        $this->get($url.'?mes=2027-05')->assertOk()
            ->assertSee('data-omitted-days="31"', false)
            ->assertSee('Nenhum dia com registro ou pendência neste intervalo.')
            ->assertDontSee('data-conference-date=', false);
    }

    public function test_f10_etapa_pre_escola_sem_retencao_e_eja_parametro_anual_sem_arredondar(): void
    {
        $this->tenant(function (): void {
            $pre = $this->report('pre')['links'][$this->ids['pre']];
            $this->assertEquals(60, $pre['minimum']);
            $this->assertTrue($pre['no_retention']);
            $this->assertNull($pre['frequency']);
            $eja = $this->report('eja')['links'][$this->ids['eja']];
            $this->assertEquals(66.67, $eja['minimum']);
            $this->assertEquals(100 * 2 / 3, $eja['frequency']);
            $this->assertTrue($eja['below_minimum']);
        });
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1], bool $assigned = false): ?string
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $assignment = $assigned ? $this->tenant(function () use ($user): string {
            $staff = StaffMember::query()->create([
                'id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'role' => 'teacher', 'status' => 'active',
                'full_name' => 'Docente fictício', 'institutional_email' => $user->email,
            ]);

            return ClassTeacherAssignment::query()->create([
                'id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['classes']['main'],
                'staff_member_id' => $staff->id, 'starts_on' => '2027-04-05',
            ])->id;
        }) : null;
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();

        return $assignment;
    }

    public function test_f17_f18_percurso_anual_provado_sem_expor_origem_e_sem_rateio(): void
    {
        $this->travelTo(Carbon::parse('2027-04-30 10:00:00'));
        [$origin, $destination, $student] = $this->tenant(function (): array {
            $source = $this->entry('other', 'Aluno fictício transferido', '2027-04-05');
            $source->update(['status' => 'transferred', 'ended_at' => '2027-04-12']);
            $destination = StudentEnrollment::query()->create([
                'id' => Str::uuid()->toString(), 'student_id' => $source->student_id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $this->ids['year'], 'school_class_id' => $this->ids['classes']['main'],
                'status' => 'active', 'started_at' => '2027-04-12',
            ]);
            DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $source->id, 'destination_enrollment_id' => $destination->id, 'transfer_date' => '2027-04-12',
            ]);
            for ($day = 5; $day <= 24; $day++) {
                $class = $day <= 12 ? 'other' : 'main';
                $session = AttendanceSession::query()->firstOrCreate([
                    'school_class_id' => $this->ids['classes'][$class], 'attendance_date' => sprintf('2027-04-%02d', $day),
                ], ['id' => Str::uuid()->toString(), 'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id]);
                AttendanceMark::query()->create([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $source->student_id,
                    'status' => in_array($day, [6, 8, 18], true) ? 'absent' : 'present',
                ]);
            }

            return [$source->id, $destination->id, $source->student_id];
        });
        $this->login('school_director');
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->ids['classes']['main'].'/conferencia-chamadas?mes=2027-04';
        $response = $this->get($url)->assertOk()->assertSee('85,0% (17/20)')->assertSee('Origem: 6/8')
            ->assertDontSee('Aluno reservado da outra escola')->assertDontSee('Turma fictícia other');
        $path = $response->viewData('detail')['links'][$destination]['annual_path'];
        $this->assertEquals(['state' => 'complete', 'present' => 17, 'marks' => 20, 'origin_present' => 6, 'origin_marks' => 8, 'percentage' => 85], $path);
        $this->assertStringNotContainsString($origin, json_encode($path));
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/turmas/'.$this->ids['classes']['other'].'/conferencia-chamadas')->assertForbidden();
        $this->tenant(function () use ($student): void {
            $session = AttendanceSession::query()->where('school_class_id', $this->ids['classes']['main'])->whereDate('attendance_date', '2027-04-12')->sole();
            AttendanceMark::query()->create([
                'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $student, 'status' => 'present',
            ]);
        });
        $pending = $this->get($url)->assertOk()->assertDontSee('85,0% (17/20)')->viewData('detail')['links'][$destination]['annual_path'];
        $this->assertSame('pending', $pending['state']);
        $this->assertNull($pending['percentage']);
        $this->assertNull($pending['origin_marks']);

        // Uma entrada tardia sem origem comprovada e uma troca de turma
        // sem trilha não recebem frequência anual por presunção.
        $ids = $this->tenant(function (): array {
            $external = $this->entry('main', 'Entrada externa fictícia', '2027-04-14');
            $changed = $this->entry('eja', 'Troca sem trilha fictícia', '2027-04-05');
            $session = AttendanceSession::query()->where('school_class_id', $this->ids['classes']['eja'])->whereDate('attendance_date', '2027-04-05')->sole();
            AttendanceMark::query()->create([
                'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $changed->student_id, 'status' => 'present',
            ]);
            $changed->update(['school_class_id' => $this->ids['classes']['main']]);
            $session = AttendanceSession::query()->where('school_class_id', $this->ids['classes']['main'])->whereDate('attendance_date', '2027-04-14')->sole();
            foreach ([$external, $changed] as $entry) {
                AttendanceMark::query()->create([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $entry->student_id, 'status' => 'present',
                ]);
            }

            return [$external->id, $changed->id];
        });
        $links = $this->get($url)->assertOk()->viewData('detail')['links'];
        foreach ($ids as $id) {
            $this->assertSame('pending', $links[$id]['annual_path']['state']);
            $this->assertNull($links[$id]['annual_path']['percentage']);
        }
    }

    public function test_f08_get_direto_escopo_nominal_e_agregado_privado(): void
    {
        $network = '/m/municipio-a/conferencia-chamadas';
        $school = '/m/municipio-a/escolas/'.self::ESCOLA_A1;
        $other = '/m/municipio-a/escolas/'.self::ESCOLA_A2;
        $class = $school.'/turmas/'.$this->ids['classes']['main'];
        $url = $class.'/conferencia-chamadas';
        $summary = $school.'/conferencia-chamadas';
        $foreign = $other.'/turmas/'.$this->ids['classes']['other'].'/conferencia-chamadas';
        $unassigned = $school.'/turmas/'.$this->ids['classes']['pre'].'/conferencia-chamadas';
        foreach (['school_director', 'school_coordinator', 'school_secretary'] as $role) {
            $this->login($role);
            $this->get($url)->assertOk()->assertSee('Aluno fictício principal')->assertSee('Frequência registrada')
                ->assertDontSee('Texto clínico fictício')->assertDontSee('Aluno reservado da outra escola')->assertHeader('Cache-Control', 'no-store, private');
            $this->get($summary)->assertOk()->assertSee('Turma fictícia main')->assertDontSee('Aluno fictício principal');
            $this->get($foreign)->assertForbidden();
            $this->get($network)->assertForbidden();
        }
        $assignment = $this->login('teacher', assigned: true);
        $this->get($url)->assertOk()->assertSee('Aluno fictício principal');
        $this->get($unassigned)->assertForbidden();
        $this->get($summary)->assertForbidden();
        $this->get($foreign)->assertForbidden();
        $this->get($network)->assertForbidden();
        $this->get($class.'/frequencia-mensal')->assertOk();
        $this->tenant(fn () => ClassTeacherAssignment::query()->whereKey($assignment)->update(['ends_on' => '2027-04-18']));
        $this->get($url)->assertForbidden();
        $this->login('municipal_manager', []);
        foreach ([$network, $summary, $url] as $aggregate) {
            $this->get($aggregate)->assertOk()->assertDontSee('Aluno fictício principal')->assertDontSee('Aluno reservado da outra escola');
        }
    }
}
