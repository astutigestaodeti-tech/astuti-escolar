<?php

namespace Tests\Feature\Equity;

use App\Academics\EnrollmentAllocationHistory;
use App\Equity\FrequenciaMensalEquidade;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentSpecialEducation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

class FrequenciaMensalEquidadeTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    private SchoolClass $a;

    private SchoolClass $outraA;

    private SchoolClass $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-05-10 10:00:00'));
        $this->tenant(function (): void {
            $this->ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
            ]);
            $this->a = $this->turma(self::ESCOLA_A1, 'Turma fictícia A');
            $this->outraA = $this->turma(self::ESCOLA_A1, 'Turma fictícia A2');
            $this->b = $this->turma(self::ESCOLA_A2, 'Turma fictícia B');
            foreach ([$this->a, $this->outraA, $this->b] as $turma) {
                SchoolClassCensus::query()->create([
                    'school_class_id' => $turma->id, 'inep_stage_code' => 14, 'class_type' => 6,
                    'schedule_monday' => '07:00-11:00', 'schedule_tuesday' => '07:00-11:00',
                ]);
            }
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

    private function turma(string $escola, string $nome): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => $nome, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function aluno(array $atributos = []): string
    {
        return Student::query()->create(['id' => (string) Str::uuid(),
            'full_name' => 'Aluno fictício', 'birth_date' => '2019-02-01', ...$atributos])->id;
    }

    private function matricula(string $aluno, SchoolClass $turma, string $inicio = '2027-04-01', ?string $fim = null): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $aluno, 'school_id' => $turma->school_id,
            'school_year_id' => $this->ano->id, 'school_class_id' => $turma->id,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
    }

    private function alocar(StudentEnrollment $matricula, ?SchoolClass $turma, string $inicio, ?string $fim = null): void
    {
        CensusAllocationFixture::add($matricula, $turma, $turma === null ? null : 14,
            tipo: $turma === null ? null : 6, inicio: $inicio, fim: $fim);
    }

    private function elo(StudentEnrollment $origem, StudentEnrollment $destino, string $dia): void
    {
        DB::connection('tenant')->table('enrollment_transfer_links')->insert([
            'source_enrollment_id' => $origem->id, 'destination_enrollment_id' => $destino->id, 'transfer_date' => $dia,
        ]);
    }

    private function sessao(SchoolClass $turma, string $dia): AttendanceSession
    {
        return AttendanceSession::query()->firstOrCreate(['school_class_id' => $turma->id, 'attendance_date' => $dia], [
            'id' => (string) Str::uuid(), 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ]);
    }

    private function marcar(string $aluno, SchoolClass $turma, string $dia, string $status): void
    {
        AttendanceMark::query()->create(['id' => (string) Str::uuid(),
            'attendance_session_id' => $this->sessao($turma, $dia)->id, 'student_id' => $aluno, 'status' => $status]);
    }

    private function calendario(string $dia = '2027-04-05', string $tipo = 'event', ?string $escola = null): void
    {
        SchoolCalendarDay::query()->create([
            'id' => (string) Str::uuid(), 'school_year_id' => $this->ano->id, 'school_id' => $escola,
            'date' => $dia, 'kind' => $tipo, 'description' => 'Calendário fictício',
        ]);
    }

    private function frequencia(array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2], int $mes = 4): array
    {
        return app(FrequenciaMensalEquidade::class)->para($escolas, $this->ano, $mes);
    }

    private function dias(): array
    {
        return ['05', '06', '12', '13', '19', '20', '26', '27'];
    }

    private function grupo(array $resultado, string $escola, string $dimensao, string $grupo): array
    {
        return $resultado['escolas'][$escola]['recortes'][$dimensao][$grupo];
    }

    private function assertSomas(array $grupo, int $vinculos, int $dias, int $presencas, int $faltas, int $justificadas, ?int $percentual): void
    {
        $this->assertSame($vinculos, $grupo['vinculos']);
        $this->assertSame($dias, $grupo['dias_com_chamada']);
        $this->assertSame($presencas, $grupo['presencas']);
        $this->assertSame($faltas, $grupo['faltas']);
        $this->assertSame($justificadas, $grupo['justificadas']);
        $this->assertSame($percentual, $grupo['percentual']);
        $this->assertSame($dias, $presencas + $faltas + $justificadas);
    }

    public function test_grupos_completos_somam_dias_e_nao_media_de_percentuais(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $aluno = $this->aluno(['race_color' => 'parda', 'sex' => 'female', 'residence_zone' => 'urban']);
            StudentSpecialEducation::query()->create(['student_id' => $aluno, 'conditions' => ['tea']]);
            $m = $this->matricula($aluno, $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            foreach ($this->dias() as $i => $dia) {
                $this->marcar($aluno, $this->a, '2027-04-'.$dia, match ($i) {
                    0 => 'absent',
                    1 => 'justified',
                    default => 'present',
                });
            }
            $outro = $this->matricula($this->aluno(['race_color' => 'parda', 'sex' => 'male', 'residence_zone' => 'rural']), $this->a, '2027-04-19');
            $this->alocar($outro, $this->a, '2027-04-19');
            foreach (['19', '20', '26', '27'] as $dia) {
                $this->marcar($outro->student_id, $this->a, '2027-04-'.$dia, 'present');
            }
            $branca = $this->matricula($this->aluno(['race_color' => 'branca']), $this->a, '2027-04-26');
            $this->alocar($branca, $this->a, '2027-04-26');
            foreach (['26', '27'] as $dia) {
                $this->marcar($branca->student_id, $this->a, '2027-04-'.$dia, 'absent');
            }

            $resultado = $this->frequencia();
            $this->assertTrue($resultado['uso_interno']);
            $this->assertTrue($resultado['exige_projecao_de_divulgacao']);
            $this->assertSame('2027-05-10', $resultado['atributos_na_emissao']);
            $grupo = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'parda');
            $this->assertSomas($grupo, 2, 12, 10, 1, 1, 83);
            $this->assertSame(2, $grupo['vinculos_com_frequencia_calculada']);
            $this->assertSame(2, $grupo['vinculos_cobertura_completa']);
            $this->assertSame(0, $grupo['vinculos_pendentes_ou_cobertura_incompleta']);
            $this->assertSame($grupo, $this->grupo($resultado, self::ESCOLA_A1, 'raca_agregada_ppi', 'ppi'));
            foreach ([['sexo', 'female'], ['zona', 'urban'], ['deficiencia', 'sim']] as [$dimensao, $categoria]) {
                $this->assertSomas($this->grupo($resultado, self::ESCOLA_A1, $dimensao, $categoria), 1, 8, 6, 1, 1, 75);
            }
            $this->assertSomas($this->grupo($resultado, self::ESCOLA_A1, 'raca', 'branca'), 1, 2, 0, 2, 0, 0);
            $this->assertSomas($resultado['escolas'][self::ESCOLA_A1]['total'], 3, 14, 10, 3, 1, 71);
            $this->assertSomas($this->grupo($resultado, self::ESCOLA_A2, 'raca', 'parda'), 0, 0, 0, 0, 0, null);
            $json = json_encode($resultado, JSON_THROW_ON_ERROR);
            foreach ([$aluno, $m->id, $outro->student_id, $outro->id, $branca->student_id, $branca->id,
                $this->a->id, 'Aluno fict', '"aluno"', '"matricula"', 'student_id', 'enrollment_id', '"tea"'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_grupo_pendente_ou_parcial_nao_recebe_percentual(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $completo = $this->matricula($this->aluno(['race_color' => 'preta']), $this->a);
            $pendente = $this->matricula($this->aluno(['race_color' => 'preta']), $this->a);
            $parcial = $this->matricula($this->aluno(['race_color' => 'branca']), $this->a);
            $this->alocar($completo, $this->a, '2027-04-01');
            $this->alocar($pendente, $this->a, '2027-04-19');
            $this->alocar($parcial, $this->a, '2027-04-01');
            foreach ($this->dias() as $dia) {
                $this->marcar($completo->student_id, $this->a, '2027-04-'.$dia, 'present');
            }
            foreach (['19', '20', '26', '27'] as $dia) {
                $this->marcar($pendente->student_id, $this->a, '2027-04-'.$dia, 'justified');
            }
            $this->marcar($parcial->student_id, $this->a, '2027-04-05', 'present');

            $resultado = $this->frequencia();
            $grupo = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'preta');
            $this->assertSomas($grupo, 2, 12, 8, 0, 4, null);
            $this->assertSame(1, $grupo['vinculos_com_frequencia_calculada']);
            $this->assertSame(1, $grupo['vinculos_com_pendencia']);
            $this->assertSame(1, $grupo['vinculos_cobertura_parcial']);
            $this->assertSame(1, $grupo['vinculos_pendentes_ou_cobertura_incompleta']);
            $grupo = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'branca');
            $this->assertSomas($grupo, 1, 1, 1, 0, 0, null);
            $this->assertSame(1, $grupo['vinculos_com_frequencia_calculada']);
            $this->assertSame(0, $grupo['vinculos_com_pendencia']);
            $this->assertSame(1, $grupo['vinculos_cobertura_parcial']);
            $this->assertSame(1, $grupo['vinculos_pendentes_ou_cobertura_incompleta']);
        });
    }

    public function test_transferencia_no_mes_conserva_somente_dias_da_escola_responsavel(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $aluno = $this->aluno(['race_color' => 'indigena']);
            $a = $this->matricula($aluno, $this->a, '2027-04-01', '2027-04-13');
            $b = $this->matricula($aluno, $this->b, '2027-04-13');
            $this->alocar($a, $this->a, '2027-04-01', '2027-04-13');
            $this->alocar($b, $this->b, '2027-04-13');
            $this->elo($a, $b, '2027-04-13');
            foreach ($this->dias() as $dia) {
                $this->marcar($aluno, (int) $dia < 13 ? $this->a : $this->b, '2027-04-'.$dia, (int) $dia < 13 ? 'present' : 'absent');
            }

            $resultado = $this->frequencia();
            $this->assertSomas($this->grupo($resultado, self::ESCOLA_A1, 'raca', 'indigena'), 1, 3, 3, 0, 0, 100);
            $this->assertSomas($this->grupo($resultado, self::ESCOLA_A2, 'raca', 'indigena'), 1, 5, 0, 5, 0, 0);
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2] as $escola) {
                $local = $this->frequencia([$escola]);
                $this->assertSame([$escola], array_keys($local['escolas']));
                $this->assertSame($resultado['escolas'][$escola], $local['escolas'][$escola]);
            }
        });
    }

    public function test_mes_sem_calendario_preserva_evidencia_sem_percentual_do_grupo(): void
    {
        $this->tenant(function (): void {
            $m = $this->matricula($this->aluno(['race_color' => 'nao_declarada']), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            $this->marcar($m->student_id, $this->a, '2027-04-05', 'present');
            $resultado = $this->frequencia();
            $this->assertFalse($resultado['escolas'][self::ESCOLA_A1]['calendario_conhecido']);
            $grupo = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'nao_declarada');
            $this->assertSomas($grupo, 1, 1, 1, 0, 0, null);
            $this->assertSame(1, $grupo['vinculos_com_frequencia_calculada']);
            $this->assertSame(1, $grupo['vinculos_cobertura_desconhecida']);
            $this->assertSame(1, $grupo['vinculos_pendentes_ou_cobertura_incompleta']);
            $this->assertSame(0, $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'sem_informacao')['vinculos']);
            $this->assertFalse($this->frequencia(mes: 6)['disponivel']);
        });
    }

    public function test_dez_selects_para_um_e_quinhentos_alunos(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            $this->marcar($m->student_id, $this->a, '2027-04-05', 'present');
            $db = DB::connection('tenant');
            $medir = function (int $quantidade) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $resultado = $this->frequencia([self::ESCOLA_A1]);
                    $queries = $db->getQueryLog();
                    $selects = array_filter($queries, fn (array $q): bool => str_starts_with(strtolower(ltrim($q['query'])), 'select'));
                    $this->assertCount(10, $selects);
                    $grupo = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'sem_informacao');
                    $this->assertSomas($grupo, $quantidade, $quantidade, 1, 0, $quantidade - 1, null);
                    $this->assertSame($quantidade, $grupo['vinculos_cobertura_parcial']);

                    return count($queries);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $antes = $medir(1);
            $sessao = $this->sessao($this->a, '2027-04-05')->id;
            $alunos = $matriculas = $alocacoes = $marcas = [];
            for ($i = 1; $i < 500; $i++) {
                $aluno = (string) Str::uuid();
                $vinculo = (string) Str::uuid();
                $alunos[] = ['id' => $aluno, 'full_name' => 'Aluno fictício escala '.$i, 'created_at' => now(), 'updated_at' => now()];
                $matriculas[] = ['id' => $vinculo, 'student_id' => $aluno, 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $this->ano->id, 'school_class_id' => $this->a->id, 'status' => 'active',
                    'started_at' => '2027-04-01', 'created_at' => now(), 'updated_at' => now()];
                $alocacoes[] = ['id' => (string) Str::uuid(), 'enrollment_id' => $vinculo, 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $this->ano->id, 'school_class_id' => $this->a->id, 'valid_from' => '2027-04-01',
                    'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id, 'source' => 'ingresso', 'reason' => 'Teste fictício'];
                $marcas[] = ['id' => (string) Str::uuid(), 'attendance_session_id' => $sessao, 'student_id' => $aluno,
                    'status' => 'justified', 'created_at' => now(), 'updated_at' => now()];
            }
            foreach (['students' => $alunos, 'student_enrollments' => $matriculas,
                EnrollmentAllocationHistory::TABLE => $alocacoes, 'attendance_marks' => $marcas] as $tabela => $rows) {
                foreach (array_chunk($rows, 100) as $lote) {
                    $db->table($tabela)->insert($lote);
                }
            }
            $this->assertSame($antes, $medir(500));
        });
    }
}
