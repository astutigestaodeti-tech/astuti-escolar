<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\StudentEnrollment;
use App\Security\Totp;
use App\Students\EnrollmentAdmission;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\TwoMunicipalityTestCase;

class EnrollmentAdmissionTest extends TwoMunicipalityTestCase
{
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.deployed_db_key', 'municipio_a');
        $this->ids = $this->tenant(function (): array {
            $db = DB::connection('tenant');
            $year = (string) Str::uuid();
            $next = (string) Str::uuid();
            $student = (string) Str::uuid();
            $homonym = (string) Str::uuid();
            $db->table('school_years')->insert([
                ['id' => $year, 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-17', 'status' => 'active'],
                ['id' => $next, 'year' => 2028, 'start_date' => '2028-02-01', 'end_date' => '2028-12-17', 'status' => 'planned'],
            ]);
            $db->table('students')->insert([
                ['id' => $student, 'full_name' => 'Aluno Fictício Ingresso', 'birth_date' => '2018-05-01', 'address_street' => 'Rua Fictícia Reservada', 'ra' => '000123456789-0/SP'],
                ['id' => $homonym, 'full_name' => 'Aluno Fictício Ingresso', 'birth_date' => '2019-05-01', 'address_street' => null, 'ra' => null],
            ]);
            $classes = [];
            foreach ([self::ESCOLA_A1, self::ESCOLA_A1, self::ESCOLA_A2] as $school) {
                $classes[] = $class = (string) Str::uuid();
                $db->table('school_classes')->insert(['id' => $class, 'school_id' => $school, 'school_year_id' => $year,
                    'name' => 'Turma Fictícia Reservada '.count($classes), 'stage' => '1º ano', 'modality' => 'Ensino Fundamental', 'shift' => 'Manhã', 'status' => 'active']);
            }

            return compact('year', 'next', 'student', 'homonym', 'classes');
        });
    }

    private function tenant(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $operation);
    }

    private function login(string $role = 'school_secretary', array $schools = [self::ESCOLA_A1]): void
    {
        $user = $this->criarUsuario(Str::uuid()->toString().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function url(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/matriculas/ingresso';
    }

    private function selection(string $school = self::ESCOLA_A1): string
    {
        $response = $this->post($this->url($school).'/localizar', ['name' => 'Aluno Fictício Ingresso', 'birth_date' => '2018-05-01'])->assertOk();
        preg_match('/name="confirmation" value="([^"]+)"/', $response->getContent(), $match);
        $this->assertArrayHasKey(1, $match);

        return html_entity_decode($match[1], ENT_QUOTES);
    }

    public function test_m01_m02_m03_m27_ingresso_sem_duplicar_pessoa_e_reenvio_idempotente(): void
    {
        $this->login();
        $token = $this->selection();
        $payload = ['confirmation' => $token, 'school_year_id' => $this->ids['year'], 'started_at' => '2027-02-01', 'confirmar' => '1'];
        $this->post($this->url(), $payload)->assertRedirect('/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['student']);
        $this->post($this->url(), $payload)->assertRedirect();
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $this->assertSame(2, $db->table('students')->count());
            $entry = $db->table('student_enrollments')->where('student_id', $this->ids['student'])->sole();
            $this->assertSame(self::ESCOLA_A1, $entry->school_id);
            $this->assertNull($entry->school_class_id);
            $this->assertSame(1, $db->table('audit_logs')->where('auditable_id', $entry->id)->where('action', 'created')->count());
            $this->assertSame('Rua Fictícia Reservada', $db->table('students')->where('id', $this->ids['student'])->value('address_street'));
        });
        $this->post($this->url(), array_replace($payload, ['started_at' => '2027-03-01']))->assertSessionHasErrors('matricula');
        $this->post($this->url(), array_replace($payload, ['confirmation' => $this->selection()]))->assertSessionHasErrors('matricula');
    }

    public function test_m09_m26_busca_minimizada_e_conflito_entre_escolas(): void
    {
        $this->tenant(function (): void {
            app(EnrollmentAdmission::class)->existing($this->ids['student'], self::ESCOLA_A2, $this->ids['year'], '2027-02-01', (string) Str::uuid());
            StudentEnrollment::query()->where('student_id', $this->ids['student'])->sole()->update(['school_class_id' => $this->ids['classes'][2]]);
        });
        $this->login();
        $response = $this->post($this->url().'/localizar', ['ra' => '000123456789-0/SP'])->assertOk()->assertSee('Aluno Fictício Ingresso')
            ->assertDontSee('Rua Fictícia Reservada')->assertDontSee('Turma Fictícia Reservada')->assertDontSee('000123456789-0/SP')
            ->assertDontSee($this->ids['student'])->assertDontSee('01/05/2019');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $token = $this->selection();
        $this->post($this->url(), ['confirmation' => $token, 'school_year_id' => $this->ids['year'], 'started_at' => '2027-12-17', 'confirmar' => '1'])->assertSessionHasErrors('matricula');
        $this->post($this->url(self::ESCOLA_A2), ['confirmation' => $token, 'school_year_id' => $this->ids['next'], 'started_at' => '2028-02-01', 'confirmar' => '1'])->assertForbidden();
        $this->post($this->url(), ['confirmation' => $token, 'school_year_id' => $this->ids['next'], 'started_at' => '2028-02-01', 'confirmar' => '1'])->assertRedirect();
        $this->tenant(fn () => $this->assertSame(2, DB::connection('tenant')->table('student_enrollments')->where('student_id', $this->ids['student'])->count()));
        $this->login('teacher');
        $this->post($this->url().'/localizar', ['ra' => '000123456789-0/SP'])->assertForbidden();
    }

    public function test_m05_m08_troca_com_etapa_nula_respeita_fechamento_e_evento_auditado(): void
    {
        $entry = $this->tenant(function (): string {
            $entry = app(EnrollmentAdmission::class)->existing($this->ids['student'], self::ESCOLA_A1, $this->ids['year'], '2027-02-01', (string) Str::uuid());
            $entry->update(['school_class_id' => $this->ids['classes'][0]]);
            DB::connection('tenant')->table('class_year_closures')->where('school_class_id', $this->ids['classes'][1])->update([
                'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício']);

            return $entry->id;
        });
        $this->login();
        $payload = $this->tenant(function () use ($entry): array {
            $db = DB::connection('tenant');
            $version = $db->table('students')->where('id', $this->ids['student'])->selectRaw('xmin::text AS version')->first()->version;
            $enrollmentVersion = $db->table('student_enrollments')->where('id', $entry)->selectRaw('xmin::text AS version')->first()->version;

            return ['full_name' => 'Aluno Fictício Ingresso', 'birth_date' => '2018-05-01', 'school_class_id' => $this->ids['classes'][1],
                'enrollment_id' => $entry, 'versao' => $version, 'versao_matricula' => $enrollmentVersion];
        });
        $url = '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$this->ids['student'];
        $this->put($url, $payload)->assertSessionHasErrors('school_class_id');
        $this->tenant(function () use ($entry): void {
            $db = DB::connection('tenant');
            $this->assertSame($this->ids['classes'][0], $db->table('student_enrollments')->where('id', $entry)->value('school_class_id'));
            $db->table('class_year_closures')->where('school_class_id', $this->ids['classes'][1])->update(['closed_at' => null, 'closed_by' => null, 'close_reason' => null]);
        });
        $this->put($url, $payload)->assertRedirect();
        $this->tenant(function () use ($entry): void {
            $db = DB::connection('tenant');
            $this->assertSame($this->ids['classes'][1], $db->table('student_enrollments')->where('id', $entry)->value('school_class_id'));
            $this->assertTrue($db->table('audit_logs')->where('auditable_id', $entry)->where('action', 'updated')
                ->whereRaw("before->>'school_class_id' = ?", [$this->ids['classes'][0]])
                ->whereRaw("after->>'school_class_id' = ?", [$this->ids['classes'][1]])->exists());
        });
        $this->put($url, $payload)->assertSessionHasErrors('versao_matricula');
    }

    public function test_m09_janela_legada_incompleta_nao_e_inventada_e_exige_conferencia(): void
    {
        $this->tenant(function (): void {
            $db = DB::connection('tenant');
            $db->transaction(function (): void {
                app(EnrollmentAdmission::class)->create(['id' => (string) Str::uuid(), 'student_id' => $this->ids['student'], 'school_id' => self::ESCOLA_A2,
                    'school_year_id' => $this->ids['year'], 'status' => 'active', 'started_at' => null]);
            });
            try {
                app(EnrollmentAdmission::class)->existing($this->ids['student'], self::ESCOLA_A1, $this->ids['year'], '2027-02-01', (string) Str::uuid());
                $this->fail('A janela legada precisa de conferência.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('matricula', $exception->errors());
            }
            $this->assertNull($db->table('student_enrollments')->where('student_id', $this->ids['student'])->sole()->started_at);
        });
    }
}
