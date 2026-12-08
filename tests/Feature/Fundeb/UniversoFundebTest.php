<?php

namespace Tests\Feature\Fundeb;

use App\Fundeb\UniversoFundeb;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCensus;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolInfrastructureCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class UniversoFundebTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-06-10 10:00:00'));
        $this->tenant(function (): void {
            $this->ano = $this->ano(2027);
            $this->censoEscola(self::ESCOLA_A1);
            $this->censoEscola(self::ESCOLA_A2);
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

    private function ano(int $ano): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => $ano, 'start_date' => $ano.'-02-01',
            'end_date' => $ano.'-12-20', 'status' => 'active',
        ]);
    }

    private function censoEscola(string $escola, int $dependencia = 3, int $zona = 1, int $localizacao = 7): void
    {
        SchoolCensus::query()->create([
            'school_id' => $escola, 'operating_status' => 1, 'administrative_dependency' => $dependencia,
            'location_zone' => $zona, 'differentiated_location' => $localizacao,
        ]);
    }

    private function escola(int $dependencia = 3, int $zona = 1, int $localizacao = 7): string
    {
        $escola = School::query()->create([
            'id' => (string) Str::uuid(), 'name' => 'Escola fictícia '.Str::uuid(), 'status' => 'active',
        ]);
        $this->censoEscola($escola->id, $dependencia, $zona, $localizacao);

        return $escola->id;
    }

    private function turma(?int $etapa, ?float $horas = 4, int $tipo = 6, bool $especial = false,
        string $escola = self::ESCOLA_A1): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            // Nome e texto de etapa deliberadamente não representam o segmento.
            'name' => 'Creche integral fictícia '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'daily_hours' => $horas, 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'inep_stage_code' => $etapa,
            'class_type' => $tipo, 'special_class' => $especial,
        ]);

        return $turma;
    }

    private function aluno(): Student
    {
        return Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício Fundeb '.Str::uuid(),
        ]);
    }

    private function matricula(SchoolClass $turma, ?int $etapa, int $tipo = 6, ?Student $aluno = null,
        bool $alocar = true, ?int $individual = null, ?string $inicio = '2027-02-01', ?string $fim = null): StudentEnrollment
    {
        $aluno ??= $this->aluno();
        $m = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $turma->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $aluno->id, 'school_class_id' => $turma->id, 'inep_stage_code' => $individual,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($m, $turma, $etapa, $tipo, $inicio ?? '2027-02-01', $fim, $individual);
        }

        return $m;
    }

    private function universo(): array
    {
        return app(UniversoFundeb::class)->para($this->ano);
    }

    public function test_segmentos_base_jornada_e_etapas_estruturadas(): void
    {
        $this->tenant(function (): void {
            $esperados = [
                [1, 7, 'creche_integral_publica', false],
                [1, 6.9, 'creche_parcial_publica', false],
                [2, 8, 'pre_escola_integral_publica', false],
                [2, 4, 'pre_escola_parcial_publica', false],
                [14, 7, 'fundamental_integral', false],
                [18, 4, 'fundamental_parcial_anos_iniciais', false],
                [19, 4, 'fundamental_parcial_anos_finais', false],
                [41, 4, 'fundamental_parcial_anos_finais', false],
                [69, 4, 'eja', false],
                [70, 4, 'eja', false],
                [72, 4, 'eja', false],
                [14, 4, 'educacao_especial', true],
                [1, 4, 'creche_parcial_publica', true],
            ];
            $contagens = [];
            foreach ($esperados as [$etapa, $horas, $segmento, $especial]) {
                $this->matricula($this->turma($etapa, $horas, especial: $especial), $etapa);
                $contagens[$segmento] = ($contagens[$segmento] ?? 0) + 1;
            }
            $r = $this->universo();
            $this->assertTrue($r['uso_interno']);
            $this->assertTrue($r['exige_projecao_de_divulgacao']);
            $this->assertTrue($r['disponivel']);
            $this->assertSame('2027-05-26', $r['referencia']);
            $this->assertSame('2027-06-10', $r['atributos_na_emissao']);
            $this->assertSame(count($esperados), $r['rede']['matriculas_base']);
            $this->assertSame(count($esperados), $r['rede']['alunos_distintos']);
            $this->assertSame(0, $r['rede']['pendentes']);
            $this->assertSame(0, $r['escolas'][self::ESCOLA_A2]['matriculas']);
            foreach ($contagens as $segmento => $quantidade) {
                $this->assertSame(['tipo' => 'base', 'matriculas' => $quantidade, 'alunos_distintos' => $quantidade],
                    $r['rede']['segmentos'][$segmento]);
            }
            $this->assertCount(count($contagens), $r['rede']['segmentos']);
        });
    }

    public function test_aee_adicional_e_aluno_distinto_na_rede_e_por_escola(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $base = $this->matricula($this->turma(14), 14, aluno: $aluno);
            $aee = $this->matricula($this->turma(null, null, 5, escola: self::ESCOLA_A2), null, 5, $aluno);
            $r = $this->universo();
            $this->assertSame(2, $r['rede']['matriculas']);
            $this->assertSame(1, $r['rede']['matriculas_base']);
            $this->assertSame(1, $r['rede']['matriculas_adicionais']);
            $this->assertSame(1, $r['rede']['alunos_distintos']);
            $this->assertSame(1, $r['escolas'][self::ESCOLA_A1]['alunos_distintos']);
            $this->assertSame(1, $r['escolas'][self::ESCOLA_A2]['alunos_distintos']);
            $this->assertSame(['tipo' => 'adicional', 'matriculas' => 1, 'alunos_distintos' => 1], $r['rede']['segmentos']['aee']);
            $json = json_encode($r, JSON_THROW_ON_ERROR);
            foreach ([$aluno->id, $base->id, $aee->id, $base->school_class_id, $aee->school_class_id, 'Aluno fictício', 'student_id', 'enrollment_id', 'centavos', 'vaaf_min'] as $proibido) {
                $this->assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_multiplicadores_territoriais_nao_sao_matriculas_adicionais(): void
    {
        $this->tenant(function (): void {
            $campo = $this->escola(zona: 2);
            $indigena = $this->escola(zona: 2, localizacao: 2);
            $quilombola = $this->escola(zona: 2, localizacao: 3);
            $oferta = $this->escola();
            SchoolInfrastructureCensus::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $oferta, 'census_year' => 2027,
                'answers' => (object) ['160' => '1'],
            ]);
            foreach ([$campo, $indigena, $quilombola, $oferta] as $escola) {
                $this->matricula($this->turma(14, escola: $escola), 14);
            }
            $r = $this->universo()['rede'];
            $this->assertSame(4, $r['matriculas']);
            $this->assertSame(4, $r['alunos_distintos']);
            $this->assertSame(0, $r['matriculas_adicionais']);
            foreach (['educacao_campo' => 1, 'educacao_indigena' => 2, 'educacao_quilombola' => 1] as $segmento => $n) {
                $this->assertSame(['tipo' => 'multiplicador', 'matriculas' => $n, 'alunos_distintos' => $n], $r['segmentos'][$segmento]);
            }
        });
    }

    public function test_pendencias_sem_jornada_etapa_alocacao_e_conveniada(): void
    {
        $this->tenant(function (): void {
            $this->matricula($this->turma(14, null), 14);
            $this->matricula($this->turma(null), null);
            $this->matricula($this->turma(14), 14, alocar: false);
            $this->matricula($this->turma(22), 22);
            $this->matricula($this->turma(14), 14, inicio: null);
            $this->matricula($this->turma(1, escola: $this->escola(dependencia: 4)), 1);
            $this->matricula($this->turma(25), 25);
            $this->matricula($this->turma(null, null, 4), null, 4);
            $this->matricula($this->turma(null, null, 5), null, 5);
            $r = $this->universo()['rede'];
            $this->assertSame(9, $r['candidatos']);
            $this->assertSame(9, $r['pendentes']);
            $this->assertSame(0, $r['matriculas']);
            $this->assertSame(1, $r['pendencias']['sem_jornada']);
            $this->assertSame(2, $r['pendencias']['sem_etapa']);
            $this->assertSame(2, $r['pendencias']['alocacao_nao_comprovada']);
            $this->assertSame(2, $r['pendencias']['fora_escopo_municipal']);
            $this->assertSame(1, $r['pendencias']['tipo_fora_escopo']);
            $this->assertSame(1, $r['pendencias']['aee_sem_escolarizacao_comprovada']);
            $this->assertSame($r['pendentes'], array_sum($r['pendencias']));
        });
    }

    public function test_referencia_historica_e_multietapa_individual(): void
    {
        $this->tenant(function (): void {
            $atual = $this->turma(19, 7);
            $origem = $this->turma(22, 4);
            $m = $this->matricula($atual, 19, alocar: false);
            CensusAllocationFixture::add($m, $origem, 22, 6, '2027-02-01', '2027-06-01', 14);
            CensusAllocationFixture::add($m, $atual, 19, 6, '2027-06-01', null, 19);
            $this->matricula($atual, 19, inicio: '2027-06-01');
            $this->matricula($origem, 22, individual: 14, fim: '2027-05-26');
            $r = $this->universo()['rede'];
            $this->assertSame(1, $r['candidatos']);
            $this->assertSame(1, $r['segmentos']['fundamental_parcial_anos_iniciais']['matriculas']);
            $this->assertArrayNotHasKey('fundamental_integral', $r['segmentos']);
        });
    }

    public function test_exercicio_sem_catalogo_nao_herda_e_referencia_futura_indisponivel(): void
    {
        $this->tenant(function (): void {
            $this->ano = $this->ano(2028);
            $this->assertFalse($this->universo()['disponivel']);
            $this->travelTo(Carbon::parse('2028-06-10'));
            $turma = $this->turma(14);
            $this->matricula($turma, 14, inicio: '2028-02-01');
            $r = $this->universo();
            $this->assertTrue($r['disponivel']);
            $this->assertNull($r['revisao_fontes']);
            $this->assertSame(1, $r['rede']['pendencias']['segmento_sem_fator']);
            $this->assertSame(0, $r['rede']['matriculas']);
        });
    }

    public function test_numero_de_consultas_independe_da_quantidade_e_transacao_somente_leitura(): void
    {
        $this->tenant(function (): void {
            $turma = $this->turma(14);
            $this->matricula($turma, 14);
            $db = DB::connection('tenant');
            $medir = function (int $n) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $this->universo();
                    $queries = $db->getQueryLog();
                    $this->assertSame($n, $r['rede']['matriculas']);
                    $this->assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $queries[0]['query']);
                    $this->assertLessThanOrEqual(13, count($queries));

                    return count($queries);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $um = $medir(1);
            for ($i = 1; $i < 50; $i++) {
                $this->matricula($turma, 14);
            }
            $this->assertSame($um, $medir(50));
            $this->assertSame(0, $db->transactionLevel());
            $db->transaction(function (): void {
                $this->expectException(LogicException::class);
                $this->universo();
            });
        });
    }
}
