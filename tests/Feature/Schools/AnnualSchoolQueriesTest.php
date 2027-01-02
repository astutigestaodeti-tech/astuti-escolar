<?php

namespace Tests\Feature\Schools;

use App\Academics\AnnualSchoolCounts;
use App\Academics\CensusAgeGradeUniverse;
use App\Academics\SchoolYearReference;
use App\Educacenso\ConferenciaDeAlunos;
use App\Educacenso\ConferenciaDeTurmas;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Students\RegistrationPendencies;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AnnualSchoolQueriesTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $person = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício em dois anos', 'birth_date' => '2018-05-01']);
            $extra = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício somente futuro', 'birth_date' => '2018-07-01']);
            $external = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício de outra escola']);
            $ids = ['student' => $person->id, 'extra' => $extra->id];
            foreach ([2027, 2028] as $number) {
                $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => $number,
                    'start_date' => $number.'-02-01', 'end_date' => $number.'-12-17', 'status' => $number === 2027 ? 'active' : 'planned']);
                $class = $this->room($year, self::ESCOLA_A1, 'Turma fictícia '.$number);
                $entry = $this->enroll($person, $class, $number === 2027 ? 'active' : null, null);
                $ids[$number] = ['year' => $year->id, 'class' => $class->id, 'entry' => $entry->id];
                if ($number === 2028) {
                    $second = $this->room($year, self::ESCOLA_A1, 'Turma adicional 2028');
                    $this->enroll($extra, $second, 'active', 'Rota fictícia');
                    $ids['second'] = $second->id;
                } else {
                    $other = $this->room($year, self::ESCOLA_A2, 'Turma de outra escola');
                    $this->enroll($external, $other, null, null);
                    $ids['other'] = $other->id;
                }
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

    private function room(SchoolYear $year, string $school, string $name): SchoolClass
    {
        return SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => $school,
            'school_year_id' => $year->id, 'name' => $name, 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
    }

    private function enroll(Student $student, SchoolClass $class, ?string $transport, ?string $route): StudentEnrollment
    {
        return StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id,
            'school_id' => $class->school_id, 'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id,
            'status' => 'active', 'transport_status' => $transport, 'transport_route' => $route,
            'started_at' => $class->schoolYear->start_date->toDateString(), 'inep_stage_code' => 16]);
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function schoolUrl(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1;
    }

    public function test_a03_a06_listagens_anuais_e_todos_os_vinculos_explicitos(): void
    {
        $this->login('school_director');
        $url = $this->schoolUrl();
        $current = $this->get($url.'/turmas')->assertOk()->assertSee('Ano em aulas');
        $this->assertSame([$this->ids[2027]['class']], $current->viewData('classes')->pluck('id')->all());
        $future = $this->get($url.'/turmas?ano='.$this->ids[2028]['year'])->assertOk()->assertSee('Em preparação, as aulas ainda não começaram');
        $this->assertCount(2, $future->viewData('classes'));
        $this->assertFalse($future->viewData('classes')->contains('id', $this->ids['other']));
        $this->get($url.'/turmas?ano='.Str::uuid()->toString())->assertNotFound();
        $this->get($url.'/matriculas')->assertOk()->assertSee('Todos os anos - conta matrículas, não pessoas')
            ->assertSee('Aluno fictício somente futuro')
            ->assertViewHas('allYears', true)
            ->assertViewHas('enrollments', fn ($rows): bool => $rows->total() === 3 && $rows->contains('id', $this->ids[2027]['entry']) && $rows->contains('id', $this->ids[2028]['entry']) && $rows->pluck('student_id')->unique()->count() === 2);
        $this->get($url.'/matriculas?ano_letivo=2027')->assertOk()->assertSee('Ano em aulas')
            ->assertDontSee('Aluno fictício somente futuro')
            ->assertViewHas('enrollments', fn ($rows): bool => $rows->total() === 1 && $rows->first()->id === $this->ids[2027]['entry']);
        $this->get($url.'/matriculas?ano_letivo=2028')->assertOk()->assertSee('Em preparação, as aulas ainda não começaram')
            ->assertViewHas('enrollments', fn ($rows): bool => $rows->total() === 2 && $rows->contains('id', $this->ids[2028]['entry']));
        $this->get($url.'/matriculas?ano_letivo=todos')->assertOk()->assertSee('conta matrículas, não pessoas')
            ->assertViewHas('enrollments', fn ($rows): bool => $rows->total() === 3 && $rows->pluck('student_id')->unique()->count() === 2);
        $this->get($url.'/matriculas?ano_letivo=2099')->assertSessionHasErrors('ano_letivo');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A2.'/matriculas')->assertForbidden();
        $this->tenant(function (): void {
            SchoolYear::query()->findOrFail($this->ids[2027]['year'])->update(['status' => 'completed']);
            StudentEnrollment::query()->findOrFail($this->ids[2027]['entry'])->update(['status' => 'completed', 'ended_at' => '2027-04-19']);
        });
        $this->get($url.'/turmas')->assertOk()->assertViewHas('classes', fn ($rows): bool => $rows->count() === 2);
        $this->get($url.'/turmas?ano='.$this->ids[2027]['year'])->assertOk()->assertSee('Ano encerrado (consulta)')
            ->assertViewHas('classes', fn ($rows): bool => $rows->pluck('id')->all() === [$this->ids[2027]['class']]);
        $this->get($url.'/matriculas?situacao=concluidas&ano_letivo=2027')->assertOk()->assertSee('Ano encerrado (consulta)')
            ->assertViewHas('enrollments', fn ($rows): bool => $rows->total() === 1 && $rows->first()->id === $this->ids[2027]['entry']);
    }

    public function test_a28_a30_painel_anual_e_pendencias_por_pessoa(): void
    {
        $this->login('municipal_manager', []);
        $url = '/m/municipio-a/painel-da-rede';
        $current = $this->get($url)->assertOk()->assertSee('Indicadores anuais - 2027')->assertSee('Indicadores cadastrais');
        $future = $this->get($url.'?ano='.$this->ids[2028]['year'])->assertOk()->assertSee('Indicadores anuais - 2028');
        foreach ([[$current, 1, 1, 1], [$future, 2, 2, 0]] as [$response, $students, $classes, $withoutRoute]) {
            $row = $response->viewData('rows')->first(fn ($item): bool => $item['school']->id === self::ESCOLA_A1);
            $this->assertSame($students, $row['students']);
            $this->assertSame($students, $row['enrollments']);
            $this->assertSame($classes, $row['classes']);
            $this->assertSame(1, $row['transport']);
            $this->assertSame($withoutRoute, $row['without_route']);
            $this->assertSame(2, $row['pendencies']);
            $response->assertDontSee('Aluno fictício em dois anos');
        }
        $this->assertSame($current->viewData('totals')['pendencies'], $future->viewData('totals')['pendencies']);
        $this->assertSame($this->ids[2027]['year'], $future->viewData('todayReference')->year->id);
        $this->tenant(function (): void {
            $rows = app(RegistrationPendencies::class)->forSchool(School::query()->findOrFail(self::ESCOLA_A1))->keyBy('id');
            $this->assertCount(2, $rows);
            $this->assertSame($this->ids[2027]['entry'], $rows[$this->ids['student']]['enrollment']);
            $this->assertSame(2028, $rows[$this->ids['extra']]['year']);
            foreach (SchoolYear::query()->whereIn('id', [$this->ids[2027]['year'], $this->ids[2028]['year']])->get() as $year) {
                $year->update(['status' => 'completed']);
            }
        });
        $this->flushSession();
        $this->login('municipal_manager', []);
        $none = $this->get($url)->assertOk()->assertSee('Sem ano de referência');
        foreach (['students', 'enrollments', 'classes', 'transport', 'without_route'] as $key) {
            $this->assertSame(0, $none->viewData('totals')[$key]);
        }
        $this->assertSame($current->viewData('totals')['pendencies'], $none->viewData('totals')['pendencies']);
    }

    public function test_a24_a25_censo_escolar_selecao_e_lote_sem_ampliar_permissao(): void
    {
        $this->login('school_secretary');
        $base = $this->schoolUrl().'/censo';
        $this->get($base.'/turmas')->assertOk()->assertViewHas('rows', fn ($rows): bool => count($rows) === 1 && $rows[0]['turma']->id === $this->ids[2027]['class']);
        $this->get($base.'/turmas?ano='.$this->ids[2028]['year'])->assertOk()->assertSee('Consulta de outro ano')
            ->assertViewHas('rows', fn ($rows): bool => count($rows) === 2);
        $this->flushSession();
        $this->login('school_secretary');
        $this->get($base.'/alunos')->assertOk()->assertViewHas('rows', fn ($rows): bool => count($rows) === 1 && $rows[0]['matricula']->id === $this->ids[2027]['entry']);
        $this->get($base.'/alunos?ano='.$this->ids[2028]['year'])->assertOk()
            ->assertViewHas('rows', fn ($rows): bool => count($rows) === 2);
        $this->post($base.'/turmas/lote', ['ano' => $this->ids[2028]['year'], 'turmas' => [$this->ids[2028]['class']], 'mediation' => '1'])
            ->assertSessionHasErrors('ano');
        $this->post($base.'/turmas/lote', ['ano' => $this->ids[2027]['year'], 'turmas' => [$this->ids[2027]['class'], $this->ids[2028]['class']], 'mediation' => '1'])
            ->assertSessionHasErrors('turmas');
        $this->assertSame(0, $this->tenant(fn (): int => SchoolClassCensus::query()->count()));
        $this->post($base.'/turmas/lote', ['ano' => $this->ids[2027]['year'], 'turmas' => [$this->ids[2027]['class']], 'mediation' => '1'])
            ->assertRedirect();
        $this->assertSame([$this->ids[2027]['class']], $this->tenant(fn (): array => SchoolClassCensus::query()->pluck('school_class_id')->all()));
        $this->login('municipal_manager', []);
        config(['censo.year_reference' => 2027]);
        $this->get('/m/municipio-a/conferencia-do-censo')->assertOk()->assertViewHas('data', fn ($data): bool => $data['totals']['enrollments'] === 2 && $data['byType']['duplicada'] === 0);
        config(['censo.year_reference' => 2026]);
        $this->get('/m/municipio-a/conferencia-do-censo')->assertOk()->assertViewHas('data', fn ($data): bool => $data['totals']['enrollments'] === 0);
        $this->tenant(function (): void {
            foreach (SchoolYear::query()->whereIn('id', [$this->ids[2027]['year'], $this->ids[2028]['year']])->get() as $year) {
                $year->update(['status' => 'completed']);
            }
        });
        $this->login('school_secretary');
        $this->get($base.'/turmas')->assertOk()->assertSee('Sem ano de referência')->assertViewHas('rows', []);
        $this->post($base.'/turmas/lote', ['turmas' => [$this->ids[2028]['class']], 'mediation' => '1'])->assertSessionHasErrors('ano');
        $this->assertSame(1, $this->tenant(fn (): int => SchoolClassCensus::query()->count()));
    }

    public function test_uma_e_mil_matriculas_sem_n_mais_um_nas_consultas_anuais(): void
    {
        $this->login('municipal_manager', []);
        $queries = 0;
        DB::listen(function (QueryExecuted $event) use (&$queries): void {
            if ($event->connectionName === 'tenant') {
                $queries++;
            }
        });
        $counts = [];
        foreach ([1, 1000] as $size) {
            if ($size === 1000) {
                $this->tenant(function (): void {
                    $students = $entries = [];
                    for ($i = 1; $i < 1000; $i++) {
                        $id = (string) Str::uuid();
                        $students[] = ['id' => $id, 'full_name' => 'Escala anual fictícia '.$i, 'birth_date' => '2018-05-01', 'created_at' => now(), 'updated_at' => now()];
                        $entries[] = ['id' => (string) Str::uuid(), 'student_id' => $id, 'school_id' => self::ESCOLA_A1,
                            'school_year_id' => $this->ids[2027]['year'], 'school_class_id' => $this->ids[2027]['class'],
                            'status' => 'active', 'started_at' => '2027-02-01', 'created_at' => now(), 'updated_at' => now()];
                    }
                    foreach (['students' => $students, 'student_enrollments' => $entries] as $table => $rows) {
                        foreach (array_chunk($rows, 200) as $chunk) {
                            DB::connection('tenant')->table($table)->insert($chunk);
                        }
                    }
                });
            }
            $this->tenant(function () use (&$counts, &$queries, $size): void {
                $year = SchoolYearReference::current()->year;
                $dataCenso = CensusAgeGradeUniverse::dataReferenciaCenso((int) $year->year)->toDateString();
                $schools = School::query()->whereKey(self::ESCOLA_A1)->get();
                $queries = 0;
                $annual = app(AnnualSchoolCounts::class)->forSchools($schools->pluck('id'), $year);
                $this->assertSame($size, $annual[self::ESCOLA_A1]['enrollments']);
                $counts[$size]['annual'] = $queries;
                $queries = 0;
                $this->assertCount($size, app(ConferenciaDeAlunos::class)->para($schools, $year, $dataCenso)->get(self::ESCOLA_A1));
                $counts[$size]['students_census'] = $queries;
                $queries = 0;
                $this->assertCount(1, app(ConferenciaDeTurmas::class)->para($schools, $year, $dataCenso)->get(self::ESCOLA_A1));
                $counts[$size]['classes_census'] = $queries;
            });
            foreach (['turmas', 'matriculas'] as $page) {
                $queries = 0;
                $response = $this->get($this->schoolUrl().'/'.$page.($page === 'matriculas' ? '?ano_letivo=2027' : ''))->assertOk();
                if ($page === 'matriculas') {
                    $this->assertSame($size, $response->viewData('enrollments')->total());
                }
                $counts[$size][$page] = $queries;
            }
            $queries = 0;
            $this->get('/m/municipio-a/painel-da-rede')->assertOk()->assertViewHas('totals', fn ($totals): bool => $totals['students'] === $size + 1);
            $counts[$size]['panel'] = $queries;
        }
        $this->assertSame(2, $counts[1]['annual']);
        // A página inicial pode carregar relações vazias, mas o número de
        // consultas não pode crescer com as 999 matrículas acrescentadas.
        foreach ($counts[1000] as $key => $count) {
            $this->assertLessThanOrEqual($counts[1][$key], $count, $key);
        }
    }

    public function test_telas_anuais_para_checagem_de_margens(): void
    {
        $this->login('municipal_manager', []);
        $school = $this->schoolUrl();
        $future = $this->ids[2028]['year'];
        $dump = getenv('ASTUTI_DUMP_TELAS') ?: null;
        foreach ([
            'anual_turmas' => $school.'/turmas?ano='.$future,
            'anual_matriculas' => $school.'/matriculas?ano_letivo=2028',
            'anual_matriculas_todos' => $school.'/matriculas?ano_letivo=todos',
            'anual_censo_turmas' => $school.'/censo/turmas',
            'anual_censo_turmas_consulta' => $school.'/censo/turmas?ano='.$future,
            'anual_censo_alunos' => $school.'/censo/alunos?ano='.$future,
            'anual_painel_rede' => '/m/municipio-a/painel-da-rede?ano='.$future,
        ] as $name => $url) {
            $response = $this->get($url)->assertOk();
            if ($dump !== null) {
                $html = str_replace(rtrim((string) config('app.url'), '/').'/', 'file://'.public_path().'/', $response->getContent());
                file_put_contents(rtrim($dump, '/').'/'.$name.'.html', preg_replace('/\.(css|js)\?v=\d+/', '.$1', $html));
            }
        }
    }
}
