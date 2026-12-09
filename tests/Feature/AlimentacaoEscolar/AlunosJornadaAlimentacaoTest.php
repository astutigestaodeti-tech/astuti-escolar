<?php

namespace Tests\Feature\AlimentacaoEscolar;

use App\Academics\AdditionalParticipationService;
use App\AlimentacaoEscolar\AtribuicaoNutricionistaService;
use App\AlimentacaoEscolar\DiagnosticoAlimentacao;
use App\AlimentacaoEscolar\ExecucaoRefeicoesService;
use App\Models\Platform\Membership;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\SchoolCalendarDay;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\TempoIntegral\HistoricoJornadaService;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\CardapioVersionadoTelasFixtures;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\ConfirmacaoPnaeFixtures;
use Tests\Support\ExecucaoRefeicoesTelasFixtures;
use Tests\Support\TwoMunicipalityTestCase;

final class AlunosJornadaAlimentacaoTest extends TwoMunicipalityTestCase
{
    use CardapioVersionadoTelasFixtures;
    use ConfirmacaoPnaeFixtures;
    use ExecucaoRefeicoesTelasFixtures;

    public function test_fotografia_jornada_versionada_cobertura_aee_e_telas_protegidas(): void
    {
        $rt = $this->contaConfirmacao();
        $qt = $this->contaConfirmacao();
        $infant = $this->contaConfirmacao();
        $director = $this->contaConfirmacao('school_director', [self::ESCOLA_A1]);
        $kitchen = $this->contaConfirmacao(Membership::SCHOOL_KITCHEN, [self::ESCOLA_A1]);
        try {
            [$year] = $this->prepararExecucaoTela($rt, $qt);
            [$first, $name] = $this->tenantCardapio(function (Connection $db) use ($year, $qt, $infant): array {
                $assignment = $db->table(AtribuicaoNutricionistaService::TABLE)->where('user_id', $qt->id)->sole();
                $db->table(AtribuicaoNutricionistaService::SCHOOLS)->insert(['assignment_id' => $assignment->id, 'school_id' => self::ESCOLA_A1]);
                $infantId = Str::uuid()->toString();
                $db->table(AtribuicaoNutricionistaService::TABLE)->insert([
                    'id' => $infantId, 'user_id' => $infant->id, 'assignment_type' => 3,
                    'crn_region' => 8, 'crn_number' => 'FICTICIO-INFANTIL', 'credential_number' => 'DOC-FICTICIO-INFANTIL',
                    'credential_valid_until' => '2027-12-31', 'designation_reference' => 'Designação fictícia',
                    'direct_individual_employment' => false, 'valid_from' => '2027-03-01', 'recorded_by' => $this->auditFixtureUser->id,
                ]);
                $db->table(AtribuicaoNutricionistaService::SCHOOLS)->insert(['assignment_id' => $infantId, 'school_id' => self::ESCOLA_A1]);
                foreach ([1 => 2, 2 => 8, 69 => 10] as $stage => $count) {
                    $this->grupo($db, $year, self::ESCOLA_A1, $stage, $count, 240);
                }
                [, $entries] = $this->grupo($db, $year, self::ESCOLA_A1, 14, 6, 240);
                [$integral] = $this->grupo($db, $year, self::ESCOLA_A1, 14, 7, 420);
                $this->grupo($db, $year, self::ESCOLA_A1, 14, 5, null);
                [$final, $finalEntries] = $this->grupo($db, $year, self::ESCOLA_A1, 19, 12, 240);
                $this->grupo($db, $year, self::ESCOLA_A2, 14, 3, 240);
                // A revisão histórica começa no dia seguinte. O corte
                // de 01/03 não pode herdar a nova jornada.
                $db->table(HistoricoJornadaService::VERSIONS)->where('school_class_id', $integral->id)->update(['valid_until' => '2027-03-02']);
                $this->horario($db, $integral, 240, '2027-03-02', 'revisao');
                SchoolCalendarDay::query()->create([
                    'id' => Str::uuid()->toString(), 'school_year_id' => $year, 'school_id' => null,
                    'date' => '2027-03-01', 'kind' => 'event', 'description' => 'Calendário fictício',
                ]);
                $session = AttendanceSession::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $final->id, 'attendance_date' => '2027-03-01',
                    'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
                ]);
                foreach (array_slice($finalEntries, 0, 6) as $entry) {
                    AttendanceMark::query()->create([
                        'id' => Str::uuid()->toString(), 'attendance_session_id' => $session->id, 'student_id' => $entry->student_id, 'status' => 'absent',
                    ]);
                }
                // Marca concorrente de um aluno em outra turma: não
                // é marca admissível da matrícula curricular.
                $otherSession = AttendanceSession::query()->create([
                    'id' => Str::uuid()->toString(), 'school_class_id' => $integral->id, 'attendance_date' => '2027-03-01',
                    'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
                ]);
                AttendanceMark::query()->create([
                    'id' => Str::uuid()->toString(), 'attendance_session_id' => $otherSession->id,
                    'student_id' => $finalEntries[0]->student_id, 'status' => 'present',
                ]);
                // Duas turmas AEE ofertadas na outra unidade: seis
                // pessoas distintas, não sete e não novas matrículas.
                $classes = [$this->turma($year, self::ESCOLA_A2), $this->turma($year, self::ESCOLA_A2)];
                foreach ($entries as $entry) {
                    $this->participacao($db, $entry, $classes[0]);
                }
                $this->participacao($db, $entries[0], $classes[1]);
                $db->table(AdditionalParticipationService::TABLE)->where('school_class_id', $classes[1]->id)->update(['valid_until' => '2027-03-02']);

                return [$entries[0], 'Aluno fictício N04'];
            });
            $raw = $this->fotografia($year, '2027-03-01');
            $this->assertSame(['total' => 18, 'parcial' => 6, 'integral' => 7, 'indeterminada' => 5, 'com_marca' => null, 'sem_marca' => null], $raw[self::ESCOLA_A1][3]);
            $this->assertSame(5, $raw[self::ESCOLA_A1][4]['com_marca']);
            $this->assertSame(7, $raw[self::ESCOLA_A1][4]['sem_marca']);
            $this->assertSame(6, $raw[self::ESCOLA_A2][6]['total']);
            $this->assertSame(6, $raw[self::ESCOLA_A2][6]['parcial']);
            $this->assertNull($raw[self::ESCOLA_A2][6]['com_marca']);
            $this->assertNull($raw[self::ESCOLA_A1][6]['total']);

            $this->entrarCardapio($director);
            $url = $this->urlExecucaoEscola().'?ano=2027&data=2027-03-01&categoria=3';
            $local = $this->get($url)->assertOk()->assertSee('Alunos esperados:')->assertSee('Jornada integral comprovada')
                ->assertSee('Cobertura de chamadas no corte:')->assertDontSee($name)->assertDontSee($first->id)->assertDontSee($first->student_id);
            $masked = $local->viewData('alunosJornada')[self::ESCOLA_A1][3];
            $this->assertSame(18, $masked['total']['valor']);
            $this->assertSame(7, $masked['integral']['valor']);
            $this->assertNull($local->viewData('execution')['alunos_esperados']);
            $this->assertStringContainsString('no-store', (string) $local->headers->get('Cache-Control'));
            $this->get($url.'&imprimir=1')->assertOk()->assertSee('Jornada integral comprovada')->assertDontSee($name);
            $this->get($this->urlExecucaoEscola(self::ESCOLA_A2))->assertForbidden();
            $this->entrarCardapio($kitchen);
            $this->assertSame($masked, $this->get($url)->assertOk()->viewData('alunosJornada')[self::ESCOLA_A1][3]);
            $this->get($this->urlExecucaoRede())->assertForbidden();

            $this->travel(31)->seconds();
            $this->entrarCardapio($rt);
            $network = $this->get($this->urlExecucaoRede())->assertOk()->assertSee('Porções e cobertura dos registros de refeições')
                ->assertDontSee($name)->assertDontSee($first->id)->assertDontSee($first->student_id);
            $protected = $network->viewData('alunosJornada');
            $this->assertSame($masked, $protected[self::ESCOLA_A1][3]);
            $this->assertSame(6, $protected[self::ESCOLA_A2][6]['total']['valor']);
            $this->assertNull($protected[self::ESCOLA_A1][1]['total']['valor']);
            $this->assertSame($protected[self::ESCOLA_A1], $this->get($this->urlExecucaoRede().'?escola='.self::ESCOLA_A1)->assertOk()->viewData('alunosJornada')[self::ESCOLA_A1]);
            $this->entrarCardapio($qt);
            $restricted = $this->get($this->urlExecucaoRede())->assertOk()->viewData('alunosJornada');
            $this->assertSame([self::ESCOLA_A1], array_keys($restricted));
            $this->assertSame($masked, $restricted[self::ESCOLA_A1][3]);
            $this->get($this->urlExecucaoRede().'?escola='.self::ESCOLA_A2)->assertForbidden();
            $this->entrarCardapio($infant);
            $infantView = $this->get($this->urlExecucaoRede())->assertOk()->assertDontSee('Ensino fundamental - anos iniciais');
            $this->assertSame([1, 2], array_keys($infantView->viewData('alunosJornada')[self::ESCOLA_A1]));
            $this->assertSame($protected[self::ESCOLA_A1][1], $infantView->viewData('alunosJornada')[self::ESCOLA_A1][1]);
            $this->travel(1)->days();
            $this->entrarCardapio($qt);
            $next = $this->fotografia($year, '2027-03-02');
            $this->assertSame(13, $next[self::ESCOLA_A1][3]['parcial']);
            $this->assertSame(0, $next[self::ESCOLA_A1][3]['integral']);
            $this->assertSame(6, $next[self::ESCOLA_A2][6]['total']);
            $future = $this->fotografia($year, '2027-03-03');
            $this->assertNull($future[self::ESCOLA_A1][3]['total']);
            $this->tenantCardapio(function (Connection $db) use ($first): void {
                $logs = $db->table('audit_logs')->where('action', ExecucaoRefeicoesService::AUDIT_TYPE.'.expected_students_viewed')->get();
                $this->assertNotEmpty($logs);
                foreach ($logs as $log) {
                    $this->assertStringNotContainsString($first->student_id, $log->after);
                    $this->assertStringNotContainsString('integral', $log->after);
                    $this->assertStringNotContainsString('parcial', $log->after);
                }
            });
        } finally {
            $this->limparN04();
        }
    }

    public function test_fronteira_sem_elo_nao_comprova_alunos_e_com_elo_pertence_ao_destino(): void
    {
        $rt = $this->contaConfirmacao();
        try {
            [$year] = $this->prepararExecucaoTela($rt);
            [$origem, $destino] = $this->tenantCardapio(function (Connection $db) use ($year): array {
                $a = $this->turma($year, self::ESCOLA_A1);
                $b = $this->turma($year, self::ESCOLA_A2);
                $p = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno fictício fronteira']);
                $origem = $this->matricula($p, $b, '2027-02-01', '2027-03-01');
                $destino = $this->matricula($p, $a, '2027-03-01');
                CensusAllocationFixture::add($origem, $b, 14, inicio: '2027-02-01', fim: '2027-03-01');
                CensusAllocationFixture::add($destino, $a, 14, inicio: '2027-03-01');
                $this->horario($db, $a, 240, '2027-02-01');

                return [$origem, $destino];
            });
            $r = $this->fotografia($year, '2027-03-01');
            $this->assertNull($r[self::ESCOLA_A1][3]['total']);
            $this->tenantCardapio(fn (Connection $db) => $db->table('enrollment_transfer_links')->insert([
                'source_enrollment_id' => $origem->id, 'destination_enrollment_id' => $destino->id, 'transfer_date' => '2027-03-01',
            ]));
            $r = $this->fotografia($year, '2027-03-01');
            $this->assertSame(1, $r[self::ESCOLA_A1][3]['total']);
            $this->assertNull($r[self::ESCOLA_A2][3]['total']);
            $this->assertNull($r[self::ESCOLA_A1][3]['com_marca']);
        } finally {
            $this->limparN04();
        }
    }

    private function fotografia(string $year, string $day): array
    {
        return $this->tenantCardapio(fn (Connection $db): array => $db->transaction(function () use ($db, $year, $day): array {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return app(DiagnosticoAlimentacao::class)->alunosJornadaNoRetrato([self::ESCOLA_A1, self::ESCOLA_A2], SchoolYear::query()->findOrFail($year), $day);
        }));
    }

    private function turma(string $year, string $school): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => Str::uuid()->toString(), 'school_id' => $school, 'school_year_id' => $year,
            'name' => 'Creche fictícia '.Str::random(8), 'stage' => 'Educação Infantil', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
    }

    private function matricula(Student $p, SchoolClass $class, string $start, ?string $end = null): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => Str::uuid()->toString(), 'student_id' => $p->id, 'school_id' => $class->school_id, 'school_year_id' => $class->school_year_id,
            'school_class_id' => $class->id, 'status' => $end === null ? 'active' : 'transferred', 'started_at' => $start, 'ended_at' => $end,
        ]);
    }

    private function grupo(Connection $db, string $year, string $school, int $stage, int $count, ?int $minutes): array
    {
        $class = $this->turma($year, $school);
        if ($minutes !== null) {
            $this->horario($db, $class, $minutes, '2027-02-01');
        }
        $entries = [];
        for ($i = 0; $i < $count; $i++) {
            $p = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno fictício N04']);
            $entry = $this->matricula($p, $class, '2027-02-01');
            CensusAllocationFixture::add($entry, $class, $stage, inicio: '2027-02-01');
            $entries[] = $entry;
        }

        return [$class, $entries];
    }

    private function horario(Connection $db, SchoolClass $class, int $minutes, string $start, string $reason = 'registro'): void
    {
        $db->transaction(function () use ($db, $class, $minutes, $start, $reason): void {
            $id = Str::uuid()->toString();
            $db->table(HistoricoJornadaService::VERSIONS)->insert([
                'id' => $id, 'school_class_id' => $class->id, 'school_id' => $class->school_id, 'school_year_id' => $class->school_year_id,
                'mediation' => 1, 'alternance' => false, 'valid_from' => $start, 'recorded_by' => $this->auditFixtureUser->id,
                'recorded_at' => now(), 'reason' => $reason,
            ]);
            $db->table(HistoricoJornadaService::INTERVALS)->insert([
                'version_id' => $id, 'school_class_id' => $class->id, 'weekday' => 1, 'start_minute' => 480, 'end_minute' => 480 + $minutes,
            ]);
        });
    }

    private function participacao(Connection $db, StudentEnrollment $entry, SchoolClass $offering): void
    {
        $db->table(AdditionalParticipationService::TABLE)->insert([
            'id' => Str::uuid()->toString(), 'enrollment_id' => $entry->id, 'school_id' => $entry->school_id,
            'offering_school_id' => $offering->school_id, 'school_year_id' => $entry->school_year_id,
            'school_class_id' => $offering->id, 'class_type' => 5, 'valid_from' => '2027-02-01',
            'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now(),
        ]);
    }

    private function limparN04(): void
    {
        try {
            $this->tenantCardapio(function (Connection $db): void {
                $this->assertMatchesRegularExpression('/_test$/D', $db->getDatabaseName());
                $db->statement('TRUNCATE TABLE school_class_schedule_intervals, school_class_schedule_versions, enrollment_additional_participations');
            });
        } finally {
            $this->limparExecucaoTela();
        }
    }
}
