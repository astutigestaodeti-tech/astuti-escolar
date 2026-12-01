<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AttendanceMark;
use App\Models\Tenant\AttendanceSession;
use App\Models\Tenant\AuditLog;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentReturnTest extends TwoMunicipalityTestCase
{
    private string $year;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->year = $this->tenant(fn (): string => SchoolYear::query()->create([
            'id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-01',
            'end_date' => '2027-12-17', 'status' => 'active',
        ])->id);
    }

    private function tenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function login(string $role = 'school_director', array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function fixture(string $name, string $status, string $school = self::ESCOLA_A1, bool $archive = false): array
    {
        return $this->tenant(function () use ($name, $status, $school, $archive): array {
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $name,
                'birth_date' => '2018-04-05', 'address_street' => 'Rua Fictícia Reservada']);
            $entry = StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id,
                'school_id' => $school, 'school_year_id' => $this->year, 'status' => $status,
                'started_at' => '2027-02-01', 'ended_at' => $status === 'active' ? null : '2027-04-10']);
            if ($archive) {
                $entry->deleteWithReason('Arquivamento fictício indevido', $this->auditFixtureUser->id);
            }

            return ['student' => $student->id, 'entry' => $entry->id, 'name' => $name,
                'version' => (string) StudentEnrollment::withTrashed()->selectRaw('xmin::text AS row_token')->findOrFail($entry->id)->row_token];
        });
    }

    private function ingress(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/matriculas/ingresso';
    }

    private function corrections(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/matriculas/correcoes';
    }

    private function selection(array $fixture, string $school = self::ESCOLA_A1): string
    {
        $response = $this->post($this->ingress($school).'/localizar', ['name' => $fixture['name'], 'birth_date' => '2018-04-05'])
            ->assertOk()->assertDontSee('Rua Fictícia Reservada')->assertDontSee($fixture['student']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        preg_match('/name="confirmation" value="([^"]+)"/', $response->getContent(), $match);
        $this->assertArrayHasKey(1, $match);

        return html_entity_decode($match[1], ENT_QUOTES);
    }

    private function correctionData(array $fixture, string $action = 'restore'): array
    {
        return ['acao' => $action, 'versao' => $fixture['version'], 'motivo' => 'Erro administrativo fictício conferido', 'confirmar' => '1'];
    }

    public function test_m03_m20_m27_retorno_cria_uuid_e_preserva_fontes_academicas(): void
    {
        $this->login('school_secretary', [self::ESCOLA_A1, self::ESCOLA_A2]);
        foreach (['left_network', 'abandoned', 'transferred'] as $status) {
            $fixture = $this->fixture('Pessoa fictícia '.$status, $status, self::ESCOLA_A2);
            $before = $this->tenant(function () use ($fixture): array {
                $class = SchoolClass::query()->create(['id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A2,
                    'school_year_id' => $this->year, 'name' => 'Turma reservada '.$fixture['name'],
                    'stage' => 'Ensino Fundamental', 'modality' => 'Regular', 'shift' => 'Manhã', 'status' => 'active']);
                StudentEnrollment::query()->findOrFail($fixture['entry'])->update(['school_class_id' => $class->id]);
                $period = AcademicPeriod::query()->where('school_year_id', $this->year)->orderBy('number')->firstOrFail();
                $component = CurricularComponent::query()->where('active', true)->firstOrFail();
                GradeEntry::query()->create(['id' => (string) Str::uuid(), 'student_enrollment_id' => $fixture['entry'],
                    'school_class_id' => $class->id, 'academic_period_id' => $period->id, 'curricular_component_id' => $component->id,
                    'grade' => 8, 'recorded_by' => auth()->id(), 'updated_by' => auth()->id()]);
                $session = AttendanceSession::query()->create(['id' => (string) Str::uuid(), 'school_class_id' => $class->id,
                    'attendance_date' => '2027-03-01', 'recorded_by' => auth()->id(), 'recorded_at' => now()]);
                AttendanceMark::query()->create(['id' => (string) Str::uuid(), 'attendance_session_id' => $session->id,
                    'student_id' => $fixture['student'], 'status' => 'present']);

                return $this->snapshot($fixture);
            });
            $payload = ['confirmation' => $this->selection($fixture), 'school_year_id' => $this->year,
                'started_at' => '2027-04-10', 'confirmar' => '1'];
            $this->post($this->ingress(), $payload)->assertSessionHasErrors('matricula');
            $payload['started_at'] = '2027-04-20';
            $this->post($this->ingress(), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->post($this->ingress(), $payload)->assertRedirect()->assertSessionHasNoErrors();
            $this->tenant(function () use ($fixture, $before): void {
                $this->assertSame($before, $this->snapshot($fixture));
                $entries = StudentEnrollment::query()->where('student_id', $fixture['student'])->get();
                $this->assertCount(2, $entries);
                $new = $entries->where('status', 'active')->sole();
                $this->assertNotSame($fixture['entry'], $new->id);
                $this->assertSame('2027-04-20', $new->started_at->toDateString());
                $this->assertNull($new->school_class_id);
                $this->assertSame(1, AuditLog::query()->where('auditable_id', $new->id)->where('action', 'created')->count());
            });
        }
    }

    private function snapshot(array $fixture): array
    {
        $db = DB::connection('tenant');

        return [
            'old' => (array) $db->table('student_enrollments')->where('id', $fixture['entry'])->sole(),
            'grades' => $db->table('grade_entries')->where('student_enrollment_id', $fixture['entry'])->orderBy('id')->get()->toJson(),
            'marks' => $db->table('attendance_marks')->where('student_id', $fixture['student'])->orderBy('id')->get()->toJson(),
            'links' => $db->table('enrollment_transfer_links')->orderBy('source_enrollment_id')->get()->toJson(),
            'documents' => $db->table('issued_documents')->orderBy('id')->get()->toJson(),
        ];
    }

    public function test_m20_m21_m26_m27_obito_exige_direcao_escopo_motivo_e_segundo_fator_recente(): void
    {
        $fixture = $this->fixture('Pessoa fictícia óbito', 'deceased');
        $this->login('school_secretary', [self::ESCOLA_A2]);
        $this->post($this->ingress(self::ESCOLA_A2), ['confirmation' => $this->selection($fixture, self::ESCOLA_A2),
            'school_year_id' => $this->year, 'started_at' => '2027-04-20', 'confirmar' => '1'])
            ->assertSessionHasErrors(['matricula' => 'Não é possível matricular pelo ingresso comum: existe registro de óbito não corrigido. A direção responsável deve conferir o lançamento.']);
        $this->get($this->corrections(self::ESCOLA_A2))->assertForbidden();
        $this->login('school_director', [self::ESCOLA_A2]);
        $this->get($this->corrections(self::ESCOLA_A2))->assertOk()->assertDontSee($fixture['name']);
        $data = $this->correctionData($fixture, 'death');
        $this->post($this->corrections(self::ESCOLA_A2).'/'.$fixture['entry'], $data)->assertNotFound();
        $url = $this->corrections().'/'.$fixture['entry'];
        $this->post($url, $data)->assertForbidden();
        $this->login('municipal_manager', []);
        $this->post($url, $data)->assertForbidden();
        $this->login();
        $this->post($url, array_replace($data, ['motivo' => 'curto']))->assertSessionHasErrors('motivo');
        $this->travel(16)->minutes();
        try {
            $this->postJson($url, $data)->assertForbidden();
        } finally {
            $this->travelBack();
        }
        $this->login();
        $this->post($url, $data)->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $data)->assertSessionHasErrors('versao');
        $this->tenant(function () use ($fixture): void {
            $old = StudentEnrollment::query()->findOrFail($fixture['entry']);
            $this->assertSame(StudentEnrollment::CORRECTED_DEATH, $old->status);
            $this->assertSame('2027-04-10', $old->ended_at->toDateString());
            $log = AuditLog::query()->where('auditable_id', $old->id)->where('action', 'enrollment.death_corrected')->sole();
            $this->assertSame('deceased', $log->before['status']);
            $this->assertSame('Erro administrativo fictício conferido', $log->after['administrative_correction_reason']);
        });
        $this->post($this->ingress(), ['confirmation' => $this->selection($fixture), 'school_year_id' => $this->year,
            'started_at' => '2027-04-20', 'confirmar' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->tenant(fn () => $this->assertSame(2, StudentEnrollment::query()->where('student_id', $fixture['student'])->count()));
    }

    public function test_m21_m26_m27_restauracao_so_de_arquivamento_sem_conflito_e_com_pais_disponiveis(): void
    {
        $this->login();
        $valid = $this->fixture('Pessoa fictícia restauração', 'active', archive: true);
        $conflict = $this->fixture('Pessoa fictícia sobreposição', 'active', archive: true);
        $parent = $this->fixture('Pessoa fictícia pai arquivado', 'active', archive: true);
        $exit = $this->fixture('Pessoa fictícia saída arquivada', 'abandoned', archive: true);
        $other = $this->fixture('Pessoa fictícia outra escola', 'active', self::ESCOLA_A2, true);
        $this->tenant(function () use ($conflict, $parent): void {
            StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $conflict['student'],
                'school_id' => self::ESCOLA_A2, 'school_year_id' => $this->year, 'status' => 'active', 'started_at' => '2027-02-01']);
            Student::query()->findOrFail($parent['student'])->deleteWithReason('Erro fictício no cadastro', $this->auditFixtureUser->id);
        });
        $page = $this->get($this->corrections())->assertOk()->assertSee($valid['name'])->assertDontSee($other['name'])->assertDontSee($exit['name']);
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        foreach ([$conflict, $parent, $exit] as $fixture) {
            $this->post($this->corrections().'/'.$fixture['entry'], $this->correctionData($fixture))->assertSessionHasErrors('matricula');
            $this->tenant(fn () => $this->assertTrue(StudentEnrollment::withTrashed()->findOrFail($fixture['entry'])->trashed()));
        }
        $url = $this->corrections().'/'.$valid['entry'];
        $this->post($url, $this->correctionData($valid))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($url, $this->correctionData($valid))->assertSessionHasErrors('versao');
        $this->tenant(function () use ($valid): void {
            $entry = StudentEnrollment::query()->findOrFail($valid['entry']);
            $this->assertSame('active', $entry->status);
            $this->assertSame('2027-02-01', $entry->started_at->toDateString());
            $this->assertNull($entry->ended_at);
            $this->assertSame(1, AuditLog::query()->where('auditable_id', $entry->id)->where('action', 'restored')->count());
        });
    }
}
