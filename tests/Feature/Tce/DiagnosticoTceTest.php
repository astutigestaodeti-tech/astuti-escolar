<?php

namespace Tests\Feature\Tce;

use App\Academics\AnnualSchoolCounts;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tce\DiagnosticoTce;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class DiagnosticoTceTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-07-15 10:00:00'));
        config(['censo.year_reference' => 2027]);
        $this->tenant(function (): void {
            $this->ano = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-07-01', 'end_date' => '2027-12-18', 'status' => 'active',
            ]);
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        // Não deixar turmas, alocações e marcas na base *_test para o
        // teste de isolamento seguinte, que limpa só vínculos e escolas.
        if (isset($this->municipioA)) {
            $this->tenant(fn () => $this->limparBaseTenantDescartavel());
        }
        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function turma(string $escola = self::ESCOLA_A1): SchoolClass
    {
        $t = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => 'Turma fictícia reservada '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $t->id, 'inep_stage_code' => 14, 'class_type' => 6,
        ]);

        return $t;
    }

    private function vinculo(SchoolClass $t, string $inicio = '2027-07-01', ?string $fim = null, bool $alocar = true): StudentEnrollment
    {
        $p = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício reservado '.Str::uuid()]);
        $v = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $t->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $p->id, 'school_class_id' => $t->id,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($v, $t, 14, 6, $inicio, $fim);
        }

        return $v;
    }

    private function dia(string $data, string $tipo, ?string $escola = null): void
    {
        SchoolCalendarDay::query()->create([
            'id' => (string) Str::uuid(), 'school_year_id' => $this->ano->id,
            'school_id' => $escola, 'date' => $data, 'kind' => $tipo, 'description' => 'Calendário fictício reservado',
        ]);
    }

    private function chamada(SchoolClass $t, string $data, array $marcas = []): void
    {
        $s = AttendanceSession::query()->create([
            'id' => (string) Str::uuid(), 'school_class_id' => $t->id, 'attendance_date' => $data,
            'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
        ]);
        foreach ($marcas as $id) {
            AttendanceMark::query()->create([
                'id' => (string) Str::uuid(), 'attendance_session_id' => $s->id,
                'student_id' => $id, 'status' => 'present', 'observation' => 'Observação fictícia reservada',
            ]);
        }
    }

    private function diagnostico(string $corte = '2027-07-15', array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array
    {
        return app(DiagnosticoTce::class)->para($escolas, $this->ano, $corte);
    }

    public function test_recortes_consumidores_ativos_e_alocacao_historica(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $this->vinculo($t, fim: '2027-07-15');
            $this->vinculo($t, inicio: '2027-07-15');
            $this->vinculo($t, alocar: false);
            $this->vinculo($t);
            $r = $this->diagnostico('2027-07-14', [self::ESCOLA_A1]);
            $u = $r['escolas'][self::ESCOLA_A1];
            self::assertSame(2, $u['matriculas']['comprovadas_no_corte']);
            self::assertSame(1, $u['matriculas']['indeterminadas']);
            self::assertSame(1, $u['matriculas']['pendencias']['matricula_ativa_com_inicio_posterior_ao_corte']);
            self::assertSame(1, $u['matriculas']['pendencias']['composicao_ativos_diverge_do_corte']);
            $legado = app(AnnualSchoolCounts::class)->forSchools(collect([self::ESCOLA_A1]), $this->ano);
            self::assertSame(3, $legado[self::ESCOLA_A1]['enrollments']);
            foreach (['painel_rede', 'relatorio_mensal', 'conferencia_censo'] as $nome) {
                self::assertSame(3, $u['consumidores'][$nome]['contagem_na_emissao']);
                self::assertSame(1, $u['consumidores'][$nome]['diferenca_para_corte']);
                self::assertSame('divergencia_de_contagem', $u['consumidores'][$nome]['motivo']);
            }
            self::assertSame(1, $r['rede']['consumidores']['painel_rede']['escolas_com_divergencia']);
            $fronteira = $this->diagnostico(escolas: [self::ESCOLA_A1])['rede']['matriculas'];
            self::assertSame(2, $fronteira['comprovadas_no_corte']);
            config(['censo.year_reference' => 2026]);
            $outro = $this->diagnostico(escolas: [self::ESCOLA_A1]);
            self::assertSame(2026, $outro['recortes']['conferencia_censo']['exercicio']);
            self::assertNull($outro['escolas'][self::ESCOLA_A1]['consumidores']['conferencia_censo']['diferenca_para_corte']);
        });
    }

    public function test_calendario_chamada_vazia_feriado_e_dia_sem_chamada(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $v = $this->vinculo($t);
            $this->dia('2027-07-02', 'holiday');
            $this->dia('2027-07-02', 'extra_school_day', self::ESCOLA_A1);
            $this->dia('2027-07-03', 'extra_school_day', self::ESCOLA_A1);
            $this->chamada($t, '2027-07-01', [$v->student_id]);
            $this->chamada($t, '2027-07-03');
            $this->chamada($t, '2027-07-02', [$v->student_id]);
            $u = $this->diagnostico('2027-07-05', [self::ESCOLA_A1])['rede'];
            self::assertSame(3, $u['calendario']['dias_planejados_ate_corte']);
            self::assertSame(200, $u['calendario']['minimo_anual_provisorio_por_escola']);
            self::assertGreaterThan(0, $u['calendario']['dias_abaixo_referencia']);
            self::assertSame(3, $u['cobertura']['turmas_dia_esperadas']);
            self::assertSame(2, $u['cobertura']['turmas_dia_com_chamada']);
            self::assertSame(1, $u['cobertura']['turmas_dia_sem_chamada']);
            self::assertSame(1, $u['cobertura']['sessoes_sem_marca']);
            self::assertSame(1, $u['cobertura']['pendencias']['turma_dia_letivo_sem_chamada']);
        });
    }

    public function test_ausencia_de_calendario_e_dados_nao_vira_zero(): void
    {
        $this->tenant(function (): void {
            $this->vinculo($this->turma());
            $r = $this->diagnostico();
            $u = $r['escolas'][self::ESCOLA_A1];
            self::assertNull($u['calendario']['dias_planejados_ano']);
            self::assertNull($u['calendario']['dias_abaixo_referencia']);
            self::assertSame(1, $u['cobertura']['turmas_sem_calendario_explicito']);
            self::assertNull($u['cobertura']['turmas_dia_sem_chamada']);
            self::assertNull($r['escolas'][self::ESCOLA_A2]['matriculas']['comprovadas_no_corte']);
            self::assertNull($r['rede']['matriculas']['comprovadas_no_corte']);
            self::assertSame(1, $r['rede']['matriculas']['pendencias']['sem_registros_de_matricula_no_ano']);
        });
    }

    public function test_corte_indisponivel_e_escola_externa(): void
    {
        $this->tenant(function (): void {
            foreach (['2027-07-16', '2027-06-30'] as $corte) {
                $r = $this->diagnostico($corte);
                self::assertFalse($r['disponivel']);
                self::assertNull($r['rede']);
            }
            $this->expectException(InvalidArgumentException::class);
            $this->diagnostico(escolas: [self::ESCOLA_B1]);
        });
    }

    public function test_consultas_fixas_somente_leitura_e_limite_de_linhas(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $v = $this->vinculo($t);
            $this->dia('2027-07-01', 'event');
            $db = DB::connection('tenant');
            $medir = function (int $n) use ($db, $t, $v): void {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $this->diagnostico();
                    $consultas = collect($db->getQueryLog());
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
                self::assertTrue($r['uso_interno']);
                self::assertTrue($r['exige_projecao_de_divulgacao']);
                self::assertSame($n, $r['escolas'][self::ESCOLA_A1]['matriculas']['comprovadas_no_corte']);
                self::assertCount(5, $consultas);
                self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $consultas[0]['query']);
                $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                foreach ([$v->id, $v->student_id, $t->id, 'Aluno fictício reservado', 'Turma fictícia reservada',
                    'Calendário fictício reservado', 'Observação fictícia reservada'] as $proibido) {
                    self::assertStringNotContainsString($proibido, $json);
                }
                $q = $consultas->last();
                self::assertStringContainsString('WITH limites AS', $q['query']);
                $db->transaction(function () use ($db, $q): void {
                    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    $linhas = $db->select($q['query'], $q['bindings']);
                    self::assertCount(2, $linhas);
                    foreach ($linhas as $linha) {
                        self::assertObjectNotHasProperty('student_id', $linha);
                        self::assertObjectNotHasProperty('turma', $linha);
                        self::assertObjectNotHasProperty('vinculo', $linha);
                    }
                });
            };
            $this->chamada($t, '2027-07-01', [$v->student_id]);
            $medir(1);
            $pessoas = [$v->student_id];
            for ($i = 1; $i < 50; $i++) {
                $pessoas[] = $this->vinculo($t)->student_id;
            }
            foreach (['2027-07-02', '2027-07-05', '2027-07-06'] as $data) {
                $this->chamada($t, $data, $pessoas);
            }
            $medir(50);
            self::assertSame(0, $db->transactionLevel());
            $db->transaction(function (): void {
                $this->expectException(LogicException::class);
                $this->diagnostico();
            });
        });
    }
}
