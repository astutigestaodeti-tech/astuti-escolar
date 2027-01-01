<?php

namespace Tests\Feature\Schools;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\ReportCardPublication;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class AbsenceJustificationsTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2027-04-19 10:00:00'));
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $year = SchoolYear::query()->create(['id' => Str::uuid()->toString(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active']);
            $class = SchoolClass::query()->create(['id' => Str::uuid()->toString(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id, 'name' => 'Turma fictícia', 'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
            $student = Student::query()->create(['id' => Str::uuid()->toString(), 'full_name' => 'Aluno fictício protocolo']);
            $entry = StudentEnrollment::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                'school_class_id' => $class->id, 'school_year_id' => $year->id, 'status' => 'active', 'started_at' => '2027-02-01']);
            $marks = [];
            foreach ([5 => 'absent', 6 => 'present', 7 => 'justified', 8 => 'absent', 12 => 'absent'] as $day => $status) {
                $session = AttendanceSession::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $class->id,
                    'attendance_date' => sprintf('2027-04-%02d', $day), 'recorded_by' => $this->auditFixtureUser->id, 'recorded_at' => now()]);
                $marks[$day] = AttendanceMark::query()->create(['id' => Str::uuid()->toString(), 'student_id' => $student->id,
                    'attendance_session_id' => $session->id, 'status' => $status, 'observation' => 'Texto clínico fictício reservado'])->id;
            }

            return ['year' => $year->id, 'class' => $class->id, 'student' => $student->id, 'entry' => $entry->id, 'marks' => $marks];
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

    private function login(string $role, array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function url(): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['student'].'/justificativas-faltas';
    }

    private function payload(string $protocol = 'FICT-0001'): array
    {
        return ['enrollment' => $this->ids['entry'], 'starts_on' => '2027-04-05', 'ends_on' => '2027-04-09',
            'document_type' => 'certificate', 'protocol' => $protocol, 'received_on' => '2027-04-12'];
    }

    private function register(): string
    {
        $this->post($this->url(), $this->payload())->assertRedirect()->assertSessionHasNoErrors();

        return $this->tenant(fn (): string => DB::connection('tenant')->table('absence_justifications')->sole()->id);
    }

    public function test_f05_f06_f23_conferencia_e_revogacao_seletiva_com_versoes_e_sem_criar_marcas(): void
    {
        $this->login('school_secretary');
        $id = $this->register();
        $decision = $this->url().'/'.$id;
        $this->get($this->url())->assertOk()->assertSee('FICT-0001')->assertSee('Recebida')->assertDontSee('Texto clínico fictício');
        $this->post($decision, ['version' => 1, 'status' => 'confirmed'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($id): void {
            $db = DB::connection('tenant');
            $revision = $db->table('absence_justification_revisions')->where('absence_justification_id', $id)->where('version', 2)->sole();
            $this->assertSame(auth()->id(), $revision->reviewed_by);
            foreach ([5 => 'justified', 6 => 'present', 7 => 'justified', 8 => 'justified', 12 => 'absent'] as $day => $status) {
                $mark = AttendanceMark::query()->findOrFail($this->ids['marks'][$day]);
                $this->assertSame($status, $mark->status);
                $this->assertSame(in_array($day, [5, 8], true) ? $revision->id : null, $mark->absence_justification_revision_id);
                $this->assertSame('Texto clínico fictício reservado', $mark->observation);
            }
            $this->assertSame(5, AttendanceMark::query()->count());
            $this->assertSame(5, AttendanceSession::query()->count());
            $this->assertSame(2, $db->table('absence_justification_effects')->count());
            $this->assertSame(2, AttendanceMark::query()->findOrFail($this->ids['marks'][5])->session->version);
        });
        $this->from($this->url())->post($decision, ['version' => 1, 'status' => 'refused', 'refusal_reason' => 'withdrawn'])->assertSessionHasErrors('version');
        // Exercita a rota real de correção: o identificador da marca e a
        // evidência append-only sobrevivem, mas P e J manual não são revogados.
        $this->login('school_director');
        $correction = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/turmas/'.$this->ids['class'].'/chamada/corrigir';
        foreach (['present', 'justified'] as $status) {
            $this->post($correction, ['data' => '2027-04-08', 'presencas' => [$this->ids['student'] => ['situacao' => $status]],
                'motivo' => 'Conferência administrativa fictícia da chamada'])->assertRedirect()->assertSessionHasNoErrors();
            $this->tenant(function () use ($status): void {
                $mark = AttendanceMark::query()->findOrFail($this->ids['marks'][8]);
                $this->assertSame($status, $mark->status);
                $this->assertNull($mark->absence_justification_revision_id);
                $this->assertSame(1, DB::connection('tenant')->table('absence_justification_effects')->where('attendance_mark_id', $mark->id)->count());
                $this->assertSame(5, AttendanceMark::query()->count());
            });
        }
        $this->post($decision, ['version' => 2, 'status' => 'refused', 'refusal_reason' => 'withdrawn'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function (): void {
            $this->assertSame('absent', AttendanceMark::query()->findOrFail($this->ids['marks'][5])->status);
            $this->assertSame('justified', AttendanceMark::query()->findOrFail($this->ids['marks'][7])->status);
            $this->assertSame('justified', AttendanceMark::query()->findOrFail($this->ids['marks'][8])->status);
            $this->assertSame(3, DB::connection('tenant')->table('absence_justification_revisions')->count());
            $this->assertSame(3, DB::connection('tenant')->table('absence_justification_effects')->count());
            $audit = DB::connection('tenant')->table('audit_logs')->where('action', 'like', 'absence_justification.%')->get()->toJson();
            $this->assertStringNotContainsString('FICT-0001', $audit);
            $this->assertStringNotContainsString('Texto clínico fictício', $audit);
        });
    }

    public function test_f08_perfis_escopo_agregado_e_campos_fechados(): void
    {
        $this->login('school_director');
        $id = $this->register();
        $this->from($this->url())->post($this->url(), $this->payload())->assertSessionHasErrors('protocol');
        $this->from($this->url())->post($this->url(), [...$this->payload('FICT-0002'), 'document_type' => 'diagnosis'])->assertSessionHasErrors('document_type');
        $this->login('school_coordinator');
        $this->get($this->url())->assertOk()->assertSee('FICT-0001')->assertDontSee('Registrar recebimento');
        $this->post($this->url(), $this->payload('FICT-0003'))->assertForbidden();
        $this->post($this->url().'/'.$id, ['version' => 1, 'status' => 'confirmed'])->assertForbidden();
        $this->login('teacher');
        $this->get($this->url())->assertForbidden();
        $this->post($this->url(), $this->payload('FICT-0004'))->assertForbidden();
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->get($this->url())->assertForbidden();
        $this->login('municipal_manager', []);
        $this->get($this->url())->assertForbidden();
        $rede = $this->get('/m/municipio-a/justificativas-faltas')->assertOk()->assertDontSee('FICT-0001')->assertDontSee('Aluno fictício protocolo')
            ->assertSee('Total da rede')->assertSee('Imprimir (A4)');
        $this->assertSame(1, $rede->viewData('bySchool')->sum('total'));
        $this->get('/m/municipio-a/justificativas-faltas?de=2027-05-01&ate=2027-05-31')->assertOk()->assertSee('Nenhuma justificativa recebida');
        $this->get('/m/municipio-a/justificativas-faltas?imprimir=1')->assertOk()->assertSee('Imprimir / salvar PDF A4')->assertDontSee('FICT-0001');
    }

    public function test_f23_periodo_fechado_exige_perfil_motivo_e_segundo_fator(): void
    {
        $this->login('school_secretary');
        $id = $this->register();
        $before = $this->tenant(function (): array {
            $period = AcademicPeriod::query()->where('school_year_id', $this->ids['year'])->whereDate('starts_on', '<=', '2027-04-05')
                ->whereDate('ends_on', '>=', '2027-04-05')->firstOrFail();
            $period->update(['closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício do período']);
            $result = StudentFinalResult::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['class'],
                'student_enrollment_id' => $this->ids['entry'], 'suggested_result' => 'aprovado', 'result' => 'aprovado',
                'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now()]);
            $publication = ReportCardPublication::query()->create(['id' => Str::uuid()->toString(), 'school_class_id' => $this->ids['class'],
                'academic_period_id' => $period->id, 'version' => 1, 'published_by' => $this->auditFixtureUser->id, 'published_at' => now()]);
            $snapshot = $publication->snapshots()->create(['id' => Str::uuid()->toString(), 'student_enrollment_id' => $this->ids['entry'],
                'content' => ['frequency' => 20, 'present' => 1, 'sessions' => 5]]);
            $publication->forceFill(['sealed_at' => now()])->save();

            // Compare o JSONB persistido antes e depois; PostgreSQL normaliza a ordem das chaves.
            return ['snapshot' => $snapshot->refresh()->content, 'result' => $result->only(['result', 'confirmed_at', 'confirmed_by'])];
        });
        $decision = $this->url().'/'.$id;
        $data = ['version' => 1, 'status' => 'confirmed', 'closed_reason' => 'document_review'];
        $this->post($decision, $data)->assertForbidden();
        $this->login('school_coordinator');
        $this->from($this->url())->post($decision, ['version' => 1, 'status' => 'confirmed'])->assertSessionHasErrors('closed_reason');
        $this->travel(16)->minutes();
        $this->postJson($decision, $data)->assertForbidden();
        $this->login('school_coordinator');
        $this->post($decision, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(function () use ($before): void {
            $result = StudentFinalResult::query()->sole();
            $this->assertTrue($result->assessment_needs_review);
            $this->assertEquals($before['result'], $result->only(['result', 'confirmed_at', 'confirmed_by']));
            $this->assertSame($before['snapshot'], ReportCardPublication::query()->sole()->snapshots()->sole()->content);
            $this->assertSame('document_review', DB::connection('tenant')->table('absence_justification_revisions')->where('version', 2)->sole()->closed_reason);
            $this->assertSame('justified', AttendanceMark::query()->findOrFail($this->ids['marks'][5])->status);
        });
    }
}
