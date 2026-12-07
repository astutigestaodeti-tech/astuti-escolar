<?php

namespace Tests\Feature\Census;

use App\Academics\CensusAgeGradeUniverse;
use App\Educacenso\ConferenciaDeAlunos;
use App\Educacenso\ConferenciaDeServidores;
use App\Educacenso\ConferenciaDeTurmas;
use App\Educacenso\MontagemDaEscola;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCensus;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\TwoMunicipalityTestCase;

class RecorteTemporalEducacensoTest extends TwoMunicipalityTestCase
{
    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function turma(SchoolYear $ano, string $escola, string $nome, int $etapa): SchoolClass
    {
        $turma = SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $ano->id,
            'name' => $nome, 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
        ]);
        SchoolClassCensus::query()->create([
            'school_class_id' => $turma->id, 'inep_stage_code' => $etapa, 'class_type' => 6, 'mediation' => 1,
            'schedule_monday' => '07:00-11:00', 'differentiated_location' => 0, 'special_class' => false,
            'organization' => 1, 'alternance' => false, 'curricular_areas' => [3, 5], 'bilingual_deaf' => false,
        ]);

        return $turma;
    }

    private function aluno(string $nome): Student
    {
        return Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $nome.' Fictício',
            'birth_date' => '2018-03-01', 'sex' => 'male', 'race_color' => 'parda', 'nationality' => 'brasileira']);
    }

    private function matricula(Student $aluno, SchoolClass $turma, ?string $inicio = '2026-02-01',
        ?string $fim = null, string $status = 'active', ?int $individual = null): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $turma->school_id,
            'school_year_id' => $turma->school_year_id, 'school_class_id' => $turma->id,
            'started_at' => $inicio, 'ended_at' => $fim, 'status' => $status, 'inep_stage_code' => $individual,
        ]);
    }

    private function docente(SchoolClass $turma, string $nome, string $inicio, ?string $fim = null): StaffMember
    {
        $docente = StaffMember::query()->create(['id' => (string) Str::uuid(), 'school_id' => $turma->school_id,
            'full_name' => $nome.' Fictício', 'role' => 'teacher', 'status' => 'active']);
        ClassTeacherAssignment::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $turma->id,
            'staff_member_id' => $docente->id, 'starts_on' => $inicio, 'ends_on' => $fim, 'subject' => 'Polivalente']);

        return $docente;
    }

    public function test_vinculos_na_data_do_censo_e_contagens_coincidem_sem_fallback(): void
    {
        $this->travelTo(Carbon::parse('2026-02-01 10:00:00'));
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $ano = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2026,
                'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active']);
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2] as $escola) {
                SchoolCensus::query()->create(['school_id' => $escola, 'operating_status' => 1, 'administrative_dependency' => 3]);
            }
            $a = $this->turma($ano, self::ESCOLA_A1, 'Origem', 14);
            $b = $this->turma($ano, self::ESCOLA_A1, 'Multi', 22);
            $c = $this->turma($ano, self::ESCOLA_A2, 'Destino', 15);
            $data = CensusAgeGradeUniverse::dataReferenciaCenso($ano->year)->toDateString();
            $this->assertSame('2026-05-27', $data);

            $transferido = $this->aluno('Transferido depois');
            $origem = $this->matricula($transferido, $a, fim: '2026-06-01', status: 'transferred');
            CensusAllocationFixture::add($origem, $a, 14, inicio: '2026-02-01', fim: '2026-06-01');
            $destino = $this->matricula($transferido, $c, inicio: '2026-06-01');
            CensusAllocationFixture::add($destino, $c, 15, inicio: '2026-06-01');

            $antes = $this->matricula($this->aluno('Troca antes'), $b, individual: 15);
            CensusAllocationFixture::add($antes, $a, 14, inicio: '2026-02-01', fim: '2026-05-20');
            CensusAllocationFixture::add($antes, $b, 22, inicio: '2026-05-20', individual: 15);
            $depois = $this->matricula($this->aluno('Troca depois'), $b, individual: 16);
            CensusAllocationFixture::add($depois, $a, 14, inicio: '2026-02-01', fim: '2026-06-01');
            CensusAllocationFixture::add($depois, $b, 22, inicio: '2026-06-01', individual: 16);

            $ingresso = $this->matricula($this->aluno('Ingresso depois'), $a, inicio: '2026-05-28');
            CensusAllocationFixture::add($ingresso, $a, 14, inicio: '2026-05-28');
            $saida = $this->matricula($this->aluno('Saída antes'), $a, fim: '2026-05-26', status: 'left_network');
            CensusAllocationFixture::add($saida, $a, 14, inicio: '2026-02-01', fim: '2026-05-26');
            $saidaNoDia = $this->matricula($this->aluno('Saída no dia'), $a, fim: $data, status: 'left_network');
            CensusAllocationFixture::add($saidaNoDia, $a, 14, inicio: '2026-02-01', fim: $data);

            $vazia = $this->matricula($this->aluno('Vigência vazia'), $b, individual: 16);
            CensusAllocationFixture::add($vazia, $a, 14, inicio: '2026-02-01', fim: $data);
            CensusAllocationFixture::add($vazia, $a, 14, inicio: $data, fim: $data);
            CensusAllocationFixture::add($vazia, $b, 22, inicio: $data, individual: 16);
            $sem = $this->matricula($this->aluno('Sem prova'), $a);
            $semTurma = $this->matricula($this->aluno('Alocação sem turma'), $a);
            CensusAllocationFixture::add($semTurma, null, null, null, inicio: '2026-02-01');
            $semInicio = $this->matricula($this->aluno('Sem início'), $a, inicio: null);
            CensusAllocationFixture::add($semInicio, $a, 14, inicio: '2026-02-01');

            $expirado = $this->docente($a, 'Docente encerrado', '2026-02-01', '2026-05-26');
            $vigente = $this->docente($a, 'Docente vigente no dia', '2026-02-01', $data);
            $posterior = $this->docente($b, 'Docente posterior', '2026-05-28');
            $outro = $this->docente($b, 'Docente vigente', '2026-02-01');
            $gestor = StaffMember::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                'full_name' => 'Gestor Fictício', 'role' => 'director', 'status' => 'active']);

            $this->travelTo(Carbon::parse('2026-06-15 10:00:00'));
            // O código cadastral atual da turma diverge do fato histórico.
            SchoolClassCensus::query()->findOrFail($b->id)->update(['inep_stage_code' => 19]);
            $nova = $this->turma($ano, self::ESCOLA_A1, 'Criada após a referência', 15);
            $rede = School::query()->whereIn('id', [self::ESCOLA_A1, self::ESCOLA_A2])->get();
            $alunos = app(ConferenciaDeAlunos::class)->para($rede, $ano, $data);
            $turmas = app(ConferenciaDeTurmas::class)->para($rede, $ano, $data);
            $staff = app(ConferenciaDeServidores::class)->para($rede, $ano, $data);

            $linhas = collect($alunos->get(self::ESCOLA_A1))->keyBy(fn ($linha) => $linha['matricula']->id);
            $this->assertCount(7, $linhas);
            $this->assertEmpty($alunos->get(self::ESCOLA_A2, []));
            foreach ([$origem, $depois] as $m) {
                $this->assertSame($a->id, $linhas[$m->id]['matricula']->school_class_id);
                $this->assertSame(SchoolClassCensus::query()->findOrFail($a->id)->census_code, $linhas[$m->id]['r60']->valores[5]);
            }
            foreach ([[$antes, '15'], [$vazia, '16']] as [$m, $etapa]) {
                $this->assertSame($b->id, $linhas[$m->id]['matricula']->school_class_id);
                $this->assertSame($etapa, $linhas[$m->id]['r60']->valores[8]);
            }
            foreach ([$sem, $semTurma, $semInicio] as $m) {
                $this->assertNull($linhas[$m->id]['matricula']->school_class_id);
                $this->assertNull($linhas[$m->id]['r60']->valores[5]);
                $this->assertContains('alocacao_censo', array_column($linhas[$m->id]['r60']->pendencias, 'regra'));
                $this->assertFalse($linhas[$m->id]['r60']->pronto());
            }
            foreach ([$ingresso, $saida, $saidaNoDia, $destino] as $m) {
                $this->assertFalse($linhas->has($m->id));
            }
            $this->assertSame($b->id, StudentEnrollment::query()->findOrFail($depois->id)->school_class_id);
            $this->assertSame(19, SchoolClassCensus::query()->findOrFail($b->id)->inep_stage_code);
            $turmasA = collect($turmas->get(self::ESCOLA_A1))->keyBy(fn ($linha) => $linha['turma']->id);
            $this->assertFalse($turmasA->has($nova->id));
            $this->assertSame('22', $turmasA[$b->id]['registro']->valores[24]);

            $ids = collect($staff->get(self::ESCOLA_A1))->map(fn ($linha) => $linha['servidor']->id);
            $this->assertCount(3, $ids);
            foreach ([$vigente, $outro, $gestor] as $s) {
                $this->assertContains($s->id, $ids);
            }
            foreach ([$expirado, $posterior] as $s) {
                $this->assertNotContains($s->id, $ids);
            }
            foreach ($rede as $escola) {
                $montagem = app(MontagemDaEscola::class)->para($escola, $ano, $data);
                $aLinhas = collect($alunos->get($escola->id, []));
                $sLinhas = collect($staff->get($escola->id, []));
                $this->assertSame(count($turmas->get($escola->id, [])), $montagem['contagens']['20']);
                $this->assertSame($aLinhas->count(), $montagem['contagens']['60']);
                $this->assertSame($aLinhas->unique(fn ($l) => $l['matricula']->student_id)->count() + $sLinhas->count(), $montagem['contagens']['30']);
                $this->assertSame($sLinhas->filter(fn ($l) => $l['r40'] !== null)->count(), $montagem['contagens']['40']);
                $this->assertSame($sLinhas->sum(fn ($l) => count($l['r50'])), $montagem['contagens']['50']);
                $this->assertFalse($montagem['pronta']);
            }
        });
    }
}
