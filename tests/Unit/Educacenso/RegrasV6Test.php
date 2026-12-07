<?php

namespace Tests\Unit\Educacenso;

use App\Educacenso\Leiaute;
use App\Educacenso\Pendencia;
use App\Educacenso\Registro10;
use App\Educacenso\Registro20;
use App\Educacenso\Registro30Aluno;
use App\Educacenso\Registro40;
use App\Educacenso\Registro50;
use App\Educacenso\Registro60;
use App\Educacenso\RegrasDaEscola;
use App\Educacenso\ValidadorDeCampo;
use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\ClassTeacherAssignmentCensus;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolCensus;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolInfrastructureCensus;
use App\Models\Tenant\StaffManagerCensus;
use App\Models\Tenant\StaffMember;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentCensus;
use App\Models\Tenant\StudentEnrollment;
use Tests\Support\InfrastructureCensusFixture;
use Tests\TestCase;

class RegrasV6Test extends TestCase
{
    private const PESSOA = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    public function test_hifen_no_dominio_dos_dois_emails_sem_relaxar_outros_caracteres(): void
    {
        foreach ([['00', 17], ['30', 110]] as [$registro, $numero]) {
            $campo = Leiaute::do(2026)->campo($registro, $numero);
            $this->assertSame([], ValidadorDeCampo::conferir($campo, 'ESCOLA@MONTE-SERENO.GOV.BR'));
            foreach (['A-B@MONTE-SERENO.GOV.BR', 'A+X@MONTE-SERENO.GOV.BR', 'A@-SERENO.GOV.BR',
                'A@monte-sereno.gov.br', 'A@MONTE-SERENO', 'A@MONTE-SERENO.GOV.BR|X',
                str_repeat('A', 90).'@MONTE-SERENO.GOV.BR'] as $email) {
                $this->assertNotSame([], ValidadorDeCampo::conferir($campo, $email), $email);
            }
        }
    }

    public function test_regime_do_gestor_independe_do_cargo_mas_criterio_nao(): void
    {
        foreach ([1, 2] as $cargo) {
            foreach ([1, 2, 3] as $situacao) {
                foreach ([1, 2, 3, 4] as $dependencia) {
                    foreach ([null, 1, 2, 3, 4, 9] as $regime) {
                        $aplica = $situacao === 1 && $dependencia !== 4;
                        $criterio = $cargo === 1 && $situacao === 1 ? 2 : null;
                        $r = Registro40::para(
                            new School(['inep_code' => '35000001']),
                            new StaffMember(['id' => self::PESSOA]),
                            new StaffManagerCensus(['position' => $cargo, 'access_criterion' => $criterio, 'employment_status' => $regime]),
                            new SchoolCensus(['operating_status' => $situacao, 'administrative_dependency' => $dependencia]),
                            2026,
                        );
                        $this->assertSame($aplica ? in_array($regime, [1, 2, 3, 4], true) : $regime === null, $r->pronto());
                        $this->assertSame($criterio === null ? null : '2', $r->valores[6]);
                    }
                }
            }
        }
    }

    private function linha(string $tipo, array $valores): array
    {
        return ['registro' => $tipo, 'valores' => [1 => $tipo] + $valores, 'origem' => ['tipo' => 'teste'], 'pendencias' => []];
    }

    private function regrasDoCantinho(?string $etapa, ?string $individual, bool $matricula, ?string $quantidade): array
    {
        $linhas = [
            $this->linha('00', [3 => '1']),
            $this->linha('10', [91 => '4', 95 => $quantidade]),
            $this->linha('20', [3 => 'T1', 14 => '6', 24 => $etapa]),
            $this->linha('30', [3 => 'A1']),
        ];
        if ($matricula) {
            $linhas[] = $this->linha('60', [3 => 'A1', 5 => 'T1', 8 => $individual]);
        }

        return array_values(array_filter((new RegrasDaEscola)->conferir($linhas), fn ($item) => str_starts_with($item['regra'], '10.95.')));
    }

    public function test_cantinho_exige_matricula_real_nas_etapas_e_considera_etapa_individual(): void
    {
        foreach ([['1', null], ['2', null], ['3', '2'], ['14', null], ['18', null],
            ['22', '18'], ['23', '14'], ['56', '1']] as [$etapa, $individual]) {
            $this->assertSame([], $this->regrasDoCantinho($etapa, $individual, true, '1'));
            $this->assertSame(['10.95.1'], array_column($this->regrasDoCantinho($etapa, $individual, true, null), 'regra'));
        }

        foreach ([['19', null], ['41', null], ['69', null], ['22', '21'], ['23', '41'],
            ['56', '19'], ['56', null], [null, null]] as [$etapa, $individual]) {
            $this->assertSame([], $this->regrasDoCantinho($etapa, $individual, true, null));
            $pendencias = $this->regrasDoCantinho($etapa, $individual, true, '1');
            $this->assertSame(['10.95.3'], array_column($pendencias, 'regra'));
            $this->assertTrue($pendencias[0]['pendencia']->recusa());
            $this->assertSame(95, $pendencias[0]['pendencia']->campo);
        }
        $this->assertSame(['10.95.3'], array_column($this->regrasDoCantinho('14', null, false, '1'), 'regra'));
    }

    public function test_infraestrutura_isolada_nao_exige_cantinho_sem_conhecer_matriculas_e_mantem_limites(): void
    {
        foreach ([null, '0', '5'] as $quantidade) {
            $respostas = array_replace(InfrastructureCensusFixture::valid(), [95 => $quantidade]);
            $registro = Registro10::para(
                new School(['inep_code' => '35000001']),
                new SchoolInfrastructureCensus(['census_year' => 2026, 'answers' => (object) array_filter($respostas, fn ($valor) => $valor !== null)]),
                new SchoolCensus(['operating_status' => 1]),
                2026,
            );
            $this->assertSame($quantidade !== null, collect($registro->pendencias)->contains(fn (Pendencia $p) => $p->campo === 95 && $p->recusa()));
        }
    }

    public function test_cpf_ausente_em_etapas_da_regra_seis_e_apenas_aviso(): void
    {
        $escola = new School(['inep_code' => '35000001']);
        $aluno = (new Student)->setDateFormat('Y-m-d H:i:s')->fill([
            'full_name' => 'Ana Fictícia de Souza', 'birth_date' => '2000-03-01', 'sex' => 'female',
            'race_color' => 'parda', 'nationality' => 'brasileira', 'postal_code' => '07500-000', 'residence_zone' => 'urban',
        ]);
        $aluno->id = self::PESSOA;
        $censo = new StudentCensus([
            'filiation' => 1, 'parent1_name' => 'Maria Fictícia de Souza', 'nationality_country_code' => 76,
            'birth_municipality_code' => 3550308, 'residence_country_code' => 76,
            'residence_municipality_code' => 3546801, 'differentiated_location' => 7,
        ]);
        foreach ([67, 69, 70, 71, 72, 73, 74, 16, 68, null] as $etapa) {
            $turma = $etapa === null ? null : new SchoolClassCensus(['inep_stage_code' => $etapa, 'class_type' => 6]);
            foreach ([null, '52998224725'] as $cpf) {
                $aluno->cpf = $cpf;
                $registro = Registro30Aluno::para($escola, $aluno, $censo, null, $turma, 2026);
                $avisos = array_values(array_filter($registro->pendencias, fn (Pendencia $p) => $p->regra === '30.5.6'));
                $esperado = $cpf === null && in_array($etapa, [67, 69, 70, 71, 72, 73, 74], true);
                $this->assertCount($esperado ? 1 : 0, $avisos);
                $this->assertTrue($registro->pronto());
                if ($esperado) {
                    $this->assertSame(5, $avisos[0]->campo);
                    $this->assertSame(Pendencia::AVISO, $avisos[0]->gravidade);
                    $this->assertSame('Vínculo em etapa que exige atenção ao CPF: informe o documento se disponível.', $avisos[0]->mensagem);
                }
            }
        }
    }

    public function test_campos_de_itinerarios_e_cargas_horarias_continuam_nulos_no_escopo_municipal(): void
    {
        $escola = new School(['inep_code' => '35000001']);
        $turma = new SchoolClassCensus(['inep_stage_code' => 16, 'mediation' => 1, 'class_type' => 6, 'differentiated_location' => 0]);
        $turma->census_code = 'ABCDEFGHIJ0123456789';
        $r20 = Registro20::para($escola, new SchoolClass(['name' => '3º Ano A']), $turma, 1, 1, 2026);
        $r50 = Registro50::para($escola, new ClassTeacherAssignment(['staff_member_id' => self::PESSOA]),
            new ClassTeacherAssignmentCensus(['class_function' => 1, 'employment_status' => 1, 'components' => []]), $turma,
            new SchoolCensus(['operating_status' => 1, 'administrative_dependency' => 3]), 2026);
        $r60 = Registro60::para($escola, new StudentEnrollment(['student_id' => self::PESSOA]), $turma, null, null, null, 2026);
        $this->assertNull($r20->valores[27]);
        foreach (range(34, 37) as $campo) {
            $this->assertNull($r50->valores[$campo]);
        }
        $this->assertNull($r60->valores[9]);
    }
}
