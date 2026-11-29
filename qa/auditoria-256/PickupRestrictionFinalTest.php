<?php

namespace Tests\Feature\Students;

use App\Models\Tenant\AuditLog;
use App\Models\Tenant\Guardian;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentExit;
use App\Models\Tenant\StudentGuardian;
use App\Models\Tenant\StudentPickupAuthorization;
use App\Models\User;
use App\Security\Totp;
use App\Students\PickupRestriction;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\TwoMunicipalityTestCase;

class PickupRestrictionFinalTest extends TwoMunicipalityTestCase
{
    private const SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /** @var array<string, string> */
    private array $ids;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ids = $this->inMunicipality(function (): array {
            $year = SchoolYear::query()->create(['id' => (string) Str::uuid(), 'year' => 2027, 'start_date' => '2027-02-01', 'end_date' => '2027-12-18', 'status' => 'active']);
            $make = function (string $name, string $school) use ($year): string {
                $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => $name, 'ra' => '000'.random_int(100000000, 999999999).'-1/SP']);
                StudentEnrollment::query()->create(['id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => $school, 'school_year_id' => $year->id, 'status' => 'active']);

                return $student->id;
            };

            $ids = [
                'aluno' => $make('Lívia Fictícia da Saída', self::ESCOLA_A1),
                'sem_autorizados' => $make('Otávio Fictício Sem Ninguém', self::ESCOLA_A1),
                'outra_escola' => $make('Lívia Fictícia de Outra Escola', self::ESCOLA_A2),
            ];
            $mae = Guardian::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Marta Fictícia Mãe', 'phone' => '11987654321']);
            StudentGuardian::query()->create(['id' => (string) Str::uuid(), 'student_id' => $ids['aluno'], 'guardian_id' => $mae->id, 'relationship' => 'mother', 'is_primary_contact' => true]);
            $ids['mae'] = $mae->id;
            $ids['vizinha'] = StudentPickupAuthorization::query()->create(['id' => (string) Str::uuid(), 'student_id' => $ids['aluno'], 'full_name' => 'Vera Fictícia Vizinha', 'relationship' => 'Vizinha', 'phone' => '11955554444', 'document' => 'RG 00.000.000-0'])->id;
            $ids['vencida'] = StudentPickupAuthorization::query()->create(['id' => (string) Str::uuid(), 'student_id' => $ids['aluno'], 'full_name' => 'Ivo Fictício Vencido', 'relationship' => 'Tio', 'phone' => '11944443333', 'expires_at' => today()->subDay()])->id;

            return $ids;
        });
    }

    private function inMunicipality(callable $callback): mixed
    {
        return app(TenantContext::class)->runFor($this->municipioA, $callback);
    }

    private function user(string $role, array $schools): User
    {
        $user = $this->criarUsuario((string) Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, $schools);
        $user->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at(self::SECRET, now()->getTimestamp())])->assertRedirect();

        return $user;
    }

    private function url(string $school = self::ESCOLA_A1): string
    {
        return '/m/municipio-a/escolas/'.$school.'/saida';
    }

    private function restrictionUrl(?string $student = null): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.($student ?? $this->ids['aluno']).'/restricoes-retirada';
    }

    private function candidateTokens(): array
    {
        return $this->inMunicipality(function (): array {
            $service = app(PickupRestriction::class);
            $student = $this->ids['aluno'];
            $link = StudentGuardian::query()->where('student_id', $student)->where('guardian_id', $this->ids['mae'])->with('guardian')->sole();
            return [
                $service->token($student, $link),
                $service->token($student, StudentPickupAuthorization::query()->findOrFail($this->ids['vizinha'])),
                $service->token($student, StudentPickupAuthorization::query()->findOrFail($this->ids['vencida'])),
            ];
        });
    }

    private function restrictionIds(): array
    {
        return $this->inMunicipality(fn () => DB::connection('tenant')->table('student_pickup_restrictions')->where('student_id', $this->ids['aluno'])->pluck('id')->all());
    }

    public function test_multiplas_restricoes_exigem_conferencia_em_cada_uma_e_preservam_bloqueios(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        [$blocked, $allowed, $expired] = $this->candidateTokens();
        $base = $this->restrictionUrl();
        $exit = $this->url().'/'.$this->ids['aluno'];
        $this->post($base, ['target' => $blocked, 'confirmed' => '1'])->assertRedirect($base);
        $first = $this->restrictionIds()[0];
        $this->post($base, ['target' => $expired, 'confirmed' => '1'])->assertRedirect($base);
        $second = array_values(array_diff($this->restrictionIds(), [$first]))[0];
        $this->post($base.'/'.$first.'/conferir', ['target' => $expired, 'confirmed' => '1'])->assertSessionHasErrors('target');
        $this->post($base.'/'.$first.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertRedirect($base);
        $this->post($exit, ['pessoa' => 'authorization:'.$this->ids['vizinha']])->assertSessionHasErrors('pessoa');
        $this->post($base.'/'.$second.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertRedirect($base);
        $this->post($exit, ['pessoa' => 'authorization:'.$this->ids['vizinha']])->assertRedirect($this->url());
        $this->post($base.'/'.$second.'/encerrar', ['confirmed' => '1'])->assertRedirect($base);
        $this->post($exit, ['pessoa' => 'guardian:'.$this->ids['mae']])->assertSessionHasErrors('pessoa');
        $this->post($base.'/'.$first.'/limpar-conferencias', ['confirmed' => '1'])->assertRedirect($base);
        $this->post($exit, ['pessoa' => 'authorization:'.$this->ids['vizinha']])->assertSessionHasErrors('pessoa');
        $this->inMunicipality(function (): void {
            $this->assertSame(1, StudentExit::query()->count());
            $this->assertSame(1, AuditLog::query()->where('action', 'student_exit.recorded')->count());
            $this->assertSame(1, DB::connection('tenant')->table('student_pickup_restrictions')->whereNull('closed_at')->count());
        });
    }

    public function test_recadastro_e_token_desatualizado_nao_herdam_conferencia(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        [$blocked, $allowed] = $this->candidateTokens();
        $base = $this->restrictionUrl();
        $exit = $this->url().'/'.$this->ids['aluno'];
        $this->post($base, ['target' => $blocked, 'confirmed' => '1'])->assertRedirect($base);
        $id = $this->restrictionIds()[0];
        $this->post($base.'/'.$id.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertRedirect($base);
        $duplicate = $this->inMunicipality(function (): string {
            $guardian = Guardian::query()->findOrFail($this->ids['mae']);
            $guardian->update(['full_name' => 'Marta Fictícia Alterada']);
            $link = StudentGuardian::query()->where('student_id', $this->ids['aluno'])->where('guardian_id', $guardian->id)->sole();
            $relation = $link->relationship;
            $link->delete();
            StudentGuardian::query()->create(['id' => (string) Str::uuid(), 'student_id' => $this->ids['aluno'], 'guardian_id' => $guardian->id, 'relationship' => $relation]);
            $person = StudentPickupAuthorization::query()->findOrFail($this->ids['vizinha']);
            $person->update(['phone' => '11999998888']);
            return StudentPickupAuthorization::query()->create(['id' => (string) Str::uuid(), 'student_id' => $this->ids['aluno'], 'full_name' => $guardian->full_name, 'phone' => $guardian->phone])->id;
        });
        $this->post($base.'/'.$id.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertSessionHasErrors('target');
        foreach (['guardian:'.$this->ids['mae'], 'authorization:'.$this->ids['vizinha'], 'authorization:'.$duplicate] as $candidate) {
            $this->post($exit, ['pessoa' => $candidate])->assertSessionHasErrors('pessoa');
        }
        $this->assertSame(0, $this->inMunicipality(fn (): int => StudentExit::query()->count()));
        [, $fresh] = $this->candidateTokens();
        $this->post($base.'/'.$id.'/conferir', ['target' => $fresh, 'confirmed' => '1'])->assertRedirect($base);
        $this->post($exit, ['pessoa' => 'authorization:'.$this->ids['vizinha']])->assertRedirect($this->url());
    }

    public function test_escopo_de_restricao_e_aluno_impede_gravacoes_cruzadas(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        [$blocked, $allowed] = $this->candidateTokens();
        $base = $this->restrictionUrl();
        $other = $this->restrictionUrl($this->ids['sem_autorizados']);
        $this->post($base, ['target' => $blocked, 'confirmed' => '1'])->assertRedirect($base);
        $id = $this->restrictionIds()[0];
        $this->post($other, ['target' => $blocked, 'confirmed' => '1'])->assertSessionHasErrors('target');
        $this->post($other.'/'.$id.'/encerrar', ['confirmed' => '1'])->assertNotFound();
        $this->post($other.'/'.$id.'/limpar-conferencias', ['confirmed' => '1'])->assertNotFound();
        $this->post($other.'/'.$id.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertSessionHasErrors('target');
        $this->post($this->restrictionUrl($this->ids['outra_escola']), ['target' => 'unknown', 'confirmed' => '1'])->assertNotFound();
        $this->post(str_replace('municipio-a', 'municipio-b', $base), ['target' => 'unknown', 'confirmed' => '1'])->assertForbidden();
        $this->inMunicipality(function (): void {
            $this->assertSame(1, DB::connection('tenant')->table('student_pickup_restrictions')->count());
            $this->assertSame(1, AuditLog::query()->where('action', 'like', 'pickup_restriction.%')->count());
            $this->assertNull(DB::connection('tenant')->table('student_pickup_restrictions')->sole()->closed_at);
        });
    }

    public function test_falha_auditoria_reverte_as_quatro_operacoes_de_restricao(): void
    {
        $this->user('school_director', [self::ESCOLA_A1]);
        [$blocked, $allowed] = $this->candidateTokens();
        $base = $this->restrictionUrl();
        $failAction = null;
        AuditLog::creating(function (AuditLog $log) use (&$failAction): void {
            if ($log->action === $failAction) {
                throw new RuntimeException('Falha sintética da auditoria de restrição');
            }
        });
        $checkRollback = function (string $action, string $url, array $payload) use (&$failAction): void {
            $snapshot = fn () => $this->inMunicipality(fn () => [
                DB::connection('tenant')->table('student_pickup_restrictions')->orderBy('id')->get()->toJson(),
                AuditLog::query()->where('action', 'like', 'pickup_restriction.%')->count(),
            ]);
            $before = $snapshot();
            $failAction = $action;
            $this->withoutExceptionHandling();
            try {
                $this->post($url, $payload);
                $this->fail('A falha de auditoria deveria abortar a alteração.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Falha sintética da auditoria de restrição', $exception->getMessage());
            } finally {
                $failAction = null;
                $this->withExceptionHandling();
            }
            $this->assertSame($before, $snapshot());
        };
        $checkRollback('pickup_restriction.created', $base, ['target' => $blocked, 'confirmed' => '1']);
        $this->post($base, ['target' => $blocked, 'confirmed' => '1'])->assertRedirect($base);
        $id = $this->restrictionIds()[0];
        $checkRollback('pickup_restriction.candidate_verified', $base.'/'.$id.'/conferir', ['target' => $allowed, 'confirmed' => '1']);
        $this->post($base.'/'.$id.'/conferir', ['target' => $allowed, 'confirmed' => '1'])->assertRedirect($base);
        $checkRollback('pickup_restriction.candidates_cleared', $base.'/'.$id.'/limpar-conferencias', ['confirmed' => '1']);
        $checkRollback('pickup_restriction.closed', $base.'/'.$id.'/encerrar', ['confirmed' => '1']);
    }
}
