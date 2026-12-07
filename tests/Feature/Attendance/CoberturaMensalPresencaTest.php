<?php

namespace Tests\Feature\Attendance;

use App\Academics\EnrollmentAllocationHistory;
use App\Attendance\CoberturaMensalPresenca;
use App\Attendance\ProjecaoTemporalPresenca;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

class CoberturaMensalPresencaTest extends TwoMunicipalityTestCase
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

    private function aluno(): string
    {
        return Student::query()->create(['id' => (string) Str::uuid(),
            'full_name' => 'Aluno fictício', 'birth_date' => '2019-02-01'])->id;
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

    private function cobertura(array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2], int $mes = 4): Collection
    {
        return app(CoberturaMensalPresenca::class)->para($escolas, $this->ano, $mes);
    }

    private function linha(Collection $resultado, StudentEnrollment $matricula): array
    {
        return collect($resultado->get($matricula->school_id)['vinculos'])->firstWhere('matricula', $matricula->id);
    }

    private function contagens(array $linha, int $esperados, int $chamadas, int $marcas, int $semChamada, int $semMarca, string $situacao): void
    {
        $this->assertSame($esperados, $linha['dias_esperados']);
        $this->assertSame($chamadas, $linha['dias_com_chamada']);
        $this->assertSame($marcas, $linha['dias_com_marca']);
        $this->assertSame($semChamada, $linha['dias_sem_chamada']);
        $this->assertSame($semMarca, $linha['dias_sem_marca']);
        $this->assertSame($situacao, $linha['situacao']);
    }

    private function dias(): array
    {
        // Abril de 2027: quatro segundas e quatro terças, conforme horário.
        return ['05', '06', '12', '13', '19', '20', '26', '27'];
    }

    public function test_mes_completo_usa_dias_previstos_e_preserva_projecao(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            foreach ($this->dias() as $i => $dia) {
                $this->marcar($m->student_id, $this->a, '2027-04-'.$dia, $i === 0 ? 'justified' : 'present');
            }
            $resultado = $this->cobertura();
            $linha = $this->linha($resultado, $m);
            $this->contagens($linha, 8, 8, 8, 0, 0, 'completa');
            $this->assertSame('Cobertura completa', $linha['rotulo']);
            $this->assertSame([], $linha['pendencias']);
            $this->assertSame(0, $linha['dias_com_marcas_duplicadas']);
            $this->assertSame(0, $linha['dias_com_marca_pendente']);
            $this->assertSame(87, $linha['projecao']['percentual']);
            $projecao = app(ProjecaoTemporalPresenca::class)->para([self::ESCOLA_A1], $this->ano, 4);
            $this->assertSame($projecao->get(self::ESCOLA_A1)[0], $linha['projecao']);
            $turma = collect($resultado->get(self::ESCOLA_A1)['turmas'])->sole();
            $this->assertSame($this->a->id, $turma['turma']);
            $this->assertSame(8, $turma['dias_esperados']);
            $this->assertSame(8, $turma['dias_com_chamada']);
            $this->assertSame('completa', $turma['situacao']);
        });
    }

    public function test_sem_chamada_da_turma_e_sessao_sem_marca_do_aluno_sao_distintos(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            $linha = $this->linha($this->cobertura(), $m);
            $this->contagens($linha, 8, 0, 0, 8, 0, 'sem_chamada');
            $this->assertNull($linha['projecao']['percentual']);
            $this->sessao($this->a, '2027-04-05');
            $this->marcar($m->student_id, $this->a, '2027-04-06', 'present');
            $linha = $this->linha($this->cobertura(), $m);
            $this->contagens($linha, 8, 2, 1, 6, 1, 'parcial');
            $this->assertSame(100, $linha['projecao']['percentual']);
            $this->assertSame('Cobertura parcial', $linha['rotulo']);
        });
    }

    public function test_troca_de_turma_divide_dias_esperados_sem_ler_turma_atual(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $m = $this->matricula($this->aluno(), $this->outraA);
            $this->alocar($m, $this->a, '2027-04-01', '2027-04-15');
            $this->alocar($m, $this->a, '2027-04-15', '2027-04-15');
            $this->alocar($m, $this->outraA, '2027-04-15');
            foreach ($this->dias() as $dia) {
                $this->marcar($m->student_id, (int) $dia < 15 ? $this->a : $this->outraA, '2027-04-'.$dia, 'present');
            }
            $linha = $this->linha($this->cobertura(), $m);
            $this->contagens($linha, 8, 8, 8, 0, 0, 'completa');
            $turmas = collect($linha['turmas'])->keyBy('turma');
            foreach ([$this->a, $this->outraA] as $turma) {
                $this->assertSame(4, $turmas[$turma->id]['dias_esperados']);
                $this->assertSame(4, $turmas[$turma->id]['dias_com_marca']);
            }
        });
    }

    public function test_transferencia_separa_dias_e_sinaliza_duplicidade_da_fronteira(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $aluno = $this->aluno();
            $a = $this->matricula($aluno, $this->a, '2027-04-01', '2027-04-13');
            $b = $this->matricula($aluno, $this->b, '2027-04-13');
            $this->alocar($a, $this->a, '2027-04-01', '2027-04-13');
            $this->alocar($b, $this->b, '2027-04-13');
            $this->elo($a, $b, '2027-04-13');
            foreach ($this->dias() as $dia) {
                $this->marcar($aluno, (int) $dia < 13 ? $this->a : $this->b, '2027-04-'.$dia, 'present');
            }
            $rede = $this->cobertura();
            $this->contagens($this->linha($rede, $a), 3, 3, 3, 0, 0, 'completa');
            $this->contagens($this->linha($rede, $b), 5, 5, 5, 0, 0, 'completa');
            $this->marcar($aluno, $this->a, '2027-04-13', 'present');
            $rede = $this->cobertura();
            $this->contagens($this->linha($rede, $a), 3, 3, 3, 0, 0, 'parcial');
            $linha = $this->linha($rede, $b);
            $this->contagens($linha, 5, 5, 4, 0, 0, 'parcial');
            $this->assertSame(1, $linha['dias_com_marca_pendente']);
            foreach ([$a, $b] as $m) {
                $linha = $this->linha($rede, $m);
                $this->assertSame(1, $linha['dias_com_marcas_duplicadas']);
                $this->assertContains(['dia' => '2027-04-13', 'motivo' => 'fronteira_com_duas_escolas'], $linha['pendencias']);
                $local = $this->cobertura([$m->school_id]);
                $this->assertSame([$m->school_id], $local->keys()->all());
                $this->assertSame($linha, $this->linha($local, $m));
            }
        });
    }

    public function test_feriado_recesso_e_dia_nao_letivo_prevalecem_e_nao_alteram_percentual(): void
    {
        $this->tenant(function (): void {
            $this->calendario('2027-04-05', 'holiday');
            $this->calendario('2027-04-05', 'extra_school_day', self::ESCOLA_A1);
            $this->calendario('2027-04-06', 'non_school_day', self::ESCOLA_A1);
            $this->calendario('2027-04-12', 'recess');
            $this->calendario('2027-04-17', 'extra_school_day', self::ESCOLA_A1);
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            foreach (['13', '17', '19', '20', '26', '27'] as $dia) {
                $this->marcar($m->student_id, $this->a, '2027-04-'.$dia, 'present');
            }
            $this->marcar($m->student_id, $this->a, '2027-04-05', 'absent');
            $linha = $this->linha($this->cobertura(), $m);
            $this->contagens($linha, 6, 6, 6, 0, 0, 'completa');
            $this->assertSame(7, $linha['projecao']['dias_com_chamada']);
            $this->assertSame(85, $linha['projecao']['percentual']);
        });
    }

    public function test_calendario_ausente_no_ano_mes_ou_escola_nao_vira_zero(): void
    {
        $this->tenant(function (): void {
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            $this->marcar($m->student_id, $this->a, '2027-04-05', 'present');
            foreach ([0, 1, 2] as $cenario) {
                if ($cenario === 1) {
                    $this->calendario('2027-03-08');
                } elseif ($cenario === 2) {
                    $this->calendario('2027-04-05', 'event', self::ESCOLA_A2);
                }
                $resultado = $this->cobertura();
                $linha = $this->linha($resultado, $m);
                $this->assertFalse($resultado->get(self::ESCOLA_A1)['calendario_conhecido']);
                foreach (['dias_esperados', 'dias_com_chamada', 'dias_sem_chamada', 'dias_sem_marca', 'dias_com_marca', 'dias_com_marca_pendente'] as $campo) {
                    $this->assertNull($linha[$campo]);
                }
                $this->assertSame('desconhecida', $linha['situacao']);
                $this->assertSame('Cobertura desconhecida', $linha['rotulo']);
                $this->assertSame(100, $linha['projecao']['percentual']);
                $this->assertNull(collect($resultado->get(self::ESCOLA_A1)['turmas'])->sole()['dias_esperados']);
            }
        });
    }

    public function test_alocacao_incompleta_nao_deixa_cobertura_parecer_completa(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-15');
            foreach (['19', '20', '26', '27'] as $dia) {
                $this->marcar($m->student_id, $this->a, '2027-04-'.$dia, 'present');
            }
            $linha = $this->linha($this->cobertura(), $m);
            $this->contagens($linha, 4, 4, 4, 0, 0, 'parcial');
            $this->assertContains(['dia' => '2027-04-05', 'motivo' => 'alocacao_nao_comprovada'], $linha['pendencias']);
            $this->assertNull($linha['projecao']['percentual']);
        });
    }

    public function test_nove_consultas_para_um_e_quinhentos_alunos(): void
    {
        $this->tenant(function (): void {
            $this->calendario();
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            $this->marcar($m->student_id, $this->a, '2027-04-05', 'present');
            $db = DB::connection('tenant');
            $medir = function (int $quantidade) use ($db): void {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $resultado = $this->cobertura([self::ESCOLA_A1])->get(self::ESCOLA_A1);
                    $queries = $db->getQueryLog();
                    $this->assertCount(9, $queries);
                    $linhas = collect($resultado['vinculos']);
                    $this->assertCount($quantidade, $linhas);
                    $this->assertSame(8 * $quantidade, $linhas->sum('dias_esperados'));
                    $this->assertSame($quantidade, $linhas->sum('dias_com_chamada'));
                    $this->assertSame($quantidade, $linhas->sum('dias_com_marca'));
                    $this->assertSame(7 * $quantidade, $linhas->sum('dias_sem_chamada'));
                    $this->assertSame(1, collect($resultado['turmas'])->sole()['dias_com_chamada']);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $medir(1);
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
                $marcas[] = ['id' => (string) Str::uuid(), 'student_id' => $aluno, 'attendance_session_id' => $sessao,
                    'status' => 'justified', 'created_at' => now(), 'updated_at' => now()];
            }
            foreach (['students' => $alunos, 'student_enrollments' => $matriculas,
                EnrollmentAllocationHistory::TABLE => $alocacoes, 'attendance_marks' => $marcas] as $tabela => $rows) {
                foreach (array_chunk($rows, 100) as $lote) {
                    $db->table($tabela)->insert($lote);
                }
            }
            $medir(500);
        });
    }
}
