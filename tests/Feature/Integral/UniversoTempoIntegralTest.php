<?php

namespace Tests\Feature\Integral;

use App\Models\Tenant\IntegralPactTarget;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\TempoIntegral\JornadaDaTurma;
use App\TempoIntegral\UniversoTempoIntegral;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class UniversoTempoIntegralTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-07-15 10:00:00'));
        $this->tenant(function (): void {
            $this->ano = $this->ano(2027);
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

    private function turma(?int $etapa = 14, ?string $horario = '08:00-15:00', string $turno = 'Integral',
        string $escola = self::ESCOLA_A1, int $tipo = 6): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => 'Turma fictícia '.Str::uuid(), 'stage' => 'Creche', 'modality' => 'Regular',
            'shift' => $turno, 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'inep_stage_code' => $etapa, 'class_type' => $tipo,
            'mediation' => 1, 'schedule_monday' => $horario, 'schedule_tuesday' => $horario,
        ]);

        return $turma;
    }

    private function aluno(): Student
    {
        return Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício integral '.Str::uuid(),
        ]);
    }

    private function matricula(SchoolClass $turma, ?int $etapa = 14, ?Student $aluno = null,
        ?int $individual = null, int $tipo = 6, bool $alocar = true,
        string $inicio = '2027-02-01', ?string $fim = null): StudentEnrollment
    {
        $aluno ??= $this->aluno();
        $m = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $turma->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $aluno->id, 'school_class_id' => $turma->id, 'inep_stage_code' => $individual,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($m, $turma, $etapa, $tipo, $inicio, $fim, $individual);
        }

        return $m;
    }

    private function universo(string $corte = '2027-07-15', array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array
    {
        return app(UniversoTempoIntegral::class)->para($escolas, $this->ano, $corte);
    }

    public function test_estados_e_etapas_estruturadas_sem_identificadores_de_pessoas(): void
    {
        $this->tenant(function (): void {
            $m = $this->matricula($this->turma());
            $this->matricula($this->turma(19, '08:00-12:00', 'Manhã'), 19);
            $this->matricula($this->turma(14, null));
            $this->matricula($this->turma(14, null, 'Turno indefinido'));
            $this->matricula($this->turma(14, '08:00-12:00'));
            $r = $this->universo();
            self::assertTrue($r['uso_interno']);
            self::assertTrue($r['exige_projecao_de_divulgacao']);
            self::assertSame(5, $r['rede']['pessoas_distintas']);
            foreach (['integral_comprovado', 'parcial_comprovado', 'inferido', 'desconhecido', 'divergente'] as $estado) {
                self::assertSame(['vinculos' => 1, 'pessoas_distintas' => 1], $r['rede']['estados'][$estado]);
            }
            self::assertSame(4, $r['rede']['etapas']['fundamental_iniciais']['vinculos']);
            self::assertSame(1, $r['rede']['etapas']['fundamental_finais']['vinculos']);
            self::assertSame(0, $r['escolas'][self::ESCOLA_A2]['vinculos']);
            $json = json_encode($r, JSON_THROW_ON_ERROR);
            foreach ([$m->id, $m->student_id, $m->school_class_id, 'Aluno fictício', 'Turma fictícia', '_pessoas', 'student_id'] as $proibido) {
                self::assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_conflito_em_duas_escolas_conta_pessoa_uma_vez_na_rede_e_nao_confirma(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $this->matricula($this->turma(), aluno: $aluno);
            $this->matricula($this->turma(19, escola: self::ESCOLA_A2), 19, $aluno);
            $r = $this->universo();
            self::assertSame(['vinculos' => 2, 'pessoas_distintas' => 1], $r['rede']['estados']['divergente']);
            self::assertSame(['vinculos' => 2, 'pessoas_distintas' => 1], $r['rede']['pendencias']['conflito_de_vinculos']);
            self::assertSame(1, $r['rede']['pessoas_distintas']);
            self::assertSame(1, $r['rede']['etapas']['sem_etapa']['pessoas_distintas']);
            self::assertSame(0, $r['rede']['estados']['integral_comprovado']['vinculos']);
            $restrito = $this->universo(escolas: [self::ESCOLA_A1]);
            self::assertSame(1, $restrito['rede']['pendencias']['conflito_de_vinculos']['vinculos']);
            self::assertArrayNotHasKey(self::ESCOLA_A2, $restrito['escolas']);
            self::assertNull($restrito['metas']);
        });
    }

    public function test_transferencia_no_meio_do_ano_usa_fronteira_exclusiva_e_nao_imputa_jornada(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $this->matricula($this->turma(), aluno: $aluno, fim: '2027-07-15');
            $this->matricula($this->turma(19, escola: self::ESCOLA_A2), 19, $aluno, inicio: '2027-07-15');
            $antes = $this->universo('2027-07-14');
            self::assertSame(1, $antes['escolas'][self::ESCOLA_A1]['etapas']['fundamental_iniciais']['estados']['desconhecido']['vinculos']);
            self::assertSame(0, $antes['escolas'][self::ESCOLA_A2]['vinculos']);
            $r = $this->universo();
            self::assertSame(0, $r['escolas'][self::ESCOLA_A1]['vinculos']);
            self::assertSame(1, $r['escolas'][self::ESCOLA_A2]['etapas']['fundamental_finais']['estados']['integral_comprovado']['vinculos']);
            self::assertSame(1, $r['rede']['pessoas_distintas']);
            self::assertSame([], $r['rede']['pendencias']);
        });
    }

    public function test_multietapa_exige_snapshot_individual_e_alocacao_nao_e_turma_atual(): void
    {
        $this->tenant(function (): void {
            $multi = $this->turma(22);
            $atual = $this->turma(19);
            $m = $this->matricula($atual, 19, alocar: false);
            CensusAllocationFixture::add($m, $multi, 22, 6, '2027-02-01', null, 14);
            $this->matricula($multi, 22, individual: 19);
            $this->matricula($multi, 22);
            $this->matricula($atual, 19, alocar: false);
            $r = $this->universo()['rede'];
            self::assertSame(1, $r['etapas']['fundamental_iniciais']['estados']['integral_comprovado']['vinculos']);
            self::assertSame(1, $r['etapas']['fundamental_finais']['estados']['integral_comprovado']['vinculos']);
            self::assertSame(1, $r['pendencias']['sem_etapa']['vinculos']);
            self::assertSame(1, $r['pendencias']['alocacao_nao_comprovada']['vinculos']);
            self::assertSame(2, $r['estados']['desconhecido']['vinculos']);
        });
    }

    public function test_aee_comprovado_nao_e_segunda_escolarizacao_nem_soma_jornada(): void
    {
        $this->tenant(function (): void {
            $aluno = $this->aluno();
            $this->matricula($this->turma(), aluno: $aluno);
            $this->matricula($this->turma(null, tipo: 5, escola: self::ESCOLA_A2), null, $aluno, tipo: 5);
            $r = $this->universo()['rede'];
            self::assertSame(1, $r['vinculos']);
            self::assertSame(1, $r['pessoas_distintas']);
            self::assertSame(1, $r['fora_escopo']);
            self::assertSame(1, $r['estados']['integral_comprovado']['vinculos']);
        });
    }

    public function test_corte_fora_do_ano_e_comparacao_sem_base_nao_sao_zero(): void
    {
        $this->tenant(function (): void {
            $this->matricula($this->turma());
            $r = $this->universo('2027-01-31');
            self::assertFalse($r['disponivel']);
            self::assertNull($r['rede']);
            self::assertSame('desconhecido', $r['estado']);
            IntegralPactTarget::query()->create([
                'id' => (string) Str::uuid(), 'school_year_id' => $this->ano->id, 'stage' => 'creche',
                'target_enrollments' => 10, 'updated_by' => $this->auditFixtureUser->id,
            ]);
            $anterior = $this->ano(2026);
            $r = app(UniversoTempoIntegral::class)->comparar([self::ESCOLA_A1, self::ESCOLA_A2], $this->ano,
                '2027-07-15', $anterior, '2026-07-15');
            self::assertSame('comprovado', $r['atual']['estado']);
            self::assertSame('desconhecido', $r['anterior']['estado']);
            self::assertSame('desconhecido', $r['comparacao']['estado']);
            self::assertNull($r['comparacao']['novas_observadas']);
            self::assertSame(10, $r['atual']['metas']['creche']);
            self::assertNull($r['atual']['metas']['pre_escola']);
            self::assertNull($r['anterior']['metas']['creche']);
        });
    }

    public function test_lote_consultas_fixas_e_transacao_composta_protegida(): void
    {
        $this->tenant(function (): void {
            $this->matricula($this->turma());
            $db = DB::connection('tenant');
            $medir = function (int $n) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $this->universo();
                    self::assertSame($n, $r['rede']['pessoas_distintas']);
                    $consultas = $db->getQueryLog();
                    self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $consultas[0]['query']);
                    self::assertCount(10, $consultas);

                    return count($consultas);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $um = $medir(1);
            for ($i = 1; $i < 50; $i++) {
                $this->matricula($this->turma());
            }
            self::assertSame($um, $medir(50));
            self::assertSame(0, $db->transactionLevel());
            $db->transaction(function (): void {
                $this->expectException(LogicException::class);
                app(JornadaDaTurma::class)->noRetrato($this->ano, [], '2027-07-15');
            });
        });
    }
}
