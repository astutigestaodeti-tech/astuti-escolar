<?php

namespace Tests\Feature\Census;

use App\Educacenso\CodigoCenso;
use App\Educacenso\ConferenciaDeAlunos;
use App\Educacenso\ConferenciaDeServidores;
use App\Educacenso\ConferenciaDeTurmas;
use App\Educacenso\Leiaute;
use App\Educacenso\MontagemDaEscola;
use App\Educacenso\Pendencia;
use App\Educacenso\Texto;
use App\Educacenso\UniversoDoCenso;
use App\Educacenso\ValidadorDeArquivo;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\InepIdentifier;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CensusAllocationFixture;
use Tests\Support\InfrastructureCensusFixture;
use Tests\Support\TwoMunicipalityTestCase;

class IdentificadoresInepConferenciaTest extends TwoMunicipalityTestCase
{
    private const DATA = '2026-05-27';

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function tenant(callable $callback): mixed
    {
        $this->travelTo(Carbon::parse('2026-05-20 10:00:00'));

        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function aluno(SchoolClass $turma, string $nome): StudentEnrollment
    {
        $aluno = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $nome.' Fictício',
            'birth_date' => '2018-03-01', 'sex' => 'male', 'race_color' => 'parda', 'nationality' => 'brasileira']);
        $matricula = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $turma->school_id,
            'school_year_id' => $turma->school_year_id, 'school_class_id' => $turma->id,
            'status' => 'active', 'started_at' => '2026-02-01',
        ]);
        CensusAllocationFixture::add($matricula, $turma, 16);

        return $matricula;
    }

    private function servidor(string $escola, string $papel): StaffMember
    {
        return StaffMember::query()->create(['id' => (string) Str::uuid(), 'school_id' => $escola,
            'full_name' => 'Servidor Fictício '.$papel, 'role' => $papel, 'status' => 'active']);
    }

    private function gravar(string $tipo, string $entidade, string $codigo): void
    {
        // Mesma estrutura persistida pelo EducacensoReturnController.
        InepIdentifier::query()->create(['id' => (string) Str::uuid(), 'kind' => $tipo, 'entity_id' => $entidade,
            'inep_code' => $codigo, 'census_year' => 2025, 'imported_by' => (string) Str::uuid()]);
    }

    private function cenario(): array
    {
        $escola = School::query()->findOrFail(self::ESCOLA_A1);
        $escola->forceFill(['inep_code' => '35999001'])->save();
        $ano = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2026,
            'start_date' => '2026-02-01', 'end_date' => '2026-12-18', 'status' => 'active']);
        $turma = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => $escola->id,
            'school_year_id' => $ano->id, 'name' => '3º Ano Fictício', 'stage' => 'Ensino Fundamental',
            'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
        $censo = SchoolClassCensus::query()->create(['school_class_id' => $turma->id, 'inep_stage_code' => 16,
            'mediation' => 1, 'class_type' => 6, 'schedule_monday' => '07:00-11:00',
            'differentiated_location' => 0, 'special_class' => false, 'organization' => 1,
            'alternance' => false, 'curricular_areas' => [3, 5], 'bilingual_deaf' => false]);
        SchoolCensus::query()->create(['school_id' => $escola->id, 'operating_status' => 1, 'administrative_dependency' => 3]);
        $a = $this->aluno($turma, 'Aluno com identificação');
        $b = $this->aluno($turma, 'Aluno sem identificação');
        $docente = $this->servidor($escola->id, 'teacher');
        $gestor = $this->servidor($escola->id, 'director');
        ClassTeacherAssignment::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $turma->id,
            'staff_member_id' => $docente->id, 'starts_on' => '2026-02-01', 'subject' => 'Matemática', 'is_main' => true]);

        return compact('escola', 'ano', 'turma', 'censo', 'a', 'b', 'docente', 'gestor');
    }

    private function conferencias(array $c): array
    {
        $rede = collect([$c['escola']]);
        $ano = $c['ano'];
        $universo = UniversoDoCenso::para($rede, $ano, self::DATA);

        return [
            collect(app(ConferenciaDeAlunos::class)->para($rede, $ano, self::DATA, $universo)->get($c['escola']->id))
                ->keyBy(fn ($l) => $l['matricula']->student_id),
            collect(app(ConferenciaDeServidores::class)->para($rede, $ano, self::DATA, $universo)->get($c['escola']->id))
                ->keyBy(fn ($l) => $l['servidor']->id),
            collect(app(ConferenciaDeTurmas::class)->para($rede, $ano, self::DATA, $universo)->get($c['escola']->id))->sole()['registro'],
        ];
    }

    public function test_consume_identificadores_no_recorte_sem_preencher_campos_exclusivos_do_retorno(): void
    {
        $this->tenant(function (): void {
            $c = $this->cenario();
            $this->gravar(InepIdentifier::STUDENT, $c['a']->student_id, '000000000001');
            $this->gravar(InepIdentifier::STAFF_MEMBER, $c['docente']->id, '000000000002');
            $this->gravar(InepIdentifier::STAFF_MEMBER, $c['gestor']->id, '000000000003');
            $this->gravar(InepIdentifier::SCHOOL_CLASS, $c['turma']->id, '1234567');
            $this->gravar(InepIdentifier::ENROLLMENT, $c['a']->id, '7654321');

            [$alunos, $servidores, $turma] = $this->conferencias($c);
            $a = $alunos[$c['a']->student_id];
            $b = $alunos[$c['b']->student_id];
            $d = $servidores[$c['docente']->id];
            $g = $servidores[$c['gestor']->id];
            $this->assertSame('000000000001', $a['r30']->valores[4]);
            $this->assertSame($a['r30']->valores[4], $a['r60']->valores[4]);
            $this->assertSame(CodigoCenso::dePessoa($c['a']->student_id), $a['r30']->valores[3]);
            $this->assertNull($b['r30']->valores[4]);
            $this->assertNull($b['r60']->valores[4]);
            foreach ([$b['r30'], $b['r60']] as $r) {
                $this->assertFalse(collect($r->pendencias)->contains(fn (Pendencia $p) => $p->campo === 4 && $p->recusa()));
            }
            $this->assertSame('000000000002', $d['r30']->valores[4]);
            $this->assertSame($d['r30']->valores[4], $d['r50'][0]['registro']->valores[4]);
            $this->assertSame('000000000003', $g['r30']->valores[4]);
            $this->assertSame($g['r30']->valores[4], $g['r40']->valores[4]);
            $this->assertSame($c['censo']->census_code, $turma->valores[3]);
            $this->assertSame($turma->valores[3], $a['r60']->valores[5]);
            $this->assertSame($turma->valores[3], $d['r50'][0]['registro']->valores[5]);
            $this->assertNull($turma->valores[4]);
            $this->assertNull($a['r60']->valores[6]);
            $this->assertNull($a['r60']->valores[7]);
            $this->assertNull($d['r50'][0]['registro']->valores[6]);

            $montagem = app(MontagemDaEscola::class)->para($c['escola'], $c['ano'], self::DATA);
            $linhas = collect($montagem['registros']);
            foreach (['30', '40', '50', '60'] as $tipo) {
                $this->assertContains(match ($tipo) {
                    '40' => '000000000003',
                    '50' => '000000000002',
                    default => '000000000001',
                }, $linhas->where('registro', $tipo)->pluck('valores.4')->all());
            }

            // O registro 00 real ainda possui bloqueios de cadastro fora do
            // escopo. Exercitar a saída de identificadores da montagem com
            // os demais campos sintéticos válidos para o validador V6.
            $validos = $this->registrosValidos($c['escola']->inep_code);
            $validos[2][3] = $turma->valores[3];
            $validos[2][4] = $turma->valores[4];
            foreach ([3 => $g['r30'], 4 => $d['r30'], 5 => $a['r30'], 6 => $g['r40'],
                7 => $d['r50'][0]['registro'], 8 => $a['r60']] as $i => $registro) {
                $validos[$i][3] = $registro->valores[3];
                $validos[$i][4] = $registro->valores[4];
                if ($i >= 7) {
                    $validos[$i][5] = $registro->valores[5];
                    $validos[$i][6] = $registro->valores[6];
                }
            }
            $validos[8][7] = $a['r60']->valores[7];
            $bytes = Texto::iso88591(implode("\r\n", array_map(fn ($v) => implode('|', $v), $validos))."\r\n99|\r\n");
            $conferido = (new ValidadorDeArquivo)->conferir($bytes, 'CENSO_2026.txt');
            $this->assertTrue($conferido['valido'], json_encode($conferido['recusas']));
            $this->assertContains('30.5.5', array_column($conferido['nao_verificaveis'], 'regra'));
            $this->assertSame(5, InepIdentifier::query()->count());
        });
    }

    public function test_conflito_de_pessoa_entre_tipos_e_escolas_recusa_sem_mostrar_codigo(): void
    {
        $this->tenant(function (): void {
            $c = $this->cenario();
            $codigo = '123456789012';
            $fora = $this->servidor(self::ESCOLA_A2, 'teacher');
            $this->gravar(InepIdentifier::STUDENT, $c['a']->student_id, $codigo);
            $this->gravar(InepIdentifier::STAFF_MEMBER, $fora->id, $codigo);
            [$alunos] = $this->conferencias($c);
            $a = $alunos[$c['a']->student_id];
            foreach ([$a['r30'], $a['r60']] as $registro) {
                $this->assertNull($registro->valores[4]);
                $p = collect($registro->pendencias)->firstWhere('regra', 'identificacao_inep_duplicado');
                $this->assertNotNull($p);
                $this->assertTrue($p->recusa());
                $this->assertStringNotContainsString($codigo, $p->mensagem);
                $this->assertFalse($registro->pronto());
            }
            $montagem = app(MontagemDaEscola::class)->para($c['escola'], $c['ano'], self::DATA);
            $this->assertFalse($montagem['pronta']);
            $this->assertTrue(collect($montagem['pendencias'])->contains(fn ($p) => $p['pendencia']->regra === 'identificacao_inep_duplicado'));
        });
    }

    public function test_consulta_de_identificadores_em_lote_nao_cresce_com_pessoas(): void
    {
        $this->tenant(function (): void {
            $c = $this->cenario();
            $db = DB::connection('tenant');
            $db->enableQueryLog();
            try {
                $db->flushQueryLog();
                $this->conferencias($c);
                $consultas = count($db->getQueryLog());
                $this->assertCount(1, array_filter($db->getQueryLog(), fn ($q) => str_contains($q['query'], 'inep_identifiers')));
                for ($i = 1; $i <= 4; $i++) {
                    $matricula = $this->aluno($c['turma'], 'Aluno adicional '.$i);
                    $this->gravar(InepIdentifier::STUDENT, $matricula->student_id, sprintf('%012d', $i));
                }
                $db->flushQueryLog();
                $this->conferencias($c);
                $this->assertSame($consultas, count($db->getQueryLog()));
                $this->assertCount(1, array_filter($db->getQueryLog(), fn ($q) => str_contains($q['query'], 'inep_identifiers')));
            } finally {
                $db->disableQueryLog();
            }
        });
    }

    private const TURMA = 'T0000000000000000001';

    private function registro(string $tipo, string $escola, array $campos): array
    {
        return array_replace(array_fill(1, count(Leiaute::do(2026)->campos($tipo)), ''), [1 => $tipo, 2 => $escola], $campos);
    }

    private function pessoa(string $escola, string $codigo, array $campos = []): array
    {
        return $this->registro('30', $escola, $campos + [
            3 => $codigo, 6 => 'PESSOA FICTICIA', 7 => '01/03/2018', 8 => '0', 11 => '1',
            12 => '0', 14 => '1', 15 => '76', 16 => '3550308', 17 => '0',
        ]);
    }

    /** Uma escola ativa fictícia, com todos os tipos de registro e referências. */
    private function registrosValidos(string $codigo = '35000001'): array
    {
        return [
            $this->registro('00', $codigo, [3 => '1', 4 => '02/02/2026', 5 => '18/12/2026', 6 => 'ESCOLA FICTICIA',
                7 => '01000000', 8 => '3550308', 9 => '00', 10 => 'RUA FICTICIA', 19 => '1', 20 => '7',
                21 => '3', 22 => '1', 23 => '0', 24 => '0', 25 => '0', 49 => '1', 50 => '3', 51 => '0']),
            $this->registro('10', $codigo, InfrastructureCensusFixture::valid()),
            $this->registro('20', $codigo, [3 => self::TURMA, 5 => '3º ANO A', 6 => '1', 8 => '07:00-11:00',
                14 => '6', 21 => '0', 22 => '0', 23 => '302', 24 => '16', 28 => '1', 29 => '0', 41 => '1', 66 => '0']),
            $this->pessoa($codigo, 'GESTOR1', [5 => '00000000191', 7 => '01/03/1980', 56 => '6', 110 => 'GESTOR@EXAMPLE.ORG']),
            $this->pessoa($codigo, 'DOCENTE1', [5 => '00000000272', 7 => '01/03/1985', 56 => '6']),
            $this->pessoa($codigo, 'ALUNO1', [29 => '0', 51 => '76', 53 => '3550308', 54 => '1', 55 => '7']),
            $this->registro('40', $codigo, [3 => 'GESTOR1', 5 => '1', 6 => '2', 7 => '1']),
            $this->registro('50', $codigo, [3 => 'DOCENTE1', 5 => self::TURMA, 7 => '1', 8 => '1', 9 => '3']),
            $this->registro('60', $codigo, [3 => 'ALUNO1', 5 => self::TURMA, 21 => '1', 22 => '0']),
        ];
    }

}
