<?php

namespace Tests\Feature\Equity;

use App\Academics\EnrollmentAllocationHistory;
use App\Equity\UniversoTemporalEquidade;
use App\Models\Tenant\SchoolClass;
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

class UniversoTemporalEquidadeTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    private SchoolClass $a;

    private SchoolClass $outraA;

    private SchoolClass $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-06-10 10:00:00'));
        $this->tenant(function (): void {
            $this->ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active',
            ]);
            $this->a = $this->turma(self::ESCOLA_A1);
            $this->outraA = $this->turma(self::ESCOLA_A1);
            $this->b = $this->turma(self::ESCOLA_A2);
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

    private function turma(string $escola): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => 'Turma fictícia '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function aluno(array $atributos = []): Student
    {
        return Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício equidade '.Str::uuid(),
            ...$atributos,
        ]);
    }

    private function matricula(Student $aluno, SchoolClass $turma, ?string $inicio = '2027-02-01', ?string $fim = null, ?string $status = null): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $aluno->id,
            'school_id' => $turma->school_id, 'school_year_id' => $this->ano->id,
            'school_class_id' => $turma->id, 'inep_stage_code' => 19,
            'started_at' => $inicio, 'ended_at' => $fim,
            'status' => $status ?? ($fim === null ? 'active' : 'transferred'),
        ]);
    }

    private function alocar(StudentEnrollment $matricula, ?SchoolClass $turma, ?int $etapa = 14, ?int $tipo = 6,
        string $inicio = '2027-02-01', ?string $fim = null, ?int $individual = null): void
    {
        CensusAllocationFixture::add($matricula, $turma, $etapa, $tipo, $inicio, $fim, $individual);
    }

    private function universo(array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2], ?string $data = null): array
    {
        return app(UniversoTemporalEquidade::class)->para($escolas, $this->ano, $data);
    }

    public function test_transferencia_posterior_conta_na_origem_e_ingresso_posterior_fica_fora(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $origem = $this->matricula($aluno, $this->a, fim: '2027-06-01');
            $destino = $this->matricula($aluno, $this->b, '2027-06-01');
            $this->alocar($origem, $this->a, fim: '2027-06-01');
            $this->alocar($destino, $this->b, inicio: '2027-06-01');
            $novo = $this->matricula($this->aluno(), $this->b, '2027-06-02');
            $this->alocar($novo, $this->b, inicio: '2027-06-02');

            $resultado = $this->universo();
            $this->assertTrue($resultado['disponivel']);
            $this->assertSame('2027-05-26', $resultado['referencia']);
            $this->assertSame(1, $resultado['escolas'][self::ESCOLA_A1]['vigentes']);
            $this->assertSame(0, $resultado['escolas'][self::ESCOLA_A2]['candidatos']);
            $fronteira = $this->universo(data: '2027-06-01')['escolas'];
            $this->assertSame(0, $fronteira[self::ESCOLA_A1]['candidatos']);
            $this->assertSame(1, $fronteira[self::ESCOLA_A2]['vigentes']);
            $this->assertSame(2, $this->universo(data: '2027-06-02')['escolas'][self::ESCOLA_A2]['vigentes']);
            $this->assertSame([self::ESCOLA_A1], array_keys($this->universo([self::ESCOLA_A1])['escolas']));
        });
    }

    public function test_trocas_antes_e_depois_usam_exclusivamente_turma_etapa_e_tipo_historicos(): void
    {
        $this->tenant(function (): void {
            // Ambas as matrículas estão hoje na mesma turma, mas os
            // snapshots na referência são diferentes, inclusive códigos.
            $antes = $this->matricula($this->aluno(), $this->outraA);
            $depois = $this->matricula($this->aluno(), $this->outraA);
            $this->alocar($antes, $this->a, 14, 6, fim: '2027-05-20');
            $this->alocar($antes, $this->outraA, 22, 6, '2027-05-20', individual: 15);
            $this->alocar($depois, $this->a, 14, 9, fim: '2027-06-01');
            $this->alocar($depois, $this->outraA, 22, 6, '2027-06-01', individual: 16);

            $escola = $this->universo()['escolas'][self::ESCOLA_A1];
            $this->assertSame(2, $escola['vigentes']);
            $this->assertSame(0, $escola['pendentes']);
            $this->assertCount(2, $escola['alocacoes']);
            $this->assertContains([
                'turma' => $this->a->id, 'etapa_individual' => null,
                'etapa_turma' => 14, 'tipo' => 9, 'quantidade' => 1,
            ], $escola['alocacoes']);
            $this->assertContains([
                'turma' => $this->outraA->id, 'etapa_individual' => 15,
                'etapa_turma' => 22, 'tipo' => 6, 'quantidade' => 1,
            ], $escola['alocacoes']);
        });
    }

    public function test_inicio_desconhecido_sem_alocacao_e_janela_ambigua_sao_pendencias(): void
    {
        $this->tenant(function (): void {
            $semInicio = $this->matricula($this->aluno(), $this->a, null);
            $this->alocar($semInicio, $this->a);
            $this->matricula($this->aluno(), $this->a);
            $lacuna = $this->matricula($this->aluno(), $this->a);
            $this->alocar($lacuna, $this->a, inicio: '2027-06-01');
            $semTurma = $this->matricula($this->aluno(), $this->a);
            $this->alocar($semTurma, null, null, null);
            $encerramento = $this->matricula($this->aluno(), $this->a, status: 'completed');
            $this->alocar($encerramento, $this->a);
            $valida = $this->matricula($this->aluno(), $this->a);
            $this->alocar($valida, $this->a);

            $escola = $this->universo()['escolas'][self::ESCOLA_A1];
            $this->assertSame(6, $escola['candidatos']);
            $this->assertSame(1, $escola['vigentes']);
            $this->assertSame(5, $escola['pendentes']);
            $this->assertSame(1, $escola['pendencias']['inicio_ausente']);
            $this->assertSame(3, $escola['pendencias']['alocacao_nao_comprovada']);
            $this->assertSame(1, $escola['pendencias']['vinculo_ambiguo']);
            $this->assertSame($escola['pendentes'], array_sum($escola['pendencias']));
            $this->assertSame(1, array_sum($escola['recortes']['raca']));
        });
    }

    public function test_cobertura_distingue_nao_declarado_e_nao_informado_sem_identificadores(): void
    {
        $this->tenant(function (): void {
            $ids = [];
            foreach ([
                ['race_color' => 'nao_declarada', 'sex' => 'female', 'residence_zone' => 'urban'],
                [],
                ['race_color' => 'parda', 'sex' => 'male', 'residence_zone' => 'rural'],
            ] as $i => $atributos) {
                $aluno = $this->aluno($atributos);
                if ($i === 2) {
                    StudentSpecialEducation::query()->create(['student_id' => $aluno->id, 'conditions' => ['tea']]);
                }
                $m = $this->matricula($aluno, $this->a);
                $this->alocar($m, $this->a);
                $ids[] = $aluno->id;
                $ids[] = $m->id;
            }

            $resultado = $this->universo();
            $this->assertSame('2027-06-10', $resultado['atributos_na_emissao']);
            $escola = $resultado['escolas'][self::ESCOLA_A1];
            $this->assertSame(['informado' => 1, 'nao_informado' => 1, 'nao_declarado' => 1], $escola['cobertura']['raca']);
            $this->assertSame(1, $escola['recortes']['raca']['nao_declarada']);
            $this->assertSame(1, $escola['recortes']['raca']['sem_informacao']);
            $this->assertSame(1, $escola['raca_agregada_ppi']);
            $this->assertSame(['informado' => 2, 'nao_informado' => 1, 'nao_declarado' => 0], $escola['cobertura']['sexo']);
            $this->assertSame($escola['cobertura']['sexo'], $escola['cobertura']['zona']);
            $this->assertSame(['informado' => 1, 'nao_informado' => 2, 'nao_declarado' => 0], $escola['cobertura']['deficiencia']);
            $this->assertSame(['sim' => 1, 'nao' => 2], $escola['recortes']['deficiencia']);
            foreach ($escola['cobertura'] as $cobertura) {
                $this->assertSame(3, array_sum($cobertura));
            }
            $json = json_encode($resultado, JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('Aluno fict', $json);
            $this->assertStringNotContainsString('student_id', $json);
            $this->assertStringNotContainsString('enrollment_id', $json);
            $this->assertStringNotContainsString('"tea"', $json);
            foreach ($ids as $id) {
                $this->assertStringNotContainsString($id, $json);
            }
        });
    }

    public function test_referencia_futura_nao_e_um_universo_vazio_comprovado(): void
    {
        $this->tenant(function (): void {
            $this->assertFalse($this->universo(data: '2027-06-11')['disponivel']);
            $this->assertFalse($this->universo(data: '2027-01-01')['disponivel']);
            $this->assertSame([], $this->universo(data: '2027-06-11')['escolas']);
        });
    }

    public function test_uma_consulta_para_um_e_quinhentos_alunos(): void
    {
        $this->tenant(function (): void {
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a);
            $db = DB::connection('tenant');
            $medir = function (int $quantidade) use ($db): void {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $escola = $this->universo([self::ESCOLA_A1])['escolas'][self::ESCOLA_A1];
                    $this->assertCount(1, $db->getQueryLog());
                    $this->assertSame($quantidade, $escola['vigentes']);
                    $this->assertSame($quantidade, $escola['cobertura']['raca']['nao_informado']);
                    $this->assertSame($quantidade, $escola['alocacoes'][0]['quantidade']);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $medir(1);
            $alunos = $matriculas = $alocacoes = [];
            for ($i = 1; $i < 500; $i++) {
                $aluno = (string) Str::uuid();
                $vinculo = (string) Str::uuid();
                $alunos[] = ['id' => $aluno, 'full_name' => 'Aluno fictício escala '.$i, 'created_at' => now(), 'updated_at' => now()];
                $matriculas[] = ['id' => $vinculo, 'student_id' => $aluno, 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $this->ano->id, 'school_class_id' => $this->a->id, 'status' => 'active',
                    'started_at' => '2027-02-01', 'created_at' => now(), 'updated_at' => now()];
                $alocacoes[] = ['id' => (string) Str::uuid(), 'enrollment_id' => $vinculo, 'school_id' => self::ESCOLA_A1,
                    'school_year_id' => $this->ano->id, 'school_class_id' => $this->a->id, 'valid_from' => '2027-02-01',
                    'class_inep_stage_code' => 14, 'class_type' => 6,
                    'recorded_at' => '2027-02-01 10:00:00', 'recorded_by' => $this->auditFixtureUser->id, 'source' => 'ingresso', 'reason' => 'Teste fictício'];
            }
            foreach (['students' => $alunos, 'student_enrollments' => $matriculas, EnrollmentAllocationHistory::TABLE => $alocacoes] as $tabela => $rows) {
                foreach (array_chunk($rows, 100) as $lote) {
                    $db->table($tabela)->insert($lote);
                }
            }
            $medir(500);
        });
    }
}
