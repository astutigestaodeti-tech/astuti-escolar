<?php

namespace Tests\Feature\Academics;

use App\Alfabetizacao\UniversoAlfabetizacao;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\LiteracyAssessment;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class UniversoAlfabetizacaoTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-10-15 10:00:00'));
        $this->tenant(function (): void {
            $this->ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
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

    private function turma(?int $etapa, string $escola = self::ESCOLA_A1, int $tipo = 6): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => '9º Ano fictício '.Str::uuid(), 'stage' => 'Ensino Fundamental - anos finais',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create(['school_class_id' => $turma->id, 'inep_stage_code' => $etapa, 'class_type' => $tipo]);

        return $turma;
    }

    private function aluno(): Student
    {
        return Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Criança fictícia '.Str::uuid()]);
    }

    private function vinculo(SchoolClass $turma, ?int $etapa, ?Student $aluno = null, ?int $individual = null,
        bool $alocar = true, string $inicio = '2027-02-01', ?string $fim = null): StudentEnrollment
    {
        $aluno ??= $this->aluno();
        $m = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $turma->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $aluno->id, 'school_class_id' => $turma->id, 'inep_stage_code' => $individual,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($m, $turma, $etapa, 6, $inicio, $fim, $individual);
        }

        return $m;
    }

    private function sondagem(StudentEnrollment $m, SchoolClass $turma, ?string $data = '2027-03-15',
        string $escrita = 'alphabetic', string $leitura = 'words', int $termo = 1, ?string $alterada = null): LiteracyAssessment
    {
        $a = new LiteracyAssessment([
            'id' => (string) Str::uuid(), 'school_class_id' => $turma->id, 'student_enrollment_id' => $m->id,
            'term' => $termo, 'writing' => $escrita, 'reading' => $leitura,
            'recorded_by' => $this->auditFixtureUser->id, 'updated_by' => $this->auditFixtureUser->id,
        ]);
        $a->timestamps = false;
        $a->created_at = $data === null ? null : Carbon::parse($data.' 10:00:00');
        $a->updated_at = ($alterada ?? $data) === null ? null : Carbon::parse(($alterada ?? $data).' 10:00:00');
        $a->save();

        return $a;
    }

    private function universo(string $corte = '2027-10-15', array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array
    {
        return app(UniversoAlfabetizacao::class)->para($escolas, $this->ano, $corte);
    }

    public function test_publico_por_etapa_rubrica_separada_e_cobertura_sem_ids(): void
    {
        $this->tenant(function (): void {
            $primeira = $this->turma(14);
            $segunda = $this->turma(15);
            $m = $this->vinculo($primeira, 14);
            $a = $this->sondagem($m, $primeira);
            $this->vinculo($primeira, 14);
            $this->sondagem($this->vinculo($segunda, 15), $segunda, escrita: 'syllabic_sound', leitura: 'none');
            $this->vinculo($this->turma(16), 16);
            $r = $this->universo();
            self::assertTrue($r['uso_interno']);
            self::assertTrue($r['exige_projecao_de_divulgacao']);
            self::assertSame('desconhecido', $r['estado_data_observada']);
            self::assertSame(3, $r['rede']['pessoas_distintas_elegiveis']);
            self::assertSame(1, $r['rede']['fora_escopo']);
            $b1 = $r['escolas'][self::ESCOLA_A1]['etapas'][14]['bimestres'][1];
            self::assertSame(2, $b1['elegiveis']);
            self::assertSame(1, $b1['avaliadas']);
            self::assertSame(1, $b1['nao_avaliadas']);
            self::assertSame(1, $b1['sem_registro']);
            self::assertSame(0, $b1['indeterminadas']);
            self::assertSame(50.0, $b1['cobertura_pct']);
            self::assertSame(100.0, $b1['escrita_alfabetica_pct']);
            self::assertSame(1, $b1['escrita']['alphabetic']);
            self::assertSame(1, $b1['leitura']['words']);
            self::assertSame(0, $b1['leitura']['none']);
            self::assertNull($b1['avaliadas_com_data_observada']);
            self::assertSame(1, $b1['pendencias']['avaliacao_sem_data']);
            $b2 = $r['rede']['etapas'][15]['bimestres'][1];
            self::assertSame(1, $b2['escrita']['syllabic_sound']);
            self::assertSame(1, $b2['leitura']['none']);
            self::assertSame(0.0, $b2['escrita_alfabetica_pct']);
            $json = json_encode($r, JSON_THROW_ON_ERROR);
            foreach ([$m->id, $m->student_id, $primeira->id, $a->id, 'Criança fictícia', 'student_id', 'student_enrollment_id'] as $proibido) {
                self::assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_multietapa_individual_e_pendencias_de_universo(): void
    {
        $this->tenant(function (): void {
            $multi = $this->turma(22);
            $this->sondagem($this->vinculo($multi, 22, individual: 14), $multi);
            $this->sondagem($this->vinculo($multi, 22, individual: 15), $multi);
            $this->vinculo($multi, 22);
            $this->vinculo($this->turma(14), 14, alocar: false);
            $this->vinculo($this->turma(null), null);
            $r = $this->universo()['rede'];
            self::assertSame(2, $r['pessoas_distintas_elegiveis']);
            self::assertSame(1, $r['etapas'][14]['bimestres'][1]['avaliadas']);
            self::assertSame(1, $r['etapas'][15]['bimestres'][1]['avaliadas']);
            self::assertSame(2, $r['pendencias']['sem_etapa']);
            self::assertSame(1, $r['pendencias']['alocacao_nao_comprovada']);
        });
    }

    public function test_transferencia_preserva_origem_no_corte_e_nao_copia_sondagem(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $origem = $this->turma(14);
            $destino = $this->turma(14, self::ESCOLA_A2);
            $m = $this->vinculo($origem, 14, $aluno, fim: '2027-07-01');
            $this->sondagem($m, $origem);
            $this->vinculo($destino, 14, $aluno, inicio: '2027-07-01');
            $antes = $this->universo('2027-06-30');
            self::assertSame(1, $antes['escolas'][self::ESCOLA_A1]['etapas'][14]['bimestres'][1]['avaliadas']);
            self::assertSame(0, $antes['escolas'][self::ESCOLA_A2]['etapas'][14]['elegiveis']);
            $depois = $this->universo('2027-07-01');
            self::assertSame(0, $depois['escolas'][self::ESCOLA_A1]['etapas'][14]['elegiveis']);
            $grupo = $depois['escolas'][self::ESCOLA_A2]['etapas'][14]['bimestres'][1];
            self::assertSame(1, $grupo['elegiveis']);
            self::assertSame(0, $grupo['avaliadas']);
            self::assertSame(1, $grupo['sem_registro']);
            self::assertNull($grupo['escrita']['alphabetic']);
            self::assertSame(1, $depois['rede']['pessoas_distintas_elegiveis']);
        });
    }

    public function test_ausencia_e_sem_data_de_lancamento_nao_viram_categoria_ou_zero_de_aprendizagem(): void
    {
        $this->tenant(function (): void {
            $turma = $this->turma(14);
            $this->vinculo($turma, 14);
            $this->sondagem($this->vinculo($turma, 14), $turma, null);
            $b = $this->universo()['rede']['etapas'][14]['bimestres'][1];
            self::assertSame(2, $b['nao_avaliadas']);
            self::assertSame(1, $b['sem_registro']);
            self::assertSame(1, $b['indeterminadas']);
            self::assertSame(1, $b['pendencias']['avaliacao_sem_data']);
            self::assertSame(1, $b['pendencias']['avaliacao_sem_data_de_lancamento']);
            self::assertSame(0.0, $b['cobertura_pct']);
            self::assertNull($b['escrita_alfabetica_pct']);
            self::assertNull($b['escrita']['pre_syllabic']);
            self::assertNull($b['leitura']['none']);
            self::assertNull($this->universo()['rede']['etapas'][15]['bimestres'][1]['cobertura_pct']);
        });
    }

    public function test_avaliacao_de_outra_escola_nao_traz_categoria_e_conflito_nao_duplica_pessoa(): void
    {
        $this->tenant(function (): void {
            $turma = $this->turma(14);
            $externa = $this->turma(14, self::ESCOLA_A2);
            $this->sondagem($this->vinculo($turma, 14), $externa);
            $aluno = $this->aluno();
            $this->vinculo($turma, 14, $aluno);
            $this->vinculo($externa, 14, $aluno);
            $r = $this->universo(escolas: [self::ESCOLA_A1]);
            self::assertArrayNotHasKey(self::ESCOLA_A2, $r['escolas']);
            self::assertSame(1, $r['rede']['pessoas_distintas_elegiveis']);
            self::assertSame(1, $r['rede']['pendencias']['conflito_de_vinculos']);
            $b = $r['rede']['etapas'][14]['bimestres'][1];
            self::assertSame(1, $b['pendencias']['avaliacao_de_outra_escola']);
            self::assertSame(1, $b['indeterminadas']);
            self::assertNull($b['escrita']['alphabetic']);
            self::assertSame(1, $this->universo()['rede']['pendencias']['conflito_de_vinculos']);
        });
    }

    public function test_troca_de_turma_mesmo_vinculo_e_revisao_posterior_ao_corte(): void
    {
        $this->tenant(function (): void {
            $origem = $this->turma(14);
            $destino = $this->turma(14);
            $m = $this->vinculo($destino, 14, alocar: false);
            CensusAllocationFixture::add($m, $origem, 14, 6, '2027-02-01', '2027-07-01');
            CensusAllocationFixture::add($m, $destino, 14, 6, '2027-07-01');
            $this->sondagem($m, $origem);
            $this->sondagem($this->vinculo($destino, 14), $destino, alterada: '2027-09-15');
            $b = $this->universo('2027-08-15')['rede']['etapas'][14]['bimestres'][1];
            self::assertSame(1, $b['avaliadas']);
            self::assertSame(1, $b['indeterminadas']);
            self::assertSame(1, $b['pendencias']['avaliacao_revisada_apos_corte']);
            self::assertSame(2, $this->universo()['rede']['etapas'][14]['bimestres'][1]['avaliadas']);
        });
    }

    public function test_bimestre_futuro_e_corte_fora_do_ano_nao_publicam_zero(): void
    {
        $this->tenant(function (): void {
            $this->vinculo($this->turma(14), 14);
            $r = $this->universo('2027-01-31');
            self::assertFalse($r['disponivel']);
            self::assertNull($r['rede']);
            $inicio4 = AcademicPeriod::query()->where('school_year_id', $this->ano->id)
                ->where('kind', 'bimestre')->where('number', 4)->sole()->starts_on;
            $r = $this->universo($inicio4->copy()->subDay()->toDateString());
            self::assertFalse($r['periodos'][4]['disponivel']);
            self::assertNull($r['rede']['etapas'][14]['bimestres'][4]['avaliadas']);
            self::assertNull($r['rede']['etapas'][14]['bimestres'][4]['nao_avaliadas']);
        });
    }

    public function test_consultas_fixas_retrato_somente_leitura_e_lote(): void
    {
        $this->tenant(function (): void {
            $turma = $this->turma(14);
            $this->sondagem($this->vinculo($turma, 14), $turma);
            $db = DB::connection('tenant');
            $medir = function (int $n) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $this->universo();
                    self::assertSame($n, $r['rede']['pessoas_distintas_elegiveis']);
                    self::assertSame($n, $r['rede']['etapas'][14]['bimestres'][1]['avaliadas']);
                    $consultas = $db->getQueryLog();
                    self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $consultas[0]['query']);
                    self::assertCount(9, $consultas);

                    return count($consultas);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $um = $medir(1);
            for ($i = 1; $i < 50; $i++) {
                $this->sondagem($this->vinculo($turma, 14), $turma);
            }
            self::assertSame($um, $medir(50));
            self::assertSame(0, $db->transactionLevel());
            $db->transaction(function (): void {
                $this->expectException(LogicException::class);
                $this->universo();
            });
        });
    }

    public function test_escola_de_outro_municipio_nao_e_aceita(): void
    {
        $this->tenant(function (): void {
            $this->expectException(InvalidArgumentException::class);
            $this->universo(escolas: [self::ESCOLA_B1]);
        });
    }
}
