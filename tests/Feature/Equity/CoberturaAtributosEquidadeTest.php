<?php

namespace Tests\Feature\Equity;

use App\Academics\EnrollmentAllocationHistory;
use App\Equity\CoberturaAtributosEquidade;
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
use ReflectionMethod;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

class CoberturaAtributosEquidadeTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    private SchoolClass $a;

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

    private function cobertura(array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2], string $data = '2027-05-26'): array
    {
        return app(CoberturaAtributosEquidade::class)->para($escolas, $this->ano, $data);
    }

    public function test_cobertura_na_emissao_separa_ausencia_nao_declarado_e_pendencias(): void
    {
        $this->tenant(function (): void {
            $sem = $this->aluno();
            $com = $this->aluno(['race_color' => 'parda', 'sex' => 'female', 'residence_zone' => 'urban']);
            $declaracao = $this->aluno(['race_color' => 'nao_declarada', 'sex' => 'male', 'residence_zone' => 'rural']);
            // Registro vazio também comprova a existência da ficha, não
            // a presença ou ausência de uma condição de educação especial.
            StudentSpecialEducation::query()->create(['student_id' => $com->id, 'conditions' => []]);
            StudentSpecialEducation::query()->create(['student_id' => $declaracao->id, 'conditions' => ['tea']]);

            $matriculas = [];
            foreach ([$sem, $com, $declaracao] as $aluno) {
                $matricula = $this->matricula($aluno, $this->a);
                $this->alocar($matricula, $this->a);
                $matriculas[] = $matricula;
            }
            $pendente = $this->aluno(['race_color' => 'branca', 'sex' => 'female', 'residence_zone' => 'urban']);
            StudentSpecialEducation::query()->create(['student_id' => $pendente->id, 'conditions' => []]);
            $matriculas[] = $this->matricula($pendente, $this->a);
            $futuro = $this->matricula($this->aluno(['race_color' => 'preta']), $this->a, '2027-06-01');
            $this->alocar($futuro, $this->a, inicio: '2027-06-01');

            $resultado = $this->cobertura();
            $this->assertTrue($resultado['disponivel']);
            $this->assertSame('2027-05-26', $resultado['referencia']);
            $this->assertSame('2027-06-10', $resultado['atributos_na_emissao']);
            $this->assertSame('indisponivel', $resultado['disponibilidade_temporal']);
            $this->assertStringContainsString('não existe histórico temporal', $resultado['rotulo_temporal']);
            $this->assertStringContainsString('não declaração de inexistência', $resultado['rotulo_educacao_especial']);
            $this->assertTrue($resultado['uso_interno']);
            $this->assertTrue($resultado['exige_projecao_de_divulgacao']);

            $escola = $resultado['escolas'][self::ESCOLA_A1];
            $this->assertSame(4, $escola['candidatos']);
            $this->assertSame(3, $escola['vigentes']);
            $this->assertSame(1, $escola['pendentes_universo']);
            $this->assertSame(['raca', 'sexo', 'zona', 'deficiencia'], array_keys($escola['cobertura']));
            $this->assertSame([
                'informado' => 1, 'nao_declarado' => 1, 'sem_informacao' => 1, 'pendentes_universo' => 1,
            ], $escola['cobertura']['raca']);
            foreach (['sexo', 'zona', 'deficiencia'] as $dimensao) {
                $this->assertSame([
                    'informado' => 2, 'nao_declarado' => 0, 'sem_informacao' => 1, 'pendentes_universo' => 1,
                ], $escola['cobertura'][$dimensao]);
            }
            foreach ($escola['cobertura'] as $dimensao) {
                $this->assertSame(4, array_sum($dimensao));
            }

            // O significado de sim/nao nos consumidores anteriores não muda:
            // a ficha vazia continua sem condição registrada no recorte antigo.
            $antigo = app(UniversoTemporalEquidade::class)->para([self::ESCOLA_A1], $this->ano, '2027-05-26');
            $this->assertSame(['sim' => 1, 'nao' => 2], $antigo['escolas'][self::ESCOLA_A1]['recortes']['deficiencia']);
            $this->assertSame([self::ESCOLA_A1], array_keys($this->cobertura([self::ESCOLA_A1])['escolas']));

            $json = json_encode($resultado, JSON_THROW_ON_ERROR);
            foreach ($matriculas as $matricula) {
                $this->assertStringNotContainsString($matricula->id, $json);
                $this->assertStringNotContainsString($matricula->student_id, $json);
            }
            foreach ([$futuro->id, $futuro->student_id, $this->a->id, 'Aluno fict', '"tea"', 'student_id', 'enrollment_id', '"matricula"', '"ppi"', '"transporte"', '"nse"'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_valores_fora_da_lista_sao_sem_informacao_sem_relaxar_checks_do_banco(): void
    {
        // Os CHECKs impedem esses valores no banco. Exercitar o mesmo
        // classificador de linhas de leitura com uma linha sintética,
        // sem remover constraints ou adulterar a persistência.
        $normalizar = new ReflectionMethod(UniversoTemporalEquidade::class, 'recortesDaLinha');
        $recortes = $normalizar->invoke(app(UniversoTemporalEquidade::class), (object) [
            'race_color' => 'invalida', 'sex' => 'x', 'residence_zone' => 'outra', 'especial' => 0,
        ]);
        $servico = app(CoberturaAtributosEquidade::class);
        $situacao = new ReflectionMethod(CoberturaAtributosEquidade::class, 'situacao');
        foreach (['raca', 'sexo', 'zona'] as $dimensao) {
            $this->assertSame('sem_informacao', $recortes[$dimensao]);
            $this->assertSame('sem_informacao', $situacao->invoke($servico, $dimensao, $recortes[$dimensao]));
            $this->assertSame('sem_informacao', $situacao->invoke($servico, $dimensao, 'fora_da_lista'));
        }
    }

    public function test_escola_sem_vinculos_e_referencia_indisponivel_sao_distintas(): void
    {
        $this->tenant(function (): void {
            $resultado = $this->cobertura([self::ESCOLA_A2]);
            $this->assertTrue($resultado['disponivel']);
            $escola = $resultado['escolas'][self::ESCOLA_A2];
            $this->assertSame(0, $escola['candidatos']);
            $this->assertSame(0, $escola['vigentes']);
            $this->assertSame(0, $escola['pendentes_universo']);
            $this->assertCount(4, $escola['cobertura']);
            foreach ($escola['cobertura'] as $dimensao) {
                $this->assertSame([
                    'informado' => 0, 'nao_declarado' => 0, 'sem_informacao' => 0, 'pendentes_universo' => 0,
                ], $dimensao);
            }

            $futuro = $this->cobertura(data: '2027-06-11');
            $this->assertFalse($futuro['disponivel']);
            $this->assertSame('indisponivel', $futuro['disponibilidade_temporal']);
            $this->assertSame([], $futuro['escolas']);
        });
    }

    public function test_duas_consultas_para_zero_um_e_quinhentos_vinculos_sem_ler_conteudo(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $medir = function (array $escolas, int $quantidade) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $resultado = $this->cobertura($escolas);
                    $queries = $db->getQueryLog();
                    $selects = array_filter($queries, fn (array $q): bool => str_starts_with(strtolower(ltrim($q['query'])), 'select'));
                    $this->assertCount(2, $selects);
                    foreach ($selects as $query) {
                        $sql = strtolower($query['query']);
                        foreach (['conditions', 'exam_resources', 'learning_disorders', 'aee_activities', 'full_name', 'audit_logs', 'health', 'cid', 'laudo'] as $proibido) {
                            $this->assertStringNotContainsString($proibido, $sql);
                        }
                    }
                    $this->assertSame($quantidade, array_sum(array_column($resultado['escolas'], 'vigentes')));
                    $total = 0;
                    foreach ($resultado['escolas'] as $escola) {
                        $total += $escola['cobertura']['raca']['sem_informacao'];
                    }
                    $this->assertSame($quantidade, $total);

                    return count($queries);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $antes = $medir([self::ESCOLA_A1], 0);
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a);
            $this->assertSame($antes, $medir([self::ESCOLA_A1], 1));
            $alunos = $matriculas = $alocacoes = [];
            for ($i = 1; $i < 500; $i++) {
                $aluno = (string) Str::uuid();
                $vinculo = (string) Str::uuid();
                $turma = $i % 2 === 0 ? $this->a : $this->b;
                $alunos[] = ['id' => $aluno, 'full_name' => 'Aluno fictício escala '.$i, 'created_at' => now(), 'updated_at' => now()];
                $matriculas[] = ['id' => $vinculo, 'student_id' => $aluno, 'school_id' => $turma->school_id,
                    'school_year_id' => $this->ano->id, 'school_class_id' => $turma->id, 'status' => 'active',
                    'started_at' => '2027-02-01', 'created_at' => now(), 'updated_at' => now()];
                $alocacoes[] = ['id' => (string) Str::uuid(), 'enrollment_id' => $vinculo, 'school_id' => $turma->school_id,
                    'school_year_id' => $this->ano->id, 'school_class_id' => $turma->id, 'valid_from' => '2027-02-01',
                    'class_inep_stage_code' => 14, 'class_type' => 6, 'recorded_at' => '2027-02-01 10:00:00',
                    'recorded_by' => $this->auditFixtureUser->id, 'source' => 'ingresso', 'reason' => 'Teste fictício'];
            }
            foreach (['students' => $alunos, 'student_enrollments' => $matriculas, EnrollmentAllocationHistory::TABLE => $alocacoes] as $tabela => $rows) {
                foreach (array_chunk($rows, 100) as $lote) {
                    $db->table($tabela)->insert($lote);
                }
            }
            $this->assertSame($antes, $medir([self::ESCOLA_A1, self::ESCOLA_A2], 500));
        });
    }
}
