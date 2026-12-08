<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\AlimentacaoEscolar\DiagnosticoAlimentacao;
use App\Meals\SchoolMeals;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolMealServing;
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

final class DiagnosticoAlimentacaoTest extends TwoMunicipalityTestCase
{
    private SchoolYear $ano;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-07-15 10:00:00'));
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

    private function turma(string $escola = self::ESCOLA_A1, ?int $etapa = 14, int $tipo = 6, string $turno = 'Integral', ?string $horario = '08:00-15:00'): SchoolClass
    {
        $t = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => '3º Ano fictício Monte Sereno '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => $turno, 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $t->id, 'inep_stage_code' => $etapa, 'class_type' => $tipo,
            'mediation' => 1, 'schedule_monday' => $horario, 'schedule_tuesday' => $horario,
        ]);

        return $t;
    }

    private function aluno(): Student
    {
        return Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício reservado '.Str::uuid(), 'birth_date' => '2018-04-01',
        ]);
    }

    private function vinculo(SchoolClass $t, ?Student $p = null, ?int $etapa = 14, int $tipo = 6, string $inicio = '2027-02-01', ?string $fim = null, bool $alocar = true): StudentEnrollment
    {
        $p ??= $this->aluno();
        $v = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $t->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $p->id, 'school_class_id' => $t->id,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($v, $t, $etapa, $tipo, $inicio, $fim);
        }

        return $v;
    }

    private function dia(string $data, string $tipo, ?string $escola = null): void
    {
        SchoolCalendarDay::query()->create([
            'id' => (string) Str::uuid(), 'school_year_id' => $this->ano->id,
            'school_id' => $escola, 'date' => $data, 'kind' => $tipo, 'description' => 'Descrição fictícia reservada',
        ]);
    }

    private function chamada(SchoolClass $t, string $data, array $marcas): void
    {
        $s = AttendanceSession::query()->create([
            'id' => (string) Str::uuid(), 'school_class_id' => $t->id, 'attendance_date' => $data,
            'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
        ]);
        foreach ($marcas as $pessoa => $status) {
            AttendanceMark::query()->create([
                'id' => (string) Str::uuid(), 'attendance_session_id' => $s->id, 'student_id' => $pessoa,
                'status' => $status, 'observation' => 'Observação fictícia reservada',
            ]);
        }
    }

    private function servido(string $data, int $quantidade, ?int $sugerida = null, string $refeicao = 'almoco'): void
    {
        SchoolMealServing::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $this->ano->id,
            'meal_date' => $data, 'stage' => 'fundamental', 'meal_type' => $refeicao,
            'quantity' => $quantidade, 'suggested_present' => $sugerida,
            'confirmed_at' => now(), 'confirmed_by' => $this->auditFixtureUser->id,
        ]);
    }

    private function diagnostico(string $corte = '2027-07-15', array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array
    {
        return app(DiagnosticoAlimentacao::class)->para($escolas, $this->ano, $corte);
    }

    public function test_calendario_registro_em_feriado_e_zero_confirmado_distinto_de_ausencia(): void
    {
        $this->tenant(function (): void {
            $this->dia('2027-07-13', 'holiday');
            $this->dia('2027-07-13', 'extra_school_day', self::ESCOLA_A1);
            $this->servido('2027-07-13', 7);
            $this->servido('2027-07-14', 0);
            $r = $this->diagnostico()['escolas'][self::ESCOLA_A1];
            self::assertSame(1, $r['calendario']['dias_nao_letivos_com_registro']);
            self::assertSame(1, $r['calendario']['pendencias']['registro_em_dia_nao_letivo']);
            self::assertSame(1, $r['calendario']['dias_letivos_com_registro']);
            self::assertSame($r['calendario']['dias_letivos'] - 1, $r['calendario']['dias_letivos_sem_registro']);
            self::assertGreaterThan(0, $r['calendario']['pendencias']['dia_letivo_sem_registro']);
            self::assertSame(1, $r['porcoes']['slots_zero_confirmado']);
            self::assertSame(0, $r['porcoes']['quantidade_em_dia_letivo']);
            self::assertSame(7, $r['porcoes']['quantidade_em_dia_nao_letivo']);
            self::assertNull($r['sugestao']['presencas_identificadas_pessoas_dia']);
            self::assertNull($this->diagnostico()['escolas'][self::ESCOLA_A2]['porcoes']['quantidade_registrada']);
        });
    }

    public function test_sugestao_comparavel_sem_somar_pessoas_por_refeicao_e_cobertura_parcial(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $p = $this->vinculo($t);
            $j = $this->vinculo($t);
            $this->vinculo($t);
            $this->chamada($t, '2027-07-15', [$p->student_id => 'present', $j->student_id => 'justified']);
            $this->servido('2027-07-15', 3, 2);
            $this->servido('2027-07-15', 1, 1, 'cafe');
            $legado = app(SchoolMeals::class)->suggested(School::query()->findOrFail(self::ESCOLA_A1), $this->ano, '2027-07-15');
            self::assertSame(1, $legado['fundamental']);
            $r = $this->diagnostico()['escolas'][self::ESCOLA_A1];
            self::assertSame(1, $r['sugestao']['presencas_identificadas_pessoas_dia']);
            self::assertSame(2, $r['sugestao']['slots_comparaveis']);
            self::assertSame(1, $r['sugestao']['slots_sugestao_divergente']);
            self::assertSame(4, $r['porcoes']['quantidade_registrada']);
            self::assertSame(1, $r['porcoes']['slots_quantidade_diferente_da_sugestao']);
            self::assertSame(3, $r['cobertura_no_corte']['esperados']);
            self::assertSame(2, $r['cobertura_no_corte']['com_marca']);
            self::assertSame(1, $r['cobertura_no_corte']['sem_marca_comprovada']);
            self::assertSame(66.7, $r['cobertura_no_corte']['cobertura_pct']);
        });
    }

    public function test_transferencia_na_fronteira_e_etapa_estruturada(): void
    {
        $this->tenant(function (): void {
            $p = $this->aluno();
            $origem = $this->vinculo($this->turma(), $p, fim: '2027-07-15');
            $destino = $this->vinculo($this->turma(self::ESCOLA_A2, 19), $p, 19, inicio: '2027-07-15');
            $antes = $this->diagnostico('2027-07-14');
            self::assertSame(1, $antes['escolas'][self::ESCOLA_A1]['modalidades']['fundamental_iniciais']);
            self::assertSame(1, $antes['rede']['jornada']['desconhecido']);
            $r = $this->diagnostico();
            self::assertSame(0, $r['escolas'][self::ESCOLA_A1]['titularidade']['curriculares_elegiveis']);
            self::assertSame(1, $r['escolas'][self::ESCOLA_A2]['modalidades']['fundamental_finais']);
            self::assertSame(1, $r['rede']['titularidade']['curriculares_elegiveis']);
            self::assertSame(1, $r['rede']['jornada']['integral_comprovado']);
            $restrito = $this->diagnostico(escolas: [self::ESCOLA_A1]);
            self::assertSame(0, $restrito['rede']['titularidade']['curriculares_elegiveis']);
            $json = json_encode($restrito, JSON_THROW_ON_ERROR);
            foreach ([$origem->id, $destino->id, $p->id, $destino->school_class_id, self::ESCOLA_A2] as $proibido) {
                self::assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_jornada_contrato_272_e_participacao_adicional_separada(): void
    {
        $this->tenant(function (): void {
            $this->vinculo($this->turma());
            $this->vinculo($this->turma(turno: 'Manhã', horario: '08:00-12:00'));
            $this->vinculo($this->turma(horario: null));
            $this->vinculo($this->turma(horario: '08:00-12:00'));
            $this->vinculo($this->turma(etapa: 69), etapa: 69);
            $this->vinculo($this->turma(etapa: null, tipo: 5), etapa: null, tipo: 5);
            $this->vinculo($this->turma(), alocar: false);
            $r = $this->diagnostico()['rede'];
            self::assertSame(5, $r['titularidade']['curriculares_elegiveis']);
            self::assertSame(1, $r['titularidade']['aee']);
            self::assertSame(1, $r['titularidade']['indeterminados']);
            self::assertSame(2, $r['jornada']['integral_comprovado']);
            self::assertSame(1, $r['jornada']['parcial_comprovado']);
            self::assertSame(1, $r['jornada']['inferido']);
            self::assertSame(1, $r['jornada']['divergente']);
            self::assertSame(1, $r['modalidades']['eja']);
            self::assertSame(1, $r['titularidade']['pendencias']['modalidade_sem_slot_legado']);
        });
    }

    public function test_corte_futuro_fora_do_ano_e_escola_externa(): void
    {
        $this->tenant(function (): void {
            foreach (['2027-07-16', '2027-01-31'] as $corte) {
                $r = $this->diagnostico($corte);
                self::assertFalse($r['disponivel']);
                self::assertNull($r['rede']);
                self::assertSame('corte_indisponivel', $r['motivo']);
            }
            $this->expectException(InvalidArgumentException::class);
            $this->diagnostico(escolas: [self::ESCOLA_B1]);
        });
    }

    public function test_chamadas_anuais_saem_agregadas_e_cobertura_le_apenas_o_corte(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $p = $this->vinculo($t);
            $j = $this->vinculo($t);
            $f = $this->vinculo($t);
            $datas = ['2027-07-02', '2027-07-05', '2027-07-06', '2027-07-07', '2027-07-08',
                '2027-07-09', '2027-07-12', '2027-07-13', '2027-07-14', '2027-07-15'];
            foreach ($datas as $data) {
                $this->chamada($t, $data, [$p->student_id => 'present', $j->student_id => 'justified', $f->student_id => 'absent']);
            }
            $db = DB::connection('tenant');
            $db->flushQueryLog();
            $db->enableQueryLog();
            try {
                $r = $this->diagnostico()['rede'];
                $consultas = collect($db->getQueryLog());
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }

            self::assertSame(10, $r['sugestao']['dias_letivos_com_sugestao_parcial_ou_total']);
            self::assertSame(10, $r['sugestao']['presencas_identificadas_pessoas_dia']);
            self::assertSame(3, $r['cobertura_no_corte']['com_marca']);
            self::assertSame(1, $r['cobertura_no_corte']['presentes_identificados']);
            self::assertCount(14, $consultas);

            // Reexecutar as duas leituras exatas, com os mesmos parâmetros,
            // em uma fotografia somente leitura da fixture imutável.
            $chamadas = $consultas->filter(fn (array $q): bool => str_contains($q['query'], 'attendance_marks'))->values();
            self::assertCount(2, $chamadas);
            $anual = $chamadas[0];
            $corte = $chamadas[1];
            self::assertStringContainsString('jsonb_to_recordset', $anual['query']);
            self::assertStringContainsString('s.attendance_date = CAST(? AS date)', $corte['query']);
            self::assertSame('2027-07-15', $corte['bindings'][1]);
            foreach (json_decode($anual['bindings'][0], true, flags: JSON_THROW_ON_ERROR) as $entrada) {
                self::assertSame(['turma', 'pessoa', 'etapa_legada', 'inicio', 'fim'], array_keys($entrada));
            }
            $db->transaction(function () use ($db, $anual, $corte, $datas): void {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $linhas = $db->select($anual['query'], $anual['bindings']);
                self::assertCount(count($datas), $linhas);
                self::assertLessThanOrEqual(2 * count($datas) * count(SchoolMeals::STAGES), count($linhas));
                self::assertLessThan(3 * count($datas), count($linhas));
                foreach ($linhas as $linha) {
                    self::assertSame('fundamental', $linha->etapa_legada);
                    self::assertSame(3, (int) $linha->pessoas_com_marca);
                    self::assertSame(1, (int) $linha->presentes);
                    self::assertSame(0, (int) $linha->pessoas_ambiguas);
                    self::assertSame(1, (int) $linha->teve_sessao);
                    self::assertSame(1, (int) $linha->teve_marca);
                    self::assertObjectNotHasProperty('pessoa', $linha);
                    self::assertObjectNotHasProperty('turma', $linha);
                }
                $linhas = $db->select($corte['query'], $corte['bindings']);
                self::assertCount(1, $linhas);
                self::assertSame(3, (int) $linhas[0]->com_marca);
                self::assertSame(1, (int) $linhas[0]->presentes);
                self::assertObjectNotHasProperty('pessoa', $linhas[0]);
            });
        });
    }

    public function test_consultas_fixas_somente_leitura_e_saida_sem_identificadores_ou_texto(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $v = $this->vinculo($t);
            $this->dia('2027-07-13', 'holiday');
            $this->chamada($t, '2027-07-15', [$v->student_id => 'present']);
            $db = DB::connection('tenant');
            $medir = function (int $n) use ($db, $v, $t): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $this->diagnostico();
                    self::assertTrue($r['uso_interno']);
                    self::assertTrue($r['exige_projecao_de_divulgacao']);
                    self::assertSame($n, $r['rede']['titularidade']['curriculares_elegiveis']);
                    self::assertNull($r['orientacao_alimentar']['quantidade_registros']);
                    $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                    foreach ([$v->id, $v->student_id, $t->id, 'Aluno fictício reservado', 'Descrição fictícia reservada', 'Observação fictícia reservada'] as $proibido) {
                        self::assertStringNotContainsString($proibido, $json);
                    }
                    $consultas = $db->getQueryLog();
                    self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $consultas[0]['query']);
                    self::assertCount(14, $consultas);
                    foreach (array_slice($consultas, 1) as $query) {
                        $sql = strtolower(ltrim($query['query']));
                        self::assertTrue(str_starts_with($sql, 'select') || str_starts_with($sql, 'with mapa as ('));
                        self::assertStringNotContainsString('student_health', $query['query']);
                        self::assertStringNotContainsString('student_special_education', $query['query']);
                    }

                    return count($consultas);
                } finally {
                    $db->disableQueryLog();
                    $db->flushQueryLog();
                }
            };
            $um = $medir(1);
            for ($i = 1; $i < 50; $i++) {
                $this->vinculo($t);
            }
            self::assertSame($um, $medir(50));
            self::assertSame(0, $db->transactionLevel());
            $db->transaction(function (): void {
                $this->expectException(LogicException::class);
                $this->diagnostico();
            });
        });
    }
}
