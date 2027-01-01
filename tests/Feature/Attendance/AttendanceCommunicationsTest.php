<?php

namespace Tests\Feature\Attendance;

use App\Models\Tenant\ActiveSearchCase;
use App\Models\Tenant\ActiveSearchContact;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentGuardian;
use App\Security\Totp;
use App\Students\PickupRestriction;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AttendanceCommunicationsTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-01',
                'end_date' => '2027-11-05', 'status' => 'active']);
            $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'name' => 'Turma fictícia F13', 'stage' => 'Ensino Fundamental',
                'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Aluno fictício F14']);
            $entry = StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id,
                'school_id' => self::ESCOLA_A1, 'school_class_id' => $class->id, 'school_year_id' => $year->id,
                'inep_stage_code' => 14, 'status' => 'active', 'started_at' => '2027-02-01']);
            $ids = ['entry' => $entry->id, 'class' => $class->id, 'student' => $student->id];
            foreach (['authorized', 'restricted', 'unrelated', 'nonlegal'] as $key) {
                $guardian = Guardian::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Responsável fictício '.$key, 'phone' => '00000000000']);
                $ids[$key] = $guardian->id;
                if ($key !== 'unrelated') {
                    StudentGuardian::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id,
                        'guardian_id' => $guardian->id, 'relationship' => 'other', 'is_legal_guardian' => $key !== 'nonlegal']);
                }
            }

            return $ids;
        });
        $dates = [];
        for ($day = Carbon::parse('2027-02-01'); $day->lte(Carbon::parse('2027-02-22')); $day->addDay()) {
            if ($day->isWeekday()) {
                $dates[] = $day->toDateString();
            }
        }
        foreach ($dates as $index => $date) {
            $this->mark($date, $index === 2 ? 'justified' : 'absent');
        }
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

    private function mark(string $date, string $status): void
    {
        $this->tenant(function () use ($date, $status): void {
            $session = AttendanceSession::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $this->ids['class'],
                'attendance_date' => $date, 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
            AttendanceMark::query()->create(['id' => (string) Str::uuid(), 'student_id' => $this->ids['student'],
                'attendance_session_id' => $session->id, 'status' => $status, 'observation' => 'Texto clínico fictício reservado']);
        });
    }

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function url(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/busca-ativa/'.$this->ids['entry'];
    }

    private function contact(string $recipient): array
    {
        return ['data' => '2027-03-01', 'meio' => 'phone', 'resultado' => 'contacted',
            'responsavel' => $this->ids[$recipient], 'operacao' => (string) Str::uuid()];
    }

    public function test_f13_responsavel_autorizado_restricao_reenvio_e_retorno(): void
    {
        $this->login('school_secretary');
        $url = $this->url();
        $this->postJson($url.'/contatos', $this->contact('unrelated'))->assertUnprocessable()->assertJsonValidationErrors('responsavel');
        $this->postJson($url.'/contatos', $this->contact('nonlegal'))->assertUnprocessable()->assertJsonValidationErrors('responsavel');
        $this->tenant(function (): void {
            $link = StudentGuardian::query()->where('student_id', $this->ids['student'])->where('guardian_id', $this->ids['authorized'])->with('guardian')->sole();
            DB::connection('tenant')->table('student_pickup_restrictions')->insert([
                'id' => (string) Str::uuid(), 'student_id' => $this->ids['student'], 'blocked_type' => 'guardian',
                'blocked_id' => $this->ids['restricted'], 'verified_candidates' => json_encode([app(PickupRestriction::class)->fingerprint($this->ids['student'], $link)], JSON_THROW_ON_ERROR),
                'recorded_at' => now(), 'recorded_by' => $this->auditFixtureUser->id,
            ]);
        });
        $this->get($url)->assertOk()->assertSee('Responsável fictício authorized')->assertDontSee('Responsável fictício restricted')
            ->assertDontSee('Responsável fictício nonlegal')->assertDontSee('Texto clínico');
        $this->postJson($url.'/contatos', $this->contact('restricted'))->assertUnprocessable()->assertJsonValidationErrors('responsavel');
        $payload = $this->contact('authorized');
        $this->post($url.'/contatos', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url.'/contatos', $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($url.'/contatos', [...$payload, 'resultado' => 'no_answer'])->assertUnprocessable()->assertJsonValidationErrors('operacao');
        $this->tenant(function (): void {
            $this->assertSame(1, ActiveSearchCase::query()->count());
            $this->assertSame(1, ActiveSearchContact::query()->count());
            $this->assertSame($this->ids['authorized'], ActiveSearchContact::query()->sole()->recipient_guardian_id);
        });
        $this->postJson($url, ['situacao' => 'closed', 'encerramento' => 'regular_return'])->assertUnprocessable();
        foreach (['2027-02-24', '2027-02-25', '2027-02-26'] as $date) {
            $this->mark($date, 'present');
        }
        $this->post($url, ['situacao' => 'closed', 'encerramento' => 'regular_return'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertSame('regular_return', ActiveSearchCase::query()->sole()->closure_reason));
        $this->login('teacher');
        $this->get($url)->assertForbidden();
        $this->postJson($url.'/contatos', $payload)->assertForbidden();
        $this->login('municipal_manager', []);
        $this->get($url)->assertForbidden();
        $this->get('/m/municipio-a/busca-ativa')->assertOk()->assertDontSee('Aluno fictício F14')->assertDontSee('Responsável fictício');
    }

    public function test_f14_oficio_sem_contato_previo_idempotente_envio_e_recibo(): void
    {
        $url = $this->url();
        $this->login('school_secretary');
        $this->postJson($url.'/comunicacao-legal', ['confirmar' => 1])->assertForbidden();
        $this->login('school_director');
        $this->travel(16)->minutes();
        $this->postJson($url.'/comunicacao-legal', ['confirmar' => 1])->assertForbidden();
        $this->login('school_director');
        $this->post($url.'/encaminhamento', ['confirmar' => 1])->assertSessionHasErrors('confirmar');
        $response = $this->post($url.'/comunicacao-legal', ['confirmar' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $docUrl = $response->headers->get('Location');
        $this->post($url.'/comunicacao-legal', ['confirmar' => 1])->assertRedirect($docUrl);
        $this->tenant(function (): void {
            $this->assertSame(1, ActiveSearchCase::query()->count());
            $this->assertSame(0, ActiveSearchContact::query()->count());
            $doc = IssuedDocument::query()->sole();
            $this->assertSame(16, $doc->referral_snapshot['summary']['absences_total']);
            $this->assertSame('ldb_12_viii', $doc->referral_snapshot['legal_basis']);
            $this->assertSame(200, $doc->referral_snapshot['summary']['school_days']);
            $this->assertArrayNotHasKey('justified', $doc->referral_snapshot['summary']);
            $this->assertSame([], $doc->referral_snapshot['contacts']);
            $this->assertNull($doc->sent_on);
        });
        $this->get($docUrl)->assertOk()->assertSee('Ofício ao Conselho Tutelar')->assertSee('Total de faltas: 16')
            ->assertSee('Não há tentativa registrada')->assertSee('LDB, art. 12, VIII')->assertDontSee('ECA, art. 56, II')->assertDontSee('Texto clínico')->assertDontSee('Responsável fictício')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->login('school_secretary');
        $delivery = $docUrl.'/entrega';
        $this->postJson($delivery, ['etapa' => 'received', 'data' => '2027-03-01', 'protocolo' => 'FICT-001'])->assertUnprocessable();
        $this->post($delivery, ['etapa' => 'sent', 'data' => '2027-03-01'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post($delivery, ['etapa' => 'sent', 'data' => '2027-03-01'])->assertRedirect()->assertSessionHasNoErrors();
        $receipt = ['etapa' => 'received', 'data' => '2027-03-01', 'protocolo' => 'FICT-001'];
        $this->post($delivery, $receipt)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($delivery, $receipt)->assertRedirect()->assertSessionHasNoErrors();
        $this->postJson($delivery, [...$receipt, 'protocolo' => 'FICT-002'])->assertUnprocessable();
        $this->tenant(function (): void {
            $doc = IssuedDocument::query()->sole();
            $this->assertSame('FICT-001', $doc->receipt_protocol);
            $this->assertSame('2027-03-01', $doc->received_on->toDateString());
            $this->assertSame(1, DB::connection('tenant')->table('audit_logs')->where('action', 'active_search.legal.sent')->count());
            $this->assertSame(1, DB::connection('tenant')->table('audit_logs')->where('action', 'active_search.legal.received')->count());
        });
        // Um encaminhamento ECA pode coexistir com o ofício LDB, no mesmo caso.
        $this->login('school_director');
        $this->post($url.'/contatos', $this->contact('authorized'))->assertRedirect()->assertSessionHasNoErrors();
        $eca = $this->post($url.'/encaminhamento', ['confirmar' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame($docUrl, $eca->headers->get('Location'));
        $this->get($eca->headers->get('Location'))->assertOk()->assertSee('ECA, art. 56, II');
        $this->post($url.'/comunicacao-legal', ['confirmar' => 1])->assertRedirect($docUrl);
        $this->tenant(function (): void {
            $this->assertSame(1, ActiveSearchCase::query()->count());
            $this->assertSame(2, IssuedDocument::query()->count());
            $this->assertSame(1, IssuedDocument::query()->where('legal_trigger_key', 'ldb_12_viii')->count());
            $this->assertSame(1, IssuedDocument::query()->whereNull('legal_trigger_key')->count());
        });
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($docUrl)->assertForbidden();
        $this->postJson($delivery, $receipt)->assertForbidden();
    }

    public function test_relacao_a4_para_o_conselho_tutelar_lista_quem_passou_do_limite(): void
    {
        $lista = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/busca-ativa/conselho-tutelar';
        $this->login('teacher');
        $this->get($lista)->assertForbidden();
        $this->login('school_director');
        $this->get($lista)->assertOk()->assertSee('Alunos com faltas acima do limite - Conselho Tutelar')
            ->assertSee('Lei nº 13.803/2019')->assertSee('Aluno fictício F14')->assertSee('Turma fictícia F13')
            ->assertSee('Responsável fictício authorized')->assertDontSee('Responsável fictício restricted')
            ->assertSee('Não emitido')->assertSee('Total: 1 aluno.')->assertSee('Assinatura e carimbo da direção')
            ->assertDontSee('Texto clínico')->assertHeader('Cache-Control', 'no-store, private');
        $this->post($this->url().'/comunicacao-legal', ['confirmar' => 1])->assertRedirect()->assertSessionHasNoErrors();
        $this->get($lista)->assertOk()->assertSee('Emitido em 01/03/2027');
        $this->get($lista.'?turma='.$this->ids['class'])->assertOk()->assertSee('Aluno fictício F14');
        $this->get($lista.'?turma='.Str::uuid())->assertNotFound();
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->get($lista)->assertForbidden();
    }
}
