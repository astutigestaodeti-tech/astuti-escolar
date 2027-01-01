<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\VacancyMapController;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\WaitlistRequest;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class VacancyMapTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const URL = '/m/municipio-a/mapa-de-vagas';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-15 15:00:00'));
        app(TenantContext::class)->runFor($this->municipioA, function (): void {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active']);
            $turma = fn (string $escola, string $nome, string $etapa, ?int $vagas) => SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => $escola, 'school_year_id' => $year->id, 'name' => $nome,
                'stage' => $etapa, 'modality' => 'Regular', 'shift' => 'Manhã', 'capacity' => $vagas, 'status' => 'active']);
            $maternal = $turma(self::ESCOLA_A1, 'Maternal I A', 'Maternal I', 3);
            $turma(self::ESCOLA_A1, 'Maternal II A', 'Maternal II', 2);
            $lotada = $turma(self::ESCOLA_A2, 'Berçário A', 'Berçário I', 1);
            $turma(self::ESCOLA_A2, '1º Ano A', '1º Ano', null);
            foreach ([[$maternal, self::ESCOLA_A1], [$lotada, self::ESCOLA_A2]] as [$classe, $escola]) {
                $aluno = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno Fictício Sigiloso']);
                StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $aluno->id, 'school_id' => $escola,
                    'school_year_id' => $year->id, 'school_class_id' => $classe->id, 'status' => 'active']);
            }
            foreach ([['maternal_1', self::ESCOLA_A1], ['maternal_1', self::ESCOLA_A1], ['maternal_1', self::ESCOLA_A1], ['bercario', self::ESCOLA_A2]] as $i => [$etapa, $escola]) {
                $pedido = WaitlistRequest::query()->create([
                    'id' => (string) Str::uuid(), 'protocol' => 'VAGA'.$i, 'child_name' => 'Criança Fictícia Sigilosa',
                    'birth_date' => '2025-01-10', 'guardian_name' => 'Responsável Fictício', 'guardian_phone' => '11987654321',
                    'postal_code' => '01001-000', 'address_street' => 'Rua Fictícia', 'address_number' => '1',
                    'address_district' => 'Bairro Teste', 'address_city' => 'Cidade Inventada', 'address_state' => 'SP',
                    'intake_year' => 2027, 'cutoff_date' => '2027-03-31', 'stage' => $etapa, 'desired_shift' => 'manha',
                    'priority_criteria' => [], 'priority_count' => 0, 'status' => 'aguardando',
                    'requested_at' => now(), 'created_by' => $this->auditFixtureUser->id,
                ]);
                $pedido->preferences()->create(['id' => (string) Str::uuid(), 'school_id' => $escola, 'preference_order' => 1]);
            }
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

    public function test_so_a_gestao_da_rede_abre_o_mapa(): void
    {
        $this->get(self::URL)->assertRedirect('/login');
        $this->login('teacher', [self::ESCOLA_A1]);
        $this->get(self::URL)->assertForbidden();
    }

    public function test_mapa_mostra_vagas_lotadas_e_quem_pode_ser_convocado(): void
    {
        $this->login('municipal_manager');
        $tela = $this->get(self::URL)->assertOk()->assertSee('Mapa de vagas')
            ->assertSee('Maternal I A')->assertSee('Berçário A')->assertSee('Não informada')
            ->assertSee('Convocar 2')->assertSee('Sem vaga')
            ->assertSee('1 turma está sem o número de vagas cadastrado')
            ->assertSee('Total da rede: 4 turmas, 2 alunos matriculados e 4 vagas livres.')
            ->assertDontSee('Aluno Fictício Sigiloso')->assertDontSee('Criança Fictícia Sigilosa');
        $cruzamento = $tela->viewData('cruzamento');
        $porEtapa = $cruzamento->keyBy('etapa');
        self::assertSame([3, 2], [$porEtapa['maternal_1']->aguardando, $porEtapa['maternal_1']->pode_chamar]);
        self::assertSame([1, 0], [$porEtapa['bercario']->aguardando, $porEtapa['bercario']->pode_chamar]);

        $this->get(self::URL.'?situacao=lotadas')->assertOk()->assertSee('Berçário A')->assertDontSee('Maternal II A');
        $this->get(self::URL.'?imprimir=1&etapa=Maternal%20I')->assertOk()->assertViewIs('reports.vacancy-map')
            ->assertSee('Imprimir / salvar PDF A4')->assertSee('Filtros: Etapa: Maternal I.')->assertDontSee('Maternal II A');
    }

    public function test_etapa_da_turma_corresponde_a_etapa_da_lista_de_espera(): void
    {
        self::assertSame('maternal_1', VacancyMapController::waitlistStage('Maternal I'));
        self::assertSame('maternal_2', VacancyMapController::waitlistStage('Maternal II - tarde'));
        self::assertSame('bercario', VacancyMapController::waitlistStage('Berçário II'));
        self::assertSame('pre_1', VacancyMapController::waitlistStage('Pré-escola I'));
        self::assertSame('pre_2', VacancyMapController::waitlistStage('Pré II'));
        self::assertNull(VacancyMapController::waitlistStage('1º Ano'));
    }
}
