<?php

namespace Tests\Feature\BuscaAtiva;

use App\Attendance\AttendanceAlertPolicy;
use App\BuscaAtiva\DiagnosticoBuscaAtiva;
use App\Models\Tenant\ActiveSearchCase;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolCalendarDay;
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

final class DiagnosticoBuscaAtivaTest extends TwoMunicipalityTestCase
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

    private function turma(string $escola = self::ESCOLA_A1): SchoolClass
    {
        $t = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $this->ano->id,
            'name' => 'Turma fictícia Monte Sereno '.Str::uuid(), 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create(['school_class_id' => $t->id, 'inep_stage_code' => 14, 'class_type' => 6]);

        return $t;
    }

    private function vinculo(SchoolClass $t, ?Student $p = null, string $inicio = '2027-02-01', ?string $fim = null, bool $alocar = true): StudentEnrollment
    {
        $p ??= Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício reservado '.Str::uuid()]);
        $e = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $t->school_id, 'school_year_id' => $this->ano->id,
            'student_id' => $p->id, 'school_class_id' => $t->id,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $fim === null ? 'active' : 'transferred',
        ]);
        if ($alocar) {
            CensusAllocationFixture::add($e, $t, 14, 6, $inicio, $fim);
        }

        return $e;
    }

    private function caso(StudentEnrollment $e, ?string $escola = null): ActiveSearchCase
    {
        $c = new ActiveSearchCase([
            'id' => (string) Str::uuid(), 'enrollment_id' => $e->id, 'school_id' => $escola ?? $e->school_id,
            'school_year_id' => $this->ano->id, 'student_id' => $e->student_id,
            'status' => 'open', 'opened_at' => '2027-03-01 10:00:00',
            'updated_by' => $this->auditFixtureUser->id,
        ]);
        $c->timestamps = false;
        $c->created_at = Carbon::parse('2027-03-01 10:00:00');
        $c->updated_at = $c->created_at;
        $c->save();

        return $c;
    }

    private function documento(StudentEnrollment $e, ActiveSearchCase $c, bool $legal, ?string $envio = null): IssuedDocument
    {
        return IssuedDocument::query()->create([
            'id' => (string) Str::uuid(), 'kind' => 'active_search_referral',
            'student_id' => $e->student_id, 'school_id' => $e->school_id, 'enrollment_id' => $e->id,
            'active_search_case_id' => $c->id, 'referral_snapshot' => ['ficticio' => true],
            'verification_code' => $legal ? 'ABCDEFGHJK' : 'BCDEFGHJKL',
            'issued_by' => $this->auditFixtureUser->id, 'issued_at' => '2027-04-01 10:00:00',
            'snapshot_student_name' => 'Aluno fictício reservado', 'snapshot_school_name' => 'Escola fictícia',
            'snapshot_municipality_name' => 'Monte Sereno', 'snapshot_school_year' => 2027,
            'legal_trigger_key' => $legal ? 'ldb_12_viii' : null,
            'sent_on' => $envio, 'sent_by' => $envio === null ? null : $this->auditFixtureUser->id,
        ]);
    }

    private function diagnostico(string $corte = '2027-07-15', array $escolas = [self::ESCOLA_A1, self::ESCOLA_A2]): array
    {
        return app(DiagnosticoBuscaAtiva::class)->para($escolas, $this->ano, $corte);
    }

    public function test_transferencia_na_fronteira_e_caso_preservado_na_origem(): void
    {
        $this->tenant(function (): void {
            $p = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício reservado']);
            $origem = $this->vinculo($this->turma(), $p, fim: '2027-07-01');
            $destino = $this->vinculo($this->turma(self::ESCOLA_A2), $p, inicio: '2027-07-01');
            $c = $this->caso($origem);
            $antes = $this->diagnostico('2027-06-30');
            self::assertSame(1, $antes['escolas'][self::ESCOLA_A1]['cobertura']['elegiveis']);
            self::assertSame(1, $antes['escolas'][self::ESCOLA_A1]['titularidade']['titularidade_comprovada']);
            $depois = $this->diagnostico('2027-07-01');
            self::assertSame(0, $depois['escolas'][self::ESCOLA_A1]['cobertura']['elegiveis']);
            self::assertSame(1, $depois['escolas'][self::ESCOLA_A2]['cobertura']['elegiveis']);
            self::assertSame(1, $depois['rede']['cobertura']['elegiveis']);
            self::assertSame(1, $depois['escolas'][self::ESCOLA_A1]['titularidade']['pendencias']['outro_vinculo_vigente_no_corte']);
            self::assertSame(0, $depois['escolas'][self::ESCOLA_A2]['titularidade']['abertos_ou_encaminhados']);
            $restrito = $this->diagnostico(escolas: [self::ESCOLA_A1]);
            self::assertSame(1, $restrito['rede']['titularidade']['pendentes']);
            self::assertArrayNotHasKey(self::ESCOLA_A2, $restrito['escolas']);
            $json = json_encode($restrito, JSON_THROW_ON_ERROR);
            foreach ([$p->id, $origem->id, $destino->id, $c->id, self::ESCOLA_A2, 'Aluno fictício reservado'] as $proibido) {
                self::assertStringNotContainsString($proibido, $json);
            }
        });
    }

    public function test_caso_de_outra_escola_nao_entra_e_escopo_incoerente_e_pendencia(): void
    {
        $this->tenant(function (): void {
            $externo = $this->vinculo($this->turma(self::ESCOLA_A2));
            $this->caso($externo);
            $incoerente = $this->vinculo($this->turma(self::ESCOLA_A2));
            $this->caso($incoerente, self::ESCOLA_A1);
            $r = $this->diagnostico(escolas: [self::ESCOLA_A1])['rede']['titularidade'];
            self::assertSame(1, $r['abertos_ou_encaminhados']);
            self::assertSame(1, $r['pendencias']['escopo_do_caso_divergente']);
            self::assertSame(0, $r['titularidade_comprovada']);
        });
    }

    public function test_documento_sem_recibo_envio_e_trilha_eca_distintos(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $e = $this->vinculo($t);
            $c = $this->caso($e);
            $doc = $this->documento($e, $c, true, '2027-04-10');
            $this->documento($e, $c, false);
            $antes = $this->diagnostico('2027-04-05')['rede']['documentos'];
            self::assertSame(1, $antes['sem_envio_registrado']);
            self::assertSame(1, $antes['sem_trilha_de_entrega']);
            $r = $this->diagnostico()['rede']['documentos'];
            self::assertSame(2, $r['emitidos_nao_revogados']);
            self::assertSame(1, $r['sem_recibo_registrado']);
            self::assertSame(1, $r['pendencias']['recibo_nao_comprovado_no_corte']);
            self::assertSame(1, $r['pendencias']['eca_sem_trilha_de_entrega_no_legado']);
            self::assertStringNotContainsString($doc->id, json_encode($r, JSON_THROW_ON_ERROR));
        });
    }

    public function test_divergencia_de_regras_e_ausencia_de_triagem_explicitas(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $e = $this->vinculo($t);
            $this->vinculo($t);
            $this->vinculo($t, alocar: false);
            foreach (['2027-07-01', '2027-07-02', '2027-07-05', '2027-07-06', '2027-07-07', '2027-07-08', '2027-07-09', '2027-07-12', '2027-07-13', '2027-07-14', '2027-07-15', '2027-06-30'] as $i => $data) {
                $sessao = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $t->id, 'attendance_date' => $data,
                    'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                ]);
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $sessao->id, 'student_id' => $e->student_id,
                    'status' => in_array($i, [8, 9, 10], true) ? 'absent' : 'present', 'observation' => 'Texto reservado fictício',
                ]);
            }
            // 8/11 no mês (<75) faria ambas sinalizarem. Retirar uma
            // falta do mês não mudaria a sequência; acrescentar presença
            // em junho não mudaria o mês. Usar política atual de 70%.
            app(AttendanceAlertPolicy::class)->append($this->ano, 'fundamental', [
                'dias' => 5, 'frequencia' => 70, 'percentual_legal' => 30,
            ], $this->auditFixtureUser->id);
            $r = $this->diagnostico()['rede'];
            self::assertSame(2, $r['cobertura']['elegiveis']);
            self::assertSame(1, $r['cobertura']['com_triagem_comparavel']);
            self::assertSame(1, $r['cobertura']['sem_triagem_comparavel']);
            self::assertSame(1, $r['cobertura']['pendencias']['alocacao_ou_janela_nao_comprovada']);
            self::assertSame(1, $r['triagens']['somente_legada']);
            self::assertSame(1, $r['triagens']['divergentes']);
            self::assertSame(1, $r['triagens']['indeterminadas']);
            self::assertNull($this->diagnostico(escolas: [self::ESCOLA_A2])['rede']['triagens']['divergentes']);
            self::assertStringNotContainsString('Texto reservado fictício', json_encode($r, JSON_THROW_ON_ERROR));
        });
    }

    public function test_corte_futuro_indisponivel_e_escola_externa_rejeitada(): void
    {
        $this->tenant(function (): void {
            $r = $this->diagnostico('2027-07-16');
            self::assertFalse($r['disponivel']);
            self::assertNull($r['rede']);
            self::assertSame('corte_indisponivel', $r['motivo']);
            $this->expectException(InvalidArgumentException::class);
            $this->diagnostico(escolas: [self::ESCOLA_B1]);
        });
    }

    public function test_agregado_por_vinculo_justificada_interrompe_e_dia_sem_marca_nao_interrompe(): void
    {
        $this->tenant(function (): void {
            $t = $this->turma();
            $v = $this->vinculo($t, inicio: '2027-07-01');
            $semMarca = $this->vinculo($t, inicio: '2027-07-01');
            $outra = $this->turma();
            $this->vinculo($t, alocar: false);
            // A marca de 30/06, antes do ingresso, e a de outra turma
            // contam só no legado. J em 06/07 interrompe as faltas;
            // 08/07 sem marca e o feriado de 12/07 não as interrompem.
            $marcas = [
                [$t, '2027-06-30', 'present'],
                [$t, '2027-07-01', 'present'],
                [$t, '2027-07-05', 'absent'],
                [$t, '2027-07-06', 'justified'],
                [$t, '2027-07-07', 'absent'],
                [$t, '2027-07-09', 'absent'],
                [$t, '2027-07-12', 'present'],
                [$outra, '2027-07-09', 'present'],
            ];
            foreach ($marcas as [$turma, $dia, $status]) {
                $sessao = AttendanceSession::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $turma->id, 'attendance_date' => $dia,
                    'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
                ]);
                AttendanceMark::query()->create([
                    'id' => (string) Str::uuid(), 'attendance_session_id' => $sessao->id, 'student_id' => $v->student_id,
                    'status' => $status, 'observation' => 'Texto reservado fictício',
                ]);
            }
            foreach ([[null, 'holiday'], [self::ESCOLA_A1, 'extra_school_day']] as [$escola, $tipo]) {
                SchoolCalendarDay::query()->create([
                    'id' => (string) Str::uuid(), 'school_year_id' => $this->ano->id, 'school_id' => $escola,
                    'date' => '2027-07-12', 'kind' => $tipo, 'description' => 'Calendário fictício reservado',
                ]);
            }
            // Isolar a sequência da regra percentual: 1/5 é maior
            // que 1%, e três faltas antes/depois de J não são consecutivas.
            app(AttendanceAlertPolicy::class)->append($this->ano, 'fundamental', [
                'dias' => 3, 'frequencia' => 1, 'percentual_legal' => 30,
            ], $this->auditFixtureUser->id);
            $db = DB::connection('tenant');
            $db->flushQueryLog();
            $db->enableQueryLog();
            try {
                $r = $this->diagnostico('2027-07-12')['rede'];
                $consultas = collect($db->getQueryLog());
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            self::assertSame(2, $r['cobertura']['elegiveis']);
            self::assertSame(1, $r['cobertura']['com_triagem_comparavel']);
            self::assertSame(1, $r['cobertura']['sem_triagem_comparavel']);
            self::assertSame(1, $r['triagens']['somente_legada']);
            self::assertSame(2, $r['cobertura']['pendencias']['dias_sem_marca_na_triagem_atual']);
            self::assertStringNotContainsString('Texto reservado fictício', json_encode($r, JSON_THROW_ON_ERROR));
            self::assertCount(9, $consultas);
            $consultasMarcas = $consultas->filter(fn (array $q): bool => str_contains($q['query'], 'attendance_marks'))->values();
            self::assertCount(1, $consultasMarcas);
            $consulta = $consultasMarcas[0];
            self::assertStringContainsString('jsonb_to_recordset', $consulta['query']);
            self::assertStringContainsString('generate_series', $consulta['query']);
            foreach (json_decode($consulta['bindings'][0], true, flags: JSON_THROW_ON_ERROR) as $entrada) {
                self::assertSame(['vinculo', 'escola', 'pessoa', 'turma', 'inicio', 'modalidade'], array_keys($entrada));
            }
            $db->transaction(function () use ($db, $consulta, $v, $semMarca): void {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $linhas = $db->select($consulta['query'], $consulta['bindings']);
                self::assertCount(2, $linhas);
                $agregados = collect($linhas)->keyBy('vinculo');
                self::assertCount(2, $agregados);
                $m = $agregados[$v->id];
                self::assertSame(0, (int) $m->legado_sequencia);
                self::assertSame(4, (int) $m->legado_p_ano);
                self::assertSame(7, (int) $m->legado_pf_ano);
                self::assertSame(3, (int) $m->legado_p_mes);
                self::assertSame(6, (int) $m->legado_pf_mes);
                self::assertSame(2, (int) $m->atual_sequencia);
                self::assertSame(1, (int) $m->atual_p_mes);
                self::assertSame(5, (int) $m->atual_pfj_mes);
                self::assertSame(7, (int) $m->dias_esperados);
                self::assertSame(5, (int) $m->dias_com_marca);
                self::assertSame(0, (int) $m->dias_com_marcas_concorrentes);
                self::assertSame(0, (int) $m->marcas_nao_reconhecidas);
                self::assertSame(1, (int) $m->calendario_explicito);
                self::assertSame(0, (int) $agregados[$semMarca->id]->dias_com_marca);
                self::assertSame(7, (int) $agregados[$semMarca->id]->dias_esperados);
                foreach ($linhas as $linha) {
                    self::assertObjectNotHasProperty('pessoa', $linha);
                    self::assertObjectNotHasProperty('turma', $linha);
                    self::assertObjectNotHasProperty('status', $linha);
                }
            });
            // Com limiar de duas faltas, 07 e 09/07 sinalizam mesmo
            // sem marca em 08/07. O feriado também não reinicia a série.
            app(AttendanceAlertPolicy::class)->append($this->ano, 'fundamental', [
                'dias' => 2, 'frequencia' => 1, 'percentual_legal' => 30,
            ], $this->auditFixtureUser->id);
            self::assertSame(1, $this->diagnostico('2027-07-12')['rede']['triagens']['ambas_sinalizam']);
        });
    }

    public function test_consultas_fixas_sem_escrita_e_rejeita_transacao_aninhada(): void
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
                    self::assertSame($n, $r['rede']['cobertura']['elegiveis']);
                    self::assertSame($n, $r['rede']['cobertura']['sem_triagem_comparavel']);
                    $consultas = $db->getQueryLog();
                    self::assertSame('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $consultas[0]['query']);
                    self::assertCount(9, $consultas);
                    foreach (array_slice($consultas, 1) as $query) {
                        $sql = strtolower(ltrim($query['query']));
                        self::assertTrue(str_starts_with($sql, 'select') || str_starts_with($sql, 'with mapa as materialized ('));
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
