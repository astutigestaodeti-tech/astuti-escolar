<?php

namespace Tests\Feature\Academics;

use App\Academics\AssessmentCalculation;
use App\Academics\EnrollmentRenewal;
use App\Academics\YearEndResults;
use App\Audit\AuditTrail;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentRenewalIntegrityTest extends TwoMunicipalityTestCase
{
    private string $sourceId;

    private string $yearId;

    private string $nextYearId;

    private string $nextMorningId;

    private string $nextAfternoonId;

    private string $retainedId;

    private string $foreignId;

    private array $entries = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-12-18 10:00:00'));
        config()->set('waitlist.cutoff_date', '2028-03-31');
        $this->tenant(function (): void {
            $year = $this->year(2027, 'active');
            $next = $this->year(2028, 'planned');
            $this->yearId = $year->id;
            $this->nextYearId = $next->id;
            $source = $this->room($year, self::ESCOLA_A1, '2º Ano A', 'Manhã', 30);
            $this->sourceId = $source->id;
            $morning = $this->room($next, self::ESCOLA_A1, '3º Ano A', 'Manhã', 1);
            $afternoon = $this->room($next, self::ESCOLA_A1, '3º Ano B', 'Tarde', 30);
            $retained = $this->room($next, self::ESCOLA_A1, '2º Ano A', 'Manhã', 30);
            $foreign = $this->room($next, self::ESCOLA_A2, '3º Ano A', 'Manhã', 30);
            $this->nextMorningId = $morning->id;
            $this->nextAfternoonId = $afternoon->id;
            $this->retainedId = $retained->id;
            $this->foreignId = $foreign->id;

            foreach ([
                'approved' => ['Ana Fictícia Renovação', 'aprovado', 'active'],
                'followup' => ['Bia Fictícia Renovação', 'acompanhado', 'active'],
                'retained' => ['Caio Fictício Renovação', 'retido', 'active'],
                'unchecked' => ['Davi Fictício Renovação', 'aprovado', 'active'],
                'existing' => ['Eva Fictícia Renovação', 'aprovado', 'active'],
                'transferred' => ['Fábio Fictício Renovação', null, 'transferred'],
                'abandoned' => ['Gabi Fictícia Renovação', null, 'abandoned'],
                'deceased' => ['Hugo Fictício Renovação', null, 'deceased'],
                'pending' => ['Iara Fictícia Renovação', 'cursando', 'active'],
            ] as $key => [$name, $result, $status]) {
                $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $name]);
                $entry = $this->enroll($student, $source, $status);
                $this->entries[$key] = $entry->id;
                if ($result !== null) {
                    StudentFinalResult::query()->create([
                        'id' => (string) Str::uuid(), 'school_class_id' => $source->id,
                        'student_enrollment_id' => $entry->id, 'suggested_result' => $result, 'result' => $result,
                        'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
                    ]);
                }
                if ($key === 'existing') {
                    // A matrícula ativa em OUTRA escola também impede renovação duplicada.
                    $this->enroll($student, $foreign);
                }
            }
            ClassYearClosure::query()->findOrFail($source->id)->forceFill([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício para teste',
            ])->save();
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

    private function year(int $year, string $status): SchoolYear
    {
        return SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => $year, 'start_date' => $year.'-02-01',
            'end_date' => $year.'-12-18', 'status' => $status,
        ]);
    }

    private function room(SchoolYear $year, string $school, string $name, string $shift, int $capacity, string $stage = 'Ensino Fundamental'): SchoolClass
    {
        return SchoolClass::query()->create([
            'id' => (string) Str::uuid(), 'school_id' => $school, 'school_year_id' => $year->id,
            'name' => $name, 'stage' => $stage, 'modality' => 'Regular',
            'shift' => $shift, 'status' => 'active', 'capacity' => $capacity,
        ]);
    }

    private function enroll(Student $student, SchoolClass $class, string $status = 'active'): StudentEnrollment
    {
        return StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => $class->school_id,
            'school_year_id' => $class->school_year_id, 'school_class_id' => $class->id, 'status' => $status,
        ]);
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1], bool $factor = true): void
    {
        $user = $this->criarUsuario(Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $this->actingAs($user);
        if ($factor) {
            $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
            $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
            $this->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at($secret, now()->getTimestamp()),
            ])->assertRedirect();
        }
    }

    private function url(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->sourceId.'/renovacao';
    }

    private function payload(): array
    {
        return [
            'ano_destino' => $this->nextYearId,
            'destinos' => [
                $this->entries['approved'] => $this->nextMorningId,
                $this->entries['followup'] => $this->nextMorningId,
                $this->entries['retained'] => $this->retainedId,
                $this->entries['unchecked'] => null,
            ],
        ];
    }

    private function confirmation(): string
    {
        return $this->get($this->url())->assertOk()->viewData('data')['confirmation'];
    }

    public function test_m11_m13_m24_lote_com_recibo_e_reenvio_sem_duplicacao_ou_nova_auditoria(): void
    {
        $this->login('school_director');
        $payload = [...$this->payload(), 'confirmation' => $this->confirmation()];
        $this->post($this->url(), $payload)->assertSessionHas('renewal_summary.renewed', 3)
            ->assertSessionHas('renewal_summary.warnings.0.occupied', 2);
        $this->get($this->url())->assertSee('Capacidade excedida')->assertSee('3 matrícula(s) renovada(s).');
        $this->post($this->url(), $payload)->assertSessionHas('renewal_summary.renewed', 0)
            ->assertSessionHas('renewal_summary.skipped.replayed', 3);
        $this->tenant(function (): void {
            $this->assertSame(4, StudentEnrollment::query()->where('school_year_id', $this->nextYearId)->count());
            $this->assertSame(1, AuditLog::query()->where('action', 'enrollment.renewal.batch')->count());
        });
        $payload['destinos'][$this->entries['unchecked']] = $this->nextMorningId;
        $this->post($this->url(), $payload)->assertSessionHasErrors('destinos');
    }

    public function test_m13_lista_muda_ou_fechamento_reabre_e_fecha_de_novo_recusam_lote_inteiro(): void
    {
        $this->login('school_director');
        $payload = [...$this->payload(), 'confirmation' => $this->confirmation()];
        $this->tenant(function (): void {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Nova pessoa fictícia na lista']);
            $this->enroll($student, SchoolClass::query()->findOrFail($this->sourceId));
        });
        $this->post($this->url(), $payload)->assertSessionHasErrors('destinos');
        $payload['confirmation'] = $this->confirmation();
        $this->tenant(function (): void {
            $closure = ClassYearClosure::query()->findOrFail($this->sourceId);
            $closure->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null,
                'reopened_at' => now(), 'reopened_by' => $this->auditFixtureUser->id, 'reopen_reason' => 'Reabertura fictícia'])->save();
            $closure->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Novo fechamento fictício'])->save();
        });
        $this->post($this->url(), $payload)->assertSessionHasErrors('destinos');
        $this->tenant(function (): void {
            $this->assertSame(1, StudentEnrollment::query()->where('school_year_id', $this->nextYearId)->count());
            $this->assertSame(0, AuditLog::query()->where('action', 'enrollment.renewal.batch')->count());
        });
    }

    public function test_m14_revisao_de_frequencia_e_hash_divergente_preservam_decisoes_e_nao_renovam(): void
    {
        $this->tenant(function (): void {
            $closure = ClassYearClosure::query()->findOrFail($this->sourceId);
            $closure->forceFill(['closed_at' => null, 'closed_by' => null, 'close_reason' => null])->save();
            $approved = StudentFinalResult::query()->where('student_enrollment_id', $this->entries['approved'])->sole();
            $approved->forceFill(['assessment_needs_review' => true])->save();
            app(AuditTrail::class)->record('tenant', 'academic.final_result.attendance_review_required', StudentFinalResult::class,
                $approved->id, ['assessment_needs_review' => false], ['assessment_needs_review' => true]);
            $followup = StudentFinalResult::query()->where('student_enrollment_id', $this->entries['followup'])->sole();
            $followup->forceFill(['assessment_input_hash' => str_repeat('a', 64)])->save();
            $closure->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício'])->save();
        });
        $this->login('school_director');
        $before = $this->tenant(fn () => StudentFinalResult::query()->orderBy('id')->get()->toArray());
        $page = $this->get($this->url())->assertOk()->assertSee('Resultado confirmado a revisar');
        $rows = $page->viewData('data')['rows']->keyBy('entry.id');
        $this->assertSame('review', $rows[$this->entries['approved']]['reason']);
        $this->assertSame('review', $rows[$this->entries['followup']]['reason']);
        $this->post($this->url(), [...$this->payload(), 'confirmation' => $page->viewData('data')['confirmation']])
            ->assertSessionHas('renewal_summary.renewed', 1)->assertSessionHas('renewal_summary.skipped.review', 2);
        $this->tenant(function () use ($before): void {
            $this->assertSame($before, StudentFinalResult::query()->orderBy('id')->get()->toArray());
            $this->assertSame(2, StudentEnrollment::query()->where('school_year_id', $this->nextYearId)->count());
        });
    }

    public function test_m17_guarda_comum_recusa_obito_em_outro_vinculo_e_entrada_encerrada_sobreposta(): void
    {
        $this->tenant(function (): void {
            $approved = StudentEnrollment::query()->findOrFail($this->entries['approved']);
            $followup = StudentEnrollment::query()->findOrFail($this->entries['followup']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $approved->student_id,
                'school_id' => self::ESCOLA_A2, 'school_year_id' => $this->nextYearId,
                'status' => 'deceased', 'started_at' => '2028-02-01', 'ended_at' => '2028-03-01']);
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $followup->student_id,
                'school_id' => self::ESCOLA_A2, 'school_year_id' => $this->nextYearId,
                'status' => 'left_network', 'started_at' => '2028-02-01', 'ended_at' => '2028-03-01']);
        });
        $this->login('school_director');
        $this->post($this->url(), [...$this->payload(), 'confirmation' => $this->confirmation()])
            ->assertSessionHas('renewal_summary.renewed', 1)->assertSessionHas('renewal_summary.skipped.admission_conflict', 2);
        $this->tenant(function (): void {
            $this->assertSame(4, StudentEnrollment::query()->where('school_year_id', $this->nextYearId)->count());
        });
    }

    public function test_m14_politica_divergente_e_decisao_mudada_desde_a_previa(): void
    {
        $this->login('school_director');
        $payload = [...$this->payload(), 'confirmation' => $this->confirmation()];
        $this->tenant(function (): void {
            SchoolClassCensus::query()->create(['school_class_id' => $this->sourceId, 'inep_stage_code' => 15]);
            $values = AssessmentCalculation::compatible('early');
            unset($values['id'], $values['version']);
            // Política explícita, não um congelamento dos valores compatíveis.
            $policy = AssessmentPolicy::query()->create([...$values, 'id' => Str::uuid()->toString(), 'school_year_id' => $this->yearId,
                'stage_group' => 'early', 'version' => 1, 'compatible' => false, 'form' => 'numeric_opinion',
                'minimum' => 7.5, 'created_by' => $this->auditFixtureUser->id, 'created_at' => now()]);
            $annual = app(YearEndResults::class)->forClass(SchoolClass::query()->findOrFail($this->sourceId));
            $row = $annual['records']->first(fn (array $row): bool => $row['enrollment']->id === $this->entries['approved']);
            $this->assertNotNull($row);
            $this->assertSame($policy->id, $row['policy_id']);
            $this->assertNull($row['confirmed']->assessment_policy_id);
            $this->assertTrue($row['needsReview']);
        });
        $this->post($this->url(), $payload)->assertSessionHasErrors('destinos');
        $page = $this->get($this->url())->assertOk()->assertSee('Resultado confirmado a revisar');
        $this->post($this->url(), [...$this->payload(), 'confirmation' => $page->viewData('data')['confirmation']])
            ->assertSessionHas('renewal_summary.renewed', 0);
        $this->tenant(function (): void {
            $this->assertSame(1, StudentEnrollment::query()->where('school_year_id', $this->nextYearId)->count());
            $this->assertNull(StudentFinalResult::query()->where('student_enrollment_id', $this->entries['approved'])->sole()->assessment_policy_id);
        });
    }

    public function test_m24_capacidade_nao_informada_nao_e_zero(): void
    {
        $this->tenant(fn () => SchoolClass::query()->findOrFail($this->nextMorningId)->update(['capacity' => null]));
        $this->login('school_director');
        $page = $this->get($this->url())->assertOk()->assertSee('capacidade não informada');
        $this->post($this->url(), [...$this->payload(), 'confirmation' => $page->viewData('data')['confirmation']])
            ->assertSessionHas('renewal_summary.renewed', 3)->assertSessionHas('renewal_summary.warnings', []);
    }

    public function test_m12_modalidade_textual_fundamental_i_nao_impede_renovacao(): void
    {
        $this->tenant(function (): void {
            foreach ([$this->sourceId, $this->nextMorningId, $this->nextAfternoonId, $this->retainedId] as $id) {
                SchoolClass::query()->findOrFail($id)->update(['modality' => 'Fundamental I']);
            }
        });
        $this->login('school_director');
        $page = $this->get($this->url())->assertOk();
        $rows = $page->viewData('data')['rows']->keyBy('entry.id');
        $this->assertNull($rows[$this->entries['approved']]['reason']);
        $this->assertSame($this->nextMorningId, $rows[$this->entries['approved']]['suggestion']);
        $this->assertSame($this->retainedId, $rows[$this->entries['retained']]['suggestion']);
        $this->post($this->url(), [...$this->payload(), 'confirmation' => $page->viewData('data')['confirmation']])
            ->assertSessionHas('renewal_summary.renewed', 3);
        $this->tenant(function (): void {
            foreach (['approved' => $this->nextMorningId, 'followup' => $this->nextMorningId, 'retained' => $this->retainedId] as $key => $destination) {
                $original = StudentEnrollment::query()->findOrFail($this->entries[$key]);
                $renewed = StudentEnrollment::query()->where('student_id', $original->student_id)
                    ->where('school_year_id', $this->nextYearId)->sole();
                $this->assertNotSame($original->id, $renewed->id);
                $this->assertSame($destination, $renewed->school_class_id);
                $this->assertSame('active', $original->status);
            }
        });
    }

    public function test_m12_infantil_sem_retencao_e_modalidade_sem_regra_pendente(): void
    {
        $this->tenant(function (): void {
            $year = SchoolYear::query()->findOrFail($this->yearId);
            $source = $this->room($year, self::ESCOLA_A1, 'Pré II A', 'Manhã', 30, 'Educação Infantil');
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Criança fictícia', 'birth_date' => '2022-03-31']);
            $entry = $this->enroll($student, $source);
            StudentFinalResult::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $source->id,
                'student_enrollment_id' => $entry->id, 'result' => 'retido', 'suggested_result' => 'retido',
                'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now()]);
            ClassYearClosure::query()->findOrFail($source->id)->forceFill(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id,
                'close_reason' => 'Fechamento fictício'])->save();
            $this->assertSame('review', app(EnrollmentRenewal::class)->preview($source)['rows']->first()['reason']);
            $source = SchoolClass::query()->findOrFail($this->sourceId);
            $source->update(['modality' => 'Educação de Jovens e Adultos']);
            $rows = app(EnrollmentRenewal::class)->preview($source)['rows']->keyBy('entry.id');
            $this->assertSame('unknown_grade', $rows[$this->entries['approved']]['reason']);
        });
    }
}
