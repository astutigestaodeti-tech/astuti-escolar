<?php

namespace Tests\Feature\EducacaoEspecial;

use App\EducacaoEspecial\DiagnosticoEducacaoEspecial;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentSpecialEducation;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

final class DiagnosticoEducacaoEspecialTest extends TwoMunicipalityTestCase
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

    private function turma(string $escola = self::ESCOLA_A1, int $tipo = 6): SchoolClass
    {
        $t = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => 'Turma fictícia Monte Sereno '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $t->id, 'inep_stage_code' => $tipo === 5 ? null : 14, 'class_type' => $tipo,
        ]);

        return $t;
    }

    private function aluno(): Student
    {
        return Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício reservado '.Str::uuid()]);
    }

    private function vinculo(SchoolClass $t, ?Student $p = null, int $tipo = 6, string $inicio = '2027-02-01', ?string $fim = null, bool $alocar = true): StudentEnrollment
    {
        $p ??= $this->aluno();
        $e = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $t->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $p->id, 'school_class_id' => $t->id,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($e, $t, $tipo === 5 ? null : 14, $tipo, $inicio, $fim);
        }

        return $e;
    }

    private function cadastro(Student $p, array $dados = []): void
    {
        StudentSpecialEducation::query()->create([
            'student_id' => $p->id, 'conditions' => [], 'learning_disorders' => [],
            'exam_resources' => [], 'aee_activities' => [], 'updated_by' => $this->auditFixtureUser->id,
            ...$dados,
        ]);
    }

    private function diagnostico(string $corte = '2027-07-15', array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array
    {
        return app(DiagnosticoEducacaoEspecial::class)->para($escolas, $this->ano, $corte);
    }

    public function test_declarado_sem_aee_e_cadastro_vazio_nao_e_negativa(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $p = $this->aluno();
            $this->vinculo($t, $p);
            $this->cadastro($p, ['conditions' => ['tea'], 'aee_status' => 'participa', 'aee_school_id' => self::ESCOLA_A1]);
            $vazio = $this->aluno();
            $this->vinculo($t, $vazio);
            $this->cadastro($vazio);
            $this->vinculo($t);
            $r = $this->diagnostico()['rede'];
            self::assertSame(3, $r['universo']['elegiveis']);
            self::assertSame(1, $r['cadastro']['declarados']);
            self::assertSame(2, $r['cadastro']['sem_informacao']);
            self::assertSame(1, $r['cadastro']['pendencias']['cadastro_ausente']);
            self::assertSame(1, $r['cadastro']['pendencias']['registro_vazio_sem_negativa_confirmada']);
            self::assertSame(1, $r['comparacao_curricular']['publico_declarado_sem_oferta_comprovada']);
            self::assertSame(1, $r['comparacao_curricular']['participacao_declarada_sem_oferta_comprovada']);
            self::assertSame(1, $r['mapeamento']['pendencias']['registro_30_49_negativa_nao_comprovada']);
            self::assertSame(0, $r['oferta']['vinculos_tipo_5_comprovados']);
            self::assertSame(33.3, $r['cadastro']['cobertura_pct']);
        });
    }

    public function test_aee_sem_declaracao_e_oferta_em_outra_escola_autorizada(): void
    {
        $this->tenant(function (): void {
            $p = $this->aluno();
            $base = $this->vinculo($this->turma(), $p);
            $t = $this->turma(self::ESCOLA_A2, 5);
            $aee = $this->vinculo($t, $p, 5);
            $this->vinculo($t, tipo: 5);
            $r = $this->diagnostico();
            self::assertSame(3, $r['rede']['universo']['elegiveis']);
            self::assertSame(1, $r['rede']['universo']['curriculares']);
            self::assertSame(2, $r['rede']['oferta']['vinculos_tipo_5_comprovados']);
            self::assertSame(2, $r['escolas'][self::ESCOLA_A2]['oferta']['sem_publico_declarado']);
            self::assertSame(1, $r['escolas'][self::ESCOLA_A2]['oferta']['pendencias']['aee_sem_curricular_comprovado_no_escopo']);
            self::assertSame(2, $r['rede']['mapeamento']['pendencias']['registro_60_10_20_atividade_nao_comprovada']);
            self::assertSame(1, $r['escolas'][self::ESCOLA_A1]['comparacao_curricular']['oferta_comprovada_sem_publico_declarado']);
            self::assertNull($r['rede']['comparacao_curricular']['publico_declarado_com_oferta_comprovada']);
            $restrito = $this->diagnostico(escolas: [self::ESCOLA_A1]);
            self::assertSame(0, $restrito['rede']['oferta']['vinculos_tipo_5_comprovados']);
            self::assertSame(1, $restrito['rede']['comparacao_curricular']['publico_e_oferta_indeterminados']);
            $json = json_encode($restrito, JSON_THROW_ON_ERROR);
            foreach ([$base->id, $aee->id, $p->id, $t->id, self::ESCOLA_A2, 'Aluno fictício reservado'] as $proibido) {
                self::assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_transferencia_na_fronteira_sem_inventar_cadastro_historico(): void
    {
        $this->tenant(function (): void {
            $p = $this->aluno();
            $this->vinculo($this->turma(), $p, fim: '2027-07-01');
            $this->vinculo($this->turma(self::ESCOLA_A2), $p, inicio: '2027-07-01');
            $this->cadastro($p, ['conditions' => ['altas_habilidades']]);
            $antes = $this->diagnostico('2027-06-30');
            self::assertSame(1, $antes['escolas'][self::ESCOLA_A1]['universo']['curriculares']);
            self::assertSame(0, $antes['escolas'][self::ESCOLA_A2]['universo']['curriculares']);
            self::assertSame(1, $antes['rede']['fontes_temporais']['pendencias']['cadastro_registrado_ou_alterado_apos_corte']);
            self::assertSame('desconhecido', $antes['estado_vigencia_cadastro']);
            $depois = $this->diagnostico('2027-07-01');
            self::assertSame(0, $depois['escolas'][self::ESCOLA_A1]['universo']['curriculares']);
            self::assertSame(1, $depois['escolas'][self::ESCOLA_A2]['universo']['curriculares']);
            self::assertSame(1, $depois['rede']['cadastro']['declarados']);
            self::assertSame(1, $depois['rede']['fontes_temporais']['pendencias']['cadastro_sem_vigencia_historica']);
        });
    }

    public function test_mapeamento_v6_e_estrutura_invalida_sem_expor_valores(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $p = $this->aluno();
            $e = $this->vinculo($t, $p);
            $this->cadastro($p, ['conditions' => ['cegueira', 'texto fictício reservado']]);
            $q = $this->aluno();
            $this->vinculo($t, $q);
            $this->cadastro($q, ['conditions' => ['altas_habilidades'], 'exam_resources' => ['braille']]);
            $this->vinculo($t, alocar: false);
            $r = $this->diagnostico();
            self::assertSame(1, $r['rede']['cadastro']['inconsistentes']);
            self::assertSame(1, $r['rede']['mapeamento']['pendencias']['categoria_sem_mapeamento_estruturado_v6']);
            self::assertSame(1, $r['rede']['mapeamento']['pendencias']['registro_30_recurso_incompativel_v6_provisorio']);
            self::assertSame(1, $r['rede']['universo']['pendencias']['alocacao_ou_janela_nao_comprovada']);
            self::assertSame(2026, $r['ano_leiaute']);
            $json = json_encode($r, JSON_THROW_ON_ERROR);
            foreach ([$e->id, $p->id, $q->id, $t->id, 'cegueira', 'altas_habilidades', 'braille', 'texto fictício reservado'] as $proibido) {
                self::assertStringNotContainsString($proibido, $json);
            }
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

    public function test_consultas_fixas_e_transacao_somente_leitura(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $this->vinculo($t);
            $db = DB::connection('tenant');
            $medir = function (int $n) use ($db): int {
                $db->flushQueryLog();
                $db->enableQueryLog();
                try {
                    $r = $this->diagnostico();
                    self::assertTrue($r['uso_interno']);
                    self::assertTrue($r['exige_projecao_de_divulgacao']);
                    self::assertSame($n, $r['rede']['universo']['elegiveis']);
                    self::assertSame($n, $r['rede']['cadastro']['sem_informacao']);
                    $consultas = $db->getQueryLog();
                    self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $consultas[0]['query']);
                    self::assertCount(5, $consultas);
                    foreach (array_slice($consultas, 1) as $query) {
                        self::assertStringStartsWith('select', strtolower(ltrim($query['query'])));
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
