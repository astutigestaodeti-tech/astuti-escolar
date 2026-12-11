<?php

namespace Tests\Support;

use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

trait CertificadoTelasFixtures
{
    private function certificadoFixture(bool $confirmed = true, string $className = '9º Ano A', string $stage = 'Ensino Fundamental', string $result = 'aprovado'): array
    {
        return app(TenantContext::class)->runFor($this->municipioA, function () use ($confirmed, $className, $stage, $result): array {
            $year = SchoolYear::query()->firstOrCreate(['year' => 2027], [
                'id' => (string) Str::uuid(), 'start_date' => '2027-02-01',
                'end_date' => '2027-12-18', 'status' => 'active',
            ]);
            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(), 'school_id' => self::ESCOLA_A1, 'school_year_id' => $year->id,
                'name' => $className, 'stage' => $stage, 'modality' => 'Regular',
                'shift' => 'Manhã', 'status' => 'active',
            ]);
            $student = Student::query()->create(['id' => (string) Str::uuid(), 'full_name' => 'Estudante Fictício Certificado', 'birth_date' => '2013-03-10', 'birthplace_city' => 'Monte Sereno', 'birthplace_state' => 'SP', 'ra' => strtoupper(substr(str_replace('-', '', (string) Str::uuid()), 0, 12))]);
            $entry = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(), 'student_id' => $student->id, 'school_id' => self::ESCOLA_A1,
                'school_year_id' => $year->id, 'school_class_id' => $class->id, 'status' => 'active',
            ]);
            if ($confirmed) {
                StudentFinalResult::query()->create([
                    'id' => (string) Str::uuid(), 'school_class_id' => $class->id,
                    'student_enrollment_id' => $entry->id, 'result' => $result, 'suggested_result' => $result,
                    'confirmed_by' => $this->auditFixtureUser->id, 'confirmed_at' => now(),
                ]);
                ClassYearClosure::query()->findOrFail($class->id)->forceFill([
                    'closed_at' => now(), 'closed_by' => $this->auditFixtureUser->id, 'close_reason' => 'Fechamento fictício',
                ])->save();
            }

            return [$student->id, $entry->id];
        });
    }

    private function entrarCertificado(string $role = 'school_secretary', string $school = self::ESCOLA_A1): void
    {
        $user = $this->criarUsuario(Str::uuid().'@example.invalid');
        $this->vincular($user, $this->municipioA, $role, [$school]);
        $secret = app(Totp::class)->generateSecret();
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now()])->save();
        $this->actingAs($user)->post('/seguranca/segundo-fator/desafio', ['code' => app(Totp::class)->at($secret, now()->getTimestamp())])->assertRedirect();
    }

    private function certificadoBase(string $student): string
    {
        return '/m/municipio-a/escolas/'.self::ESCOLA_A1.'/alunos/'.$student.'/certificados';
    }
}
