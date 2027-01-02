<?php

namespace Tests\Feature\Reports;

use App\Models\Tenant\ClassTeacherAssignment;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StaffMember;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class StaffAllocationReportTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 15:00:00'));
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active']);
            $turma = fn (string $escola, string $nome) => SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $year->id, 'name' => $nome,
                'stage' => '3º Ano', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active'])->id;
            $comProfessor = $turma(self::ESCOLA_A1, '3º Ano Com Professor');
            $turma(self::ESCOLA_A1, '4º Ano Sem Professor');
            $servidor = fn (string $escola, string $nome, string $cargo) => StaffMember::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $escola, 'full_name' => $nome, 'registration_number' => 'M-'.Str::random(4),
                'role' => $cargo, 'status' => 'active'])->id;
            $prof = $servidor(self::ESCOLA_A1, 'Paula Professora Fictícia', 'teacher');
            $servidor(self::ESCOLA_A1, 'Pedro Professor Sem Turma', 'teacher');
            $servidor(self::ESCOLA_A1, 'Diná Diretora Fictícia', 'director');
            $servidor(self::ESCOLA_A2, 'Sara Secretária Outra Escola', 'secretary');
            ClassTeacherAssignment::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $comProfessor,
                'staff_member_id' => $prof, 'subject' => 'Polivalente', 'is_main' => true, 'starts_on' => '2027-02-01']);
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function login(string $role, array $schools = []): User
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();

        return $user;
    }

    public function test_escola_ve_lotacao_turma_sem_professor_e_professor_sem_turma(): void
    {
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/servidores/quadro-e-lotacao';
        $this->login('teacher', [self::ESCOLA_A1]);
        $this->get($url)->assertForbidden();
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get($url)->assertOk()->assertSee('Quadro de servidores e lotação')
            ->assertSee('Paula Professora Fictícia')->assertSee('3º Ano Com Professor (Polivalente)')
            ->assertSee('Pedro Professor Sem Turma')->assertSee('Sem turma')
            ->assertSee('4º Ano Sem Professor')->assertDontSee('Sara Secretária Outra Escola')
            ->assertSee('Total: 3 servidores.');
        $this->get($url.'?cargo=teacher&imprimir=1')->assertOk()->assertSee('Imprimir / salvar PDF A4')
            ->assertSee('Filtros: Cargo: Professor(a).')->assertDontSee('Diná Diretora Fictícia');
        $this->get($url.'?busca=pedro')->assertOk()->assertSee('Pedro Professor Sem Turma')->assertDontSee('Paula Professora Fictícia');
        $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/servidores')->assertOk()->assertSee('Quadro e lotação');
    }

    public function test_ano_terminado_usa_o_ultimo_dia_e_separa_atribuicao_encerrada(): void
    {
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $turma = SchoolClass::query()->where('name', '4º Ano Sem Professor')->sole();
            ClassTeacherAssignment::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $turma->id,
                'staff_member_id' => StaffMember::query()->where('full_name', 'Pedro Professor Sem Turma')->value('id'),
                'subject' => 'Polivalente', 'is_main' => true, 'starts_on' => '2027-02-01', 'ends_on' => '2027-06-30']);
        });
        // AU-020: em janeiro de 2028 o ano 2027 já terminou; a situação é a do último dia letivo.
        $this->travelTo(Carbon::parse('2028-01-10 10:00:00'));
        $this->login('school_director', [self::ESCOLA_A1]);
        $tela = $this->get('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/servidores/quadro-e-lotacao')->assertOk()
            ->assertSee('Situação das atribuições em 17/12/2027')
            ->assertSee('Turmas com atribuição encerrada em 2027')->assertSee('4º Ano Sem Professor')
            ->assertSee('3º Ano Com Professor (Polivalente)');
        self::assertSame(0, $tela->viewData('classesWithoutTeacher')->count());
        self::assertSame(1, $tela->viewData('classesEnded')->count());
    }

    public function test_rede_soma_servidores_por_escola_e_cargo(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get('/m/municipio-a/quadro-de-servidores')->assertForbidden();
        $this->login('municipal_manager');
        $tela = $this->get('/m/municipio-a/quadro-de-servidores')->assertOk()->assertSee('Servidores por escola e cargo')
            ->assertSee('Sara Secretária Outra Escola')->assertSee('Total: 4 servidores.');
        self::assertSame(4, $tela->viewData('staff')->count());
        self::assertSame(1, $tela->viewData('classesWithoutTeacher')->count());
    }
}
