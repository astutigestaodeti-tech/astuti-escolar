<?php

namespace Tests\Feature\Equity;

use App\Academics\EnrollmentAllocationHistory;
use App\Equity\DesempenhoEquidade;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentSpecialEducation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

class DesempenhoEquidadeTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    private SchoolClass $a;

    private SchoolClass $outraA;

    private SchoolClass $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-08-10 10:00:00'));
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

    private function periodo(int $numero): string
    {
        return AcademicPeriod::query()->where('school_year_id', $this->ano->id)->where('number', $numero)->sole()->id;
    }

    private function componente(string $codigo): string
    {
        return CurricularComponent::query()->where('code', $codigo)->sole()->id;
    }

    private function nota(StudentEnrollment $matricula, int $periodo, string $componente, ?float $nota): GradeEntry
    {
        return GradeEntry::query()->create([
            'id' => (string) Str::uuid(), 'student_enrollment_id' => $matricula->id,
            'school_class_id' => $matricula->school_class_id, 'academic_period_id' => $this->periodo($periodo),
            'curricular_component_id' => $this->componente($componente), 'grade' => $nota,
            'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
        ]);
    }

    private function confirmar(StudentEnrollment $matricula, string $resultado, ?string $sugestao = null, bool $revisao = false): void
    {
        $sugestao ??= $resultado;
        StudentFinalResult::query()->create([
            'id' => (string) Str::uuid(), 'school_class_id' => $matricula->school_class_id,
            'student_enrollment_id' => $matricula->id, 'suggested_result' => $sugestao,
            'result' => $resultado, 'override_reason' => $sugestao === $resultado ? null : 'Decisão humana fictícia para teste',
            'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
            'assessment_needs_review' => $revisao,
        ]);
    }

    private function desempenho(array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2], string $data = '2027-08-10'): array
    {
        return app(DesempenhoEquidade::class)->para($escolas, $this->ano, $data);
    }

    private function grupo(array $resultado, string $escola, string $dimensao, string $grupo): array
    {
        return $resultado['escolas'][$escola]['recortes'][$dimensao][$grupo];
    }

    public function test_media_dos_componentes_e_dos_alunos_distingue_zero_de_ausencia(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno(['race_color' => 'parda', 'sex' => 'female', 'residence_zone' => 'urban']);
            StudentSpecialEducation::query()->create(['student_id' => $aluno->id, 'conditions' => ['tea']]);
            $a = $this->matricula($aluno, $this->a);
            $zero = $this->matricula($this->aluno(['race_color' => 'parda', 'sex' => 'male']), $this->a);
            $sem = $this->matricula($this->aluno(['race_color' => 'parda']), $this->a);
            $ausente = $this->matricula($this->aluno(), $this->a);
            foreach ([$a, $zero, $sem, $ausente] as $m) {
                $this->alocar($m, $this->a);
            }
            $this->nota($a, 1, 'matematica', 2.0);
            $this->nota($a, 2, 'matematica', 8.0);
            $this->nota($a, 1, 'lingua-portuguesa', 9.0);
            $this->nota($a, 2, 'lingua-portuguesa', null);
            $this->nota($zero, 1, 'matematica', 0.0);
            $this->nota($sem, 1, 'matematica', null);
            DescriptiveAssessment::query()->create([
                'id' => (string) Str::uuid(), 'student_enrollment_id' => $sem->id,
                'school_class_id' => $this->a->id, 'academic_period_id' => $this->periodo(1),
                'revision' => 1, 'opinion' => 'Parecer fictício sem nota numérica',
                'author_id' => $this->auditFixtureUser->id, 'created_at' => now(),
            ]);

            $resultado = $this->desempenho();
            $this->assertTrue($resultado['uso_interno']);
            $this->assertTrue($resultado['exige_projecao_de_divulgacao']);
            $this->assertSame('2027-08-10', $resultado['atributos_na_emissao']);
            $parda = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'parda');
            $this->assertSame(3, $parda['vigentes']);
            $this->assertSame(2, $parda['vinculos_com_nota']);
            $this->assertSame(1, $parda['vinculos_sem_nota']);
            $this->assertSame(7.0, $parda['soma_medias']);
            $this->assertSame(3.5, $parda['media_notas']);
            $this->assertSame($parda, $this->grupo($resultado, self::ESCOLA_A1, 'raca_agregada_ppi', 'ppi'));
            foreach ([['sexo', 'female'], ['zona', 'urban'], ['deficiencia', 'sim']] as [$dimensao, $categoria]) {
                $this->assertSame(7.0, $this->grupo($resultado, self::ESCOLA_A1, $dimensao, $categoria)['media_notas']);
            }
            $this->assertSame(0.0, $this->grupo($resultado, self::ESCOLA_A1, 'sexo', 'male')['media_notas']);
            $naoInformada = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'sem_informacao');
            $this->assertSame(1, $naoInformada['vigentes']);
            $this->assertSame(1, $naoInformada['vinculos_sem_nota']);
            $this->assertNull($naoInformada['media_notas']);
            $this->assertSame(0, $resultado['escolas'][self::ESCOLA_A2]['total']['vigentes']);

            $json = json_encode($resultado, JSON_THROW_ON_ERROR);
            foreach ([$a, $zero, $sem, $ausente] as $m) {
                $this->assertStringNotContainsString($m->id, $json);
                $this->assertStringNotContainsString($m->student_id, $json);
            }
            foreach ([$this->a->id, 'Aluno fict', 'Parecer fict', 'student_id', 'enrollment_id', '"matricula"', '"tea"'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_resultados_humanos_e_pendencias_controlam_taxas(): void
    {
        $this->tenant(function (): void {
            $aprovado = $this->matricula($this->aluno(['race_color' => 'preta']), $this->a);
            $retido = $this->matricula($this->aluno(['race_color' => 'preta']), $this->a);
            $outro = $this->matricula($this->aluno(['race_color' => 'preta']), $this->a);
            $sem = $this->matricula($this->aluno(['race_color' => 'branca']), $this->a);
            $revisao = $this->matricula($this->aluno(['race_color' => 'parda']), $this->a);
            $pendente = $this->matricula($this->aluno(['race_color' => 'parda']), $this->a);
            $futuro = $this->matricula($this->aluno(['race_color' => 'branca']), $this->a);
            foreach ([$aprovado, $retido, $outro, $sem, $revisao, $futuro] as $m) {
                $this->alocar($m, $this->a);
            }
            $this->confirmar($aprovado, 'aprovado', 'retido');
            $this->confirmar($retido, 'retido', 'aprovado');
            $this->confirmar($outro, 'cursando');
            $this->confirmar($revisao, 'aprovado', revisao: true);
            $this->travelTo(Carbon::parse('2027-08-11 10:00:00'));
            $this->confirmar($futuro, 'aprovado');

            $resultado = $this->desempenho();
            $preta = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'preta');
            $this->assertSame(1, $preta['aprovados']);
            $this->assertSame(1, $preta['retidos']);
            $this->assertSame(1, $preta['outros']);
            $this->assertSame(0, $preta['sem_resultado_confirmado']);
            $this->assertSame(33.3, $preta['taxa_aprovacao']);
            $this->assertSame(33.3, $preta['taxa_retencao']);
            $branca = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'branca');
            $this->assertSame(2, $branca['sem_resultado_confirmado']);
            $this->assertSame(0, $branca['aprovados']);
            $this->assertNull($branca['taxa_aprovacao']);
            $this->assertNull($branca['taxa_retencao']);
            $parda = $this->grupo($resultado, self::ESCOLA_A1, 'raca', 'parda');
            $this->assertSame(2, $parda['candidatos']);
            $this->assertSame(1, $parda['vigentes']);
            $this->assertSame(1, $parda['pendencias_universo']);
            $this->assertSame(1, $parda['resultados_em_revisao']);
            $this->assertSame(2, $parda['vinculos_com_pendencia']);
            $this->assertSame(1, $parda['aprovados']);
            $this->assertNull($parda['taxa_aprovacao']);
            $this->assertNull($parda['taxa_retencao']);
        });
    }

    public function test_transferencia_no_ano_nao_transporta_notas_nem_resultados_entre_vinculos(): void
    {
        $this->tenant(function (): void {
            $this->travelTo(Carbon::parse('2027-05-20 10:00:00'));
            $aluno = $this->aluno(['race_color' => 'indigena']);
            $origem = $this->matricula($aluno, $this->a, fim: '2027-06-01');
            $this->alocar($origem, $this->a, fim: '2027-06-01');
            $this->nota($origem, 1, 'matematica', 4.0);
            $this->confirmar($origem, 'retido');

            $this->travelTo(Carbon::parse('2027-08-10 10:00:00'));
            $destino = $this->matricula($aluno, $this->b, '2027-06-01');
            $this->alocar($destino, $this->b, inicio: '2027-06-01');
            DB::connection('tenant')->table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $origem->id, 'destination_enrollment_id' => $destino->id,
                'transfer_date' => '2027-06-01',
            ]);
            $this->nota($destino, 3, 'matematica', 9.0);

            $antes = $this->desempenho(data: '2027-05-26');
            $grupo = $this->grupo($antes, self::ESCOLA_A1, 'raca', 'indigena');
            $this->assertSame(1, $grupo['vigentes']);
            $this->assertSame(4.0, $grupo['media_notas']);
            $this->assertSame(1, $grupo['retidos']);
            $this->assertSame(0, $antes['escolas'][self::ESCOLA_A2]['total']['vigentes']);
            $depois = $this->desempenho();
            $this->assertSame(0, $depois['escolas'][self::ESCOLA_A1]['total']['vigentes']);
            $grupo = $this->grupo($depois, self::ESCOLA_A2, 'raca', 'indigena');
            $this->assertSame(1, $grupo['vigentes']);
            $this->assertSame(9.0, $grupo['media_notas']);
            $this->assertSame(0, $grupo['retidos']);
            $this->assertSame(1, $grupo['sem_resultado_confirmado']);
            $local = $this->desempenho([self::ESCOLA_A2]);
            $this->assertSame([self::ESCOLA_A2], array_keys($local['escolas']));
            $this->assertSame($depois['escolas'][self::ESCOLA_A2], $local['escolas'][self::ESCOLA_A2]);
        });
    }

    public function test_lancamento_posterior_e_nota_alterada_nao_reconstituem_o_passado(): void
    {
        $this->tenant(function (): void {
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a);
            $nota = $this->nota($m, 1, 'matematica', 8.0);
            $this->nota($m, 1, 'lingua-portuguesa', 6.0);
            $this->travelTo(Carbon::parse('2027-08-11 10:00:00'));
            $nota->update(['grade' => 9.0]);
            $this->nota($m, 2, 'lingua-portuguesa', 10.0);

            $grupo = $this->desempenho()['escolas'][self::ESCOLA_A1]['total'];
            $this->assertSame(6.0, $grupo['media_notas']);
            $this->assertSame(1, $grupo['pendencias_notas']);
            $this->assertSame(1, $grupo['vinculos_com_pendencia']);
            $this->assertNull($grupo['taxa_retencao']);
            $this->assertFalse($this->desempenho(data: '2027-08-12')['disponivel']);
        });
    }

    public function test_quatro_selects_independentes_de_escolas_e_quantidade_de_alunos(): void
    {
        $this->tenant(function (): void {
            $m = $this->matricula($this->aluno(), $this->a);
            $this->alocar($m, $this->a);
            $this->nota($m, 1, 'matematica', 0.0);
            $db = DB::connection('tenant');
            $medir = function (array $escolas, int $quantidade) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $resultado = $this->desempenho($escolas);
                    $queries = $db->getQueryLog();
                    $selects = array_filter($queries, fn (array $q): bool => str_starts_with(strtolower(ltrim($q['query'])), 'select'));
                    $this->assertCount(4, $selects);
                    $this->assertSame($quantidade, array_sum(array_column(array_column($resultado['escolas'], 'total'), 'vigentes')));
                    $this->assertSame(1, $resultado['escolas'][self::ESCOLA_A1]['total']['vinculos_com_nota']);

                    return count($queries);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $antes = $medir([self::ESCOLA_A1], 1);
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
