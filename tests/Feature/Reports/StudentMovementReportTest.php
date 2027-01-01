<?php

namespace Tests\Feature\Reports;

use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class StudentMovementReportTest extends TwoMunicipalityTestCase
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
            $a1 = $turma(self::ESCOLA_A1, '3º Ano A');
            $a2 = $turma(self::ESCOLA_A2, '3º Ano B');
            $matricula = function (string $nome, string $escola, string $classe, string $status, string $inicio, ?string $fim = null) use ($year): string {
                $aluno = Student::query()->firstOrCreate(['full_name' => $nome], ['id' => (string) Str::uuid()]);

                return StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $escola,
                    'school_year_id' => $year->id, 'school_class_id' => $classe, 'status' => $status, 'started_at' => $inicio, 'ended_at' => $fim])->id;
            };
            $matricula('Ana Nova Fictícia', self::ESCOLA_A1, $a1, 'active', '2027-03-01');
            $matricula('Bruno Transferido Fictício', self::ESCOLA_A2, $a2, 'transferred', '2027-02-01', '2027-03-10');
            $matricula('Bruno Transferido Fictício', self::ESCOLA_A1, $a1, 'active', '2027-03-10');
            $saiu = $matricula('Célia Saiu Fictícia', self::ESCOLA_A1, $a1, 'left_network', '2027-02-01', '2027-03-20');
            DB::connection('tenant')->table('student_enrollment_destinations')->insert(['enrollment_id' => $saiu, 'destination_name' => 'Escola Estadual Fictícia', 'created_at' => now()]);
            $matricula('Davi Abandono Fictício', self::ESCOLA_A1, $a1, 'abandoned', '2027-02-01', '2027-04-01');
            $matricula('Élio Antigo Fictício', self::ESCOLA_A1, $a1, 'active', '2027-02-01');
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

    public function test_escola_ve_entradas_transferencias_saidas_e_abandono_do_periodo(): void
    {
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/movimentacao-de-alunos';
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($url)->assertForbidden();
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $tela = $this->get($url.'?de=2027-03-01&ate=2027-04-15')->assertOk()->assertSee('Movimentação de alunos')
            ->assertSee('Ana Nova Fictícia')->assertSee('Matrícula nova')
            ->assertSee('Bruno Transferido Fictício')->assertSee('Transferência recebida da rede')
            ->assertSee('Célia Saiu Fictícia')->assertSee('Destino: Escola Estadual Fictícia')
            ->assertSee('Davi Abandono Fictício')->assertSee('Abandono')
            ->assertDontSee('Élio Antigo Fictício')->assertSee('Total: 4 movimentos.');
        self::assertSame(['abandono' => 1, 'nova' => 1, 'recebida' => 1, 'saiu' => 1], $tela->viewData('rows')->countBy('tipo')->sortKeys()->all());

        $this->get($url.'?de=2027-03-01&ate=2027-04-15&busca=celia')->assertOk()->assertSee('Célia Saiu Fictícia')->assertDontSee('Ana Nova Fictícia');
        $this->get($url.'?de=2027-03-01&ate=2027-04-15&tipo=abandono&imprimir=1')->assertOk()
            ->assertSee('Imprimir / salvar PDF A4')->assertSee('Filtros: Movimento: Abandono.')->assertDontSee('Ana Nova Fictícia');
        $this->get($url.'?de=2027-04-15&ate=2027-03-01')->assertSessionHasErrors('ate');
    }

    public function test_rede_ve_a_transferencia_dos_dois_lados(): void
    {
        $this->login('school_director', [self::ESCOLA_A1]);
        $this->get('/m/municipio-a/movimentacao-de-alunos')->assertForbidden();
        $this->login('municipal_manager');
        $this->get('/m/municipio-a/movimentacao-de-alunos?de=2027-03-01&ate=2027-04-15')->assertOk()
            ->assertSee('Transferência para outra escola da rede')->assertSee('Foi para')
            ->assertSee('Transferência recebida da rede')->assertSee('Veio de')->assertSee('Total: 5 movimentos.');
    }
}
