<?php

namespace Tests\Feature\Attendance;

use App\Academics\EnrollmentAllocationHistory;
use App\Attendance\ProjecaoTemporalPresenca;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolClass;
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

class ProjecaoTemporalPresencaTest extends TwoMunicipalityTestCase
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

    private function projetar(array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2], int $mes = 4): Collection
    {
        return app(ProjecaoTemporalPresenca::class)->para($escolas, $this->ano, $mes);
    }

    private function linha(Collection $resultado, StudentEnrollment $matricula): array
    {
        return collect($resultado->get($matricula->school_id))->firstWhere('matricula', $matricula->id);
    }

    private function contagens(array $linha, int $p, int $f, int $j, ?int $percentual): void
    {
        $this->assertSame($p + $f + $j, $linha['dias_com_chamada']);
        $this->assertSame($p, $linha['presencas']);
        $this->assertSame($f, $linha['faltas']);
        $this->assertSame($j, $linha['justificadas']);
        $this->assertSame($f + $j, $linha['ausencias']);
        $this->assertSame($percentual, $linha['percentual']);
    }

    public function test_mes_na_mesma_turma_com_p_f_j_e_zero_real(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $m = $this->matricula($aluno, $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            foreach (['05' => 'present', '06' => 'absent', '07' => 'justified'] as $dia => $status) {
                $this->marcar($aluno, $this->a, '2027-04-'.$dia, $status);
            }
            $this->marcar($aluno, $this->a, '2027-05-03', 'present');
            $linha = $this->linha($this->projetar(), $m);
            $this->contagens($linha, 1, 1, 1, 33);
            $this->assertSame([], $linha['pendencias']);
            $zero = $this->aluno();
            $z = $this->matricula($zero, $this->a);
            $this->alocar($z, $this->a, '2027-04-01');
            $this->marcar($zero, $this->a, '2027-04-05', 'justified');
            $this->contagens($this->linha($this->projetar(), $z), 0, 0, 1, 0);
        });
    }

    public function test_troca_de_turma_usa_vigencia_e_nao_turma_atual(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $m = $this->matricula($aluno, $this->outraA);
            $this->alocar($m, $this->a, '2027-04-01', '2027-04-15');
            $this->alocar($m, $this->a, '2027-04-15', '2027-04-15'); // intervalo vazio
            $this->alocar($m, $this->outraA, '2027-04-15');
            $this->marcar($aluno, $this->a, '2027-04-14', 'present');
            $this->marcar($aluno, $this->outraA, '2027-04-15', 'justified');
            $this->marcar($aluno, $this->outraA, '2027-04-16', 'absent');
            $linha = $this->linha($this->projetar(), $m);
            $this->contagens($linha, 1, 1, 1, 33);
            $this->assertSame([], $linha['pendencias']);

            // Uma marca na turma anterior após o fim exclusivo não pode
            // ser apropriada pela turma atual nem contabilizada duas vezes.
            $this->marcar($aluno, $this->a, '2027-04-19', 'present');
            $linha = $this->linha($this->projetar(), $m);
            $this->contagens($linha, 1, 1, 1, null);
            $this->assertContains(['dia' => '2027-04-19', 'motivo' => 'marca_sem_alocacao_comprovada'], $linha['pendencias']);
        });
    }

    private function transferencia(string $aluno): array
    {
        $a = $this->matricula($aluno, $this->a, '2027-04-01', '2027-04-15');
        $b = $this->matricula($aluno, $this->b, '2027-04-15');
        $this->alocar($a, $this->a, '2027-04-01', '2027-04-15');
        $this->alocar($b, $this->b, '2027-04-15');
        $this->elo($a, $b, '2027-04-15');

        return [$a, $b];
    }

    public function test_transferencia_separa_escolas_e_fronteira_sem_duplicar(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            [$a, $b] = $this->transferencia($aluno);
            $this->marcar($aluno, $this->a, '2027-04-14', 'present');
            $this->marcar($aluno, $this->b, '2027-04-15', 'absent');
            $this->marcar($aluno, $this->b, '2027-04-16', 'justified');
            $rede = $this->projetar();
            $this->contagens($this->linha($rede, $a), 1, 0, 0, 100);
            $this->contagens($this->linha($rede, $b), 0, 1, 1, 0);
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2] as $escola) {
                $local = $this->projetar([$escola]);
                $this->assertSame([$escola], $local->keys()->all());
                $this->assertSame($rede->get($escola), $local->get($escola));
            }
        });
    }

    public function test_transferencia_a_b_a_preserva_os_tres_vinculos(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $a = $this->matricula($aluno, $this->a, '2027-04-01', '2027-04-10');
            $b = $this->matricula($aluno, $this->b, '2027-04-10', '2027-04-20');
            $volta = $this->matricula($aluno, $this->outraA, '2027-04-20');
            $this->alocar($a, $this->a, '2027-04-01', '2027-04-10');
            $this->alocar($b, $this->b, '2027-04-10', '2027-04-20');
            $this->alocar($volta, $this->outraA, '2027-04-20');
            $this->elo($a, $b, '2027-04-10');
            $this->elo($b, $volta, '2027-04-20');
            $this->marcar($aluno, $this->a, '2027-04-09', 'present');
            $this->marcar($aluno, $this->b, '2027-04-10', 'absent');
            $this->marcar($aluno, $this->outraA, '2027-04-20', 'justified');
            $rede = $this->projetar();
            $this->assertCount(2, $rede->get(self::ESCOLA_A1));
            $this->contagens($this->linha($rede, $a), 1, 0, 0, 100);
            $this->contagens($this->linha($rede, $b), 0, 1, 0, 0);
            $this->contagens($this->linha($rede, $volta), 0, 0, 1, 0);
            $this->assertSame($rede->get(self::ESCOLA_A1), $this->projetar([self::ESCOLA_A1])->get(self::ESCOLA_A1));
        });
    }

    public function test_duas_marcas_na_fronteira_pendentes_em_ambas_as_escolas(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            [$a, $b] = $this->transferencia($aluno);
            $this->marcar($aluno, $this->a, '2027-04-14', 'present');
            $this->marcar($aluno, $this->a, '2027-04-15', 'present');
            $this->marcar($aluno, $this->b, '2027-04-15', 'absent');
            $this->marcar($aluno, $this->b, '2027-04-16', 'justified');
            $rede = $this->projetar();
            $this->contagens($this->linha($rede, $a), 1, 0, 0, null);
            $this->contagens($this->linha($rede, $b), 0, 0, 1, null);
            foreach ([$a, $b] as $m) {
                $linha = $this->linha($rede, $m);
                $this->assertContains(['dia' => '2027-04-15', 'motivo' => 'fronteira_com_duas_escolas'], $linha['pendencias']);
                $this->assertSame($linha, $this->linha($this->projetar([$m->school_id]), $m));
            }
        });
    }

    public function test_marca_unica_na_origem_sem_alocacao_na_fronteira_nao_e_reatribuida(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            [$a, $b] = $this->transferencia($aluno);
            $this->marcar($aluno, $this->a, '2027-04-15', 'present');
            $rede = $this->projetar();
            foreach ([$a, $b] as $m) {
                $linha = $this->linha($rede, $m);
                $this->contagens($linha, 0, 0, 0, null);
                $this->assertContains(['dia' => '2027-04-15', 'motivo' => 'marca_sem_alocacao_comprovada'], $linha['pendencias']);
            }
        });
    }

    public function test_sem_historico_ou_turma_nula_e_mes_sem_chamada_sao_distintos(): void
    {
        $this->tenant(function (): void {
            $sem = $this->matricula($this->aluno(), $this->a);
            $nula = $this->matricula($this->aluno(), $this->a);
            $vazia = $this->matricula($this->aluno(), $this->a);
            $this->alocar($nula, null, '2027-04-01');
            $this->alocar($vazia, $this->a, '2027-04-01');
            $this->marcar($sem->student_id, $this->a, '2027-04-05', 'present');
            $this->marcar($nula->student_id, $this->a, '2027-04-05', 'present');
            $rede = $this->projetar();
            foreach ([$sem, $nula, $vazia] as $m) {
                $this->contagens($this->linha($rede, $m), 0, 0, 0, null);
            }
            $this->assertContains(['dia' => '2027-04-05', 'motivo' => 'alocacao_nao_comprovada'], $this->linha($rede, $sem)['pendencias']);
            $this->assertContains(['dia' => '2027-04-05', 'motivo' => 'turma_nula'], $this->linha($rede, $nula)['pendencias']);
            $this->assertSame([], $this->linha($rede, $vazia)['pendencias']);
        });
    }

    public function test_quatro_consultas_de_um_a_quinhentos_alunos(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $m = $this->matricula($aluno, $this->a);
            $this->alocar($m, $this->a, '2027-04-01');
            $this->marcar($aluno, $this->a, '2027-04-05', 'present');
            $db = DB::connection('tenant');
            $medir = function (int $quantidade) use ($db): void {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $linhas = collect($this->projetar([self::ESCOLA_A1])->get(self::ESCOLA_A1));
                    $queries = $db->getQueryLog();
                    $this->assertCount(4, $queries);
                    $this->assertCount($quantidade, $linhas);
                    $this->assertSame($quantidade, $linhas->sum('dias_com_chamada'));
                    $this->assertSame(1, $linhas->sum('presencas'));
                    $this->assertSame($quantidade - 1, $linhas->sum('justificadas'));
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
