<?php

namespace Tests\Feature\Security;

use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

/**
 * Plano de prontidão, item 2: o perfil só de professor vê apenas as turmas atribuídas a ele
 * (listas, ficha do aluno, turma, matrículas e ações que apontam para uma turma, aluno ou
 * matrícula). Quem acumula outro perfil continua com as regras desse perfil.
 */
class ProfessorSoAsPropriasTurmasTest extends TwoMunicipalityTestCase
{
    private string $minhaTurma;

    private string $outraTurma;

    private string $meuAluno;

    private string $outroAluno;

    private string $outraMatricula;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->minhaTurma, $this->outraTurma, $this->meuAluno, $this->outroAluno, $this->outraMatricula] = app(TenantContext::class)
            ->runFor($this->municipioA, function (): array {
                $year = SchoolYear::query()->firstOrCreate(['year' => 2027], [
                    'id' => (string) Str::uuid(), 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active',
                ]);
                $turma = fn (string $nome): string => SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'name' => $nome,
                    'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ])->id;
                $aluno = function (string $nome, string $classId) use ($year): array {
                    $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $nome]);
                    $enrollment = StudentEnrollment::query()->create([
                        'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                        'school_year_id' => $year->id, 'school_class_id' => $classId, 'status' => 'active',
                    ]);

                    return [$student->id, $enrollment->id];
                };
                $minha = $turma('3º Ano A Fictício');
                $outra = $turma('4º Ano B Fictício');
                [$meu] = $aluno('Lívia da Minha Turma', $minha);
                [$outro, $matricula] = $aluno('Otávio de Outra Turma', $outra);

                return [$minha, $outra, $meu, $outro, $matricula];
            });
    }

    private function professor(string $email, array $outrosPerfis = []): User
    {
        $user = $this->criarUsuario($email);
        $this->vincular($user, $this->municipioA, 'teacher', [self::ESCOLA_A1]);
        foreach ($outrosPerfis as $perfil) {
            $this->vincular($user, $this->municipioA, $perfil, [self::ESCOLA_A1]);
        }
        $this->atribuirTurma($user, $this->minhaTurma, self::ESCOLA_A1);

        return $user;
    }

    private function escola(string $caminho = ''): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.$caminho;
    }

    public function test_professor_ve_so_os_alunos_e_as_turmas_atribuidas(): void
    {
        $this->actingAs($this->professor('prof-turma@example.invalid'));

        $this->get($this->escola('/alunos'))->assertOk()
            ->assertSee('Lívia da Minha Turma')->assertDontSee('Otávio de Outra Turma');
        $this->get($this->escola('/alunos?busca=otavio'))->assertOk()->assertDontSee('Otávio de Outra Turma');
        $this->getJson($this->escola('/alunos?busca=ot'), ['X-Sugestoes' => '1'])->assertOk()->assertJsonCount(0, 'itens');
        $this->get($this->escola('/turmas'))->assertOk()
            ->assertSee('3º Ano A Fictício')->assertDontSee('4º Ano B Fictício');

        $this->get($this->escola('/alunos/'.$this->meuAluno))->assertOk()->assertSee('Lívia da Minha Turma');
        $this->get($this->escola('/alunos/'.$this->outroAluno))->assertForbidden()->assertDontSee('Otávio de Outra Turma');
        $this->get($this->escola('/alunos/'.$this->outroAluno.'/saude'))->assertForbidden();
        $this->get($this->escola('/turmas/'.$this->minhaTurma))->assertOk();
        $this->get($this->escola('/turmas/'.$this->outraTurma))->assertForbidden();
        $this->get($this->escola('/turmas/'.$this->outraTurma.'/chamada'))->assertForbidden();
        $this->post($this->escola('/turmas/'.$this->outraTurma.'/chamada'), [])->assertForbidden();
        $this->getJson($this->escola('/turmas/'.$this->outraTurma.'/chamada'))->assertForbidden()
            ->assertJsonPath('status', 'refused');
        $this->get($this->escola('/busca-ativa/'.$this->outraMatricula))->assertForbidden();
    }

    public function test_quem_acumula_outro_perfil_segue_as_regras_desse_perfil(): void
    {
        $this->actingAs($this->professor('prof-secretaria@example.invalid', ['school_secretary']));

        $this->get($this->escola('/alunos'))->assertOk()
            ->assertSee('Lívia da Minha Turma')->assertSee('Otávio de Outra Turma');
        $this->get($this->escola('/alunos/'.$this->outroAluno))->assertOk()->assertSee('Otávio de Outra Turma');
        $this->get($this->escola('/turmas'))->assertOk()->assertSee('4º Ano B Fictício');
    }

    public function test_professor_sem_turma_atribuida_ve_listas_vazias_e_aviso(): void
    {
        $user = $this->criarUsuario('prof-sem-turma@example.invalid');
        $this->vincular($user, $this->municipioA, 'teacher', [self::ESCOLA_A1]);

        $this->actingAs($user)->get($this->escola('/turmas'))->assertOk()
            ->assertSee('Nenhuma turma atribuída a você neste ano')->assertDontSee('3º Ano A Fictício');
        $this->get($this->escola('/alunos'))->assertOk()->assertDontSee('Lívia da Minha Turma');
        $this->get($this->escola('/alunos/'.$this->meuAluno))->assertForbidden();
        // Aluno de outra escola continua "não encontrado", sem revelar se existe.
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.Str::uuid())->assertNotFound();
    }
}
