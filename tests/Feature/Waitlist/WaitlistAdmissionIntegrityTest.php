<?php

namespace Tests\Feature\Waitlist;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\WaitlistRequest;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class WaitlistAdmissionIntegrityTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private string $classA1;

    private string $classA2;

    private string $request;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-23 15:00:00'));
        config()->set('waitlist.cutoff_date', '2027-03-31');

        [$this->classA1, $this->classA2, $this->request] = $this->inMunicipality(function (): array {
            $year = SchoolYear::query()->create([
                'id' => (string) Str::uuid(), 'year' => 2027,
                'start_date' => '2027-02-01', 'end_date' => '2027-12-20', 'status' => 'planned',
            ]);
            $classes = [];
            foreach ([self::ESCOLA_A1 => 'Maternal I', self::ESCOLA_A2 => 'Maternal I'] as $school => $name) {
                SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
                    'name' => 'Pré II', 'stage' => 'Educação Infantil', 'modality' => 'Regular', 'shift' => 'Tarde', 'status' => 'active',
                ]);
                $classes[] = SchoolClass::query()->create([
                    'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
                    'name' => $name, 'stage' => 'Educação Infantil', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active',
                ])->id;
            }
            $record = WaitlistRequest::query()->create([
                'id' => (string) Str::uuid(), 'protocol' => 'MATRICULA2', 'child_name' => 'Bia Criança Fictícia',
                'birth_date' => '2024-10-01', 'cpf' => null, 'guardian_name' => 'Rosa Responsável Fictícia',
                'guardian_phone' => '11987654321', 'postal_code' => '01001-000', 'address_street' => 'Rua Fictícia',
                'address_number' => '10', 'address_district' => 'Bairro Teste', 'address_city' => 'Cidade Inventada',
                'address_state' => 'SP', 'intake_year' => 2027, 'cutoff_date' => '2027-03-31', 'stage' => 'maternal_1',
                'desired_shift' => 'manha', 'priority_criteria' => [], 'priority_count' => 0, 'status' => 'convocado',
                'requested_at' => now(), 'created_by' => $this->auditFixtureUser->id,
            ]);
            foreach ([self::ESCOLA_A1, self::ESCOLA_A2] as $index => $school) {
                $record->preferences()->create(['id' => (string) Str::uuid(), 'school_id' => $school, 'preference_order' => $index + 1]);
            }

            return [...$classes, $record->id];
        });
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function inMunicipality(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role, array $schools): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', [
            'code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp()),
        ])->assertRedirect();
    }

    private function url(): string
    {
        return '/m/municipio-a/lista-de-espera/'.$this->request.'/matricular';
    }

    private function payload(string $confirmation): array
    {
        return ['school_class_id' => $this->classA1, 'started_at' => '2027-02-01', 'relationship' => 'mother', 'confirmation' => $confirmation];
    }

    public function test_m23_aluno_existente_selecionado_sem_fusao_e_recibo_idempotente(): void
    {
        $id = $this->inMunicipality(fn (): string => Student::query()->create([
            'id' => (string) Str::uuid(), 'full_name' => 'BIA CRIANCA FICTICIA', 'birth_date' => '2024-10-01',
            'address_street' => 'Endereço confidencial fictício',
        ])->id);
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $page = $this->post($this->url().'/buscar', ['name' => 'Bia Criança Fictícia', 'birth_date' => '2024-10-01'])
            ->assertOk()->assertSee('BIA CRIANCA FICTICIA')
            ->assertDontSee('Endereço confidencial fictício')->assertDontSee($id);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $results = $page->viewData('results');
        $this->assertCount(1, $results);
        $payload = $this->payload($results[0]['confirmation']);
        $first = $this->post($this->url(), $payload)->assertSessionHas('waitlist_receipt.enrollment_id');
        $receipt = session('waitlist_receipt');
        $this->post($this->url(), $payload)->assertRedirect($first->headers->get('Location'))->assertSessionHas('waitlist_receipt', $receipt);
        $this->post($this->url(), [...$payload, 'started_at' => '2027-02-02'])->assertSessionHasErrors('matricula');
        $this->inMunicipality(function () use ($id, $receipt): void {
            $record = WaitlistRequest::query()->findOrFail($this->request);
            $this->assertSame('atendido', $record->status);
            $this->assertSame($id, $record->student_id);
            $this->assertSame($receipt['enrollment_id'], $record->enrollment_id);
            $this->assertSame(1, Student::query()->count());
            $this->assertSame($record->enrollment_id, StudentEnrollment::query()->where('student_id', $id)->sole()->id);
            $this->assertSame('Endereço confidencial fictício', Student::query()->findOrFail($id)->address_street);
            $this->assertSame(1, AuditLog::query()->where('action', 'waitlist.enrolled')->where('auditable_id', $record->id)->count());
            $this->assertSame(1, DB::connection('tenant')->table('waitlist_status_changes')->where('waitlist_request_id', $record->id)->count());
        });
    }

    public function test_m23_novo_cadastro_com_confirmacao_reenvia_o_mesmo_vinculo(): void
    {
        $this->login('municipal_manager', []);
        $payload = $this->payload($this->get($this->url())->assertOk()->viewData('confirmation'));
        $this->post($this->url(), $payload)->assertSessionHas('waitlist_receipt.enrollment_id');
        $receipt = session('waitlist_receipt');
        $this->post($this->url(), $payload)->assertSessionHas('waitlist_receipt', $receipt);
        $this->inMunicipality(function (): void {
            $this->assertSame(1, Student::query()->count());
            $this->assertSame(1, StudentEnrollment::query()->count());
        });
    }

    public function test_m22_posicao_e_historico_sem_atendimento_manual_nem_reabertura_de_vinculado(): void
    {
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $detail = substr($this->url(), 0, -strlen('/matricular'));
        $this->get($detail)->assertOk()->assertSee('Posição 1 na fila');
        $this->post($detail.'/situacao', ['status' => 'atendido', 'reason' => 'Tentativa de encerrar sem vínculo'])->assertSessionHasErrors('status');
        $this->post($detail.'/situacao', ['status' => 'desistiu', 'reason' => ''])->assertSessionHasErrors('reason');
        $this->travelTo(now()->addMinutes(20));
        $this->post($detail.'/situacao', ['status' => 'desistiu', 'reason' => 'Desistência fictícia da família'])->assertRedirect(route('two-factor.challenge'));
        $this->actingAs(auth()->user())->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->timestamp)])->assertRedirect();
        $this->post($detail.'/situacao', ['status' => 'desistiu', 'reason' => 'Desistência fictícia da família', 'motivo_codigo' => 'recusou_vaga'])->assertRedirect();
        $this->get($detail)->assertOk()->assertSee('Desistência fictícia da família')->assertDontSee('Posição 1 na fila');
        $this->post($detail.'/situacao', ['status' => 'aguardando', 'reason' => 'Reabertura justificada de teste'])->assertRedirect();
        $payload = $this->payload($this->get($this->url())->assertOk()->viewData('confirmation'));
        $this->post($this->url(), $payload)->assertSessionHas('waitlist_receipt.enrollment_id');
        $this->post($detail.'/situacao', ['status' => 'aguardando', 'reason' => 'Tentativa de reabrir vínculo'])->assertSessionHasErrors('status');
        $this->inMunicipality(function (): void {
            $this->assertSame('atendido', WaitlistRequest::query()->findOrFail($this->request)->status);
            $this->assertSame(3, DB::connection('tenant')->table('waitlist_status_changes')->where('waitlist_request_id', $this->request)->count());
        });
    }

    public function test_m24_capacidade_recontada_no_atendimento_sem_bloqueio(): void
    {
        $this->inMunicipality(fn () => SchoolClass::query()->findOrFail($this->classA1)->update(['capacity' => 2]));
        $this->login('municipal_manager', []);
        $page = $this->get($this->url())->assertOk()->assertSee('Ocupação 0/2 (0%)');
        $this->inMunicipality(function (): void {
            $class = SchoolClass::query()->findOrFail($this->classA1);
            for ($i = 0; $i < 2; $i++) {
                $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Ocupante fictício '.$i]);
                StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id,
                    'school_id' => $class->school_id, 'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id,
                    'status' => 'active', 'started_at' => '2027-02-01']);
            }
        });
        $this->post($this->url(), $this->payload($page->viewData('confirmation')))
            ->assertSessionHas('waitlist_receipt.occupied', 3)->assertSessionHas('waitlist_receipt.capacity', 2);
        $this->assertStringContainsString('3/2 (150%)', session('status'));
        $this->assertStringContainsString('capacidade excedida', session('status'));
    }

    public function test_m24_capacidade_nula_e_turma_encerrada_entre_previa_e_envio(): void
    {
        $this->login('municipal_manager', []);
        $page = $this->get($this->url())->assertOk()->assertSee('Capacidade não informada');
        $this->inMunicipality(fn () => ClassYearClosure::query()->findOrFail($this->classA1)->forceFill([
            'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
        ])->save());
        $this->post($this->url(), $this->payload($page->viewData('confirmation')))->assertSessionHasErrors('school_class_id');
        $this->inMunicipality(function (): void {
            $this->assertSame(0, StudentEnrollment::query()->count());
            $this->assertSame('convocado', WaitlistRequest::query()->findOrFail($this->request)->status);
        });
    }

    public function test_m26_busca_limitada_ao_pedido_e_escopo_da_escola(): void
    {
        $this->inMunicipality(function (): void {
            Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Outra Criança Fictícia', 'birth_date' => '2024-10-01']);
            Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Bia Criança Fictícia', 'birth_date' => '2024-10-01']);
        });
        $this->login('teacher', [self::ESCOLA_A1]);
        $this->post($this->url().'/buscar', ['name' => 'Bia Criança Fictícia', 'birth_date' => '2024-10-01'])->assertForbidden();
        $this->login('school_secretary', [self::ESCOLA_A1]);
        $this->post($this->url().'/buscar', ['name' => 'Outra Criança Fictícia', 'birth_date' => '2024-10-01'])
            ->assertOk()->assertDontSee('Outra Criança Fictícia')->assertSee('Nenhum cadastro compatível');
        $page = $this->post($this->url().'/buscar', ['name' => 'Bia Criança Fictícia', 'birth_date' => '2024-10-01'])->assertOk();
        $payload = $this->payload($page->viewData('results')[0]['confirmation']);
        $this->post($this->url(), [...$payload, 'school_class_id' => $this->classA2])->assertSessionHasErrors('school_class_id');
        $this->login('municipal_manager', []);
        $this->post($this->url(), $payload)->assertSessionHasErrors('matricula');
        $page = $this->post($this->url().'/buscar', ['name' => 'Bia Criança Fictícia', 'birth_date' => '2024-10-01'])->assertOk();
        $this->post($this->url(), [...$this->payload($page->viewData('results')[0]['confirmation']), 'school_class_id' => $this->classA2])
            ->assertSessionHas('waitlist_receipt.enrollment_id');
    }
}
