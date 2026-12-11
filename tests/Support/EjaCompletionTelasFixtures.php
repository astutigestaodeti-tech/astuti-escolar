<?php

namespace Tests\Support;

use App\Academics\YearEndResults;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\User;
use App\Security\Totp;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;

trait EjaCompletionTelasFixtures
{
    private function ejaTenant(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(
            $this->municipioA,
            $operation
        );
    }

    private function ejaLogin(
        string $role = 'school_director',
        string $schoolId = self::ESCOLA_A1,
        bool $verify = true,
        bool $otherMunicipality = false,
    ): User {
        $user = $this->criarUsuario(
            Str::uuid()->toString().'@example.invalid'
        );

        $this->vincular(
            $user,
            $otherMunicipality ? $this->municipioB : $this->municipioA,
            $role,
            $role === 'municipal_manager' ? [] : [$schoolId]
        );

        $secret = app(Totp::class)->generateSecret();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->actingAs($user);

        if ($verify) {
            $this->post('/seguranca/segundo-fator/desafio', [
                'code' => app(Totp::class)->at(
                    $secret,
                    now()->getTimestamp()
                ),
            ])->assertRedirect();
        }

        return $user;
    }

    private function ejaBase(
        string $schoolId = self::ESCOLA_A1,
    ): string {
        return '/m/municipio-a/escolas/'.$schoolId.'/eja/conclusao';
    }

    private function ejaFixture(
        bool $withPolicy = true,
        string $confirmationRole = 'both',
        int $classCode = 70,
        bool $closed = true,
        bool $confirmed = true,
        string $schoolId = self::ESCOLA_A1,
        string $studentName = 'Estudante Fictício da EJA',
    ): array {
        return $this->ejaTenant(function () use (
            $withPolicy,
            $confirmationRole,
            $classCode,
            $closed,
            $confirmed,
            $schoolId,
            $studentName,
        ): array {
            $actor = $this->auditFixtureUser->id;

            $year = SchoolYear::query()->firstOrCreate(
                ['year' => 2025],
                [
                    'id' => (string) Str::uuid(),
                    'start_date' => '2025-02-01',
                    'end_date' => '2025-12-18',
                    'status' => 'active',
                ]
            );

            $class = SchoolClass::query()->create([
                'id' => (string) Str::uuid(),
                'school_id' => $schoolId,
                'school_year_id' => $year->id,
                'name' => 'Turma EJA Fictícia '.substr((string) Str::uuid(), 0, 8),
                'stage' => 'Ensino Fundamental',
                'modality' => 'EJA',
                'shift' => 'Noite',
                'status' => 'active',
            ]);

            SchoolClassCensus::query()->updateOrCreate(
                ['school_class_id' => $class->id],
                ['inep_stage_code' => $classCode]
            );

            $student = Student::query()->create([
                'id' => (string) Str::uuid(),
                'full_name' => $studentName,
                'birth_date' => '1995-03-10',
            ]);

            // Código individual nulo: a etapa de turma homogênea
            // vem do Censo, não do campo de multisseriação.
            $entry = StudentEnrollment::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_id' => $schoolId,
                'school_year_id' => $year->id,
                'school_class_id' => $class->id,
                'inep_stage_code' => null,
                'started_at' => '2025-02-01',
                'status' => 'active',
            ]);

            $areas = [
                'lingua-portuguesa' => 'linguagens',
                'matematica' => 'matematica',
                'ciencias' => 'ciencias_natureza',
                'historia' => 'ciencias_humanas',
            ];

            $components = CurricularComponent::query()
                ->whereIn('code', array_keys($areas))
                ->orderBy('code')
                ->get();

            $this->assertCount(4, $components);

            $requirements = $components->map(
                fn (CurricularComponent $component): array => [
                    'unit_id' => (string) Str::uuid(),
                    'component_id' => $component->id,
                    'area' => $areas[$component->code],
                    'module' => 1,
                    'minutes' => 24000,
                ]
            )->all();

            $policy = EjaCompletionPolicy::query()
                ->orderByDesc('version')
                ->first();

            if ($withPolicy && $policy === null) {
                $policy = EjaCompletionPolicy::query()->create([
                    'id' => (string) Str::uuid(),
                    'version' => 1,
                    'inep_stage_code' => 70,
                    'required_minutes' => 96000,
                    'confirmation_role' => $confirmationRole,
                    'normative_reference' => 'Norma municipal fictícia para ensaio da EJA.',
                    'curricular_requirements' => $requirements,
                    'recorded_by' => $actor,
                ]);
            }

            if ($policy !== null) {
                $requirements = $policy->curricular_requirements;
            }

            foreach (AcademicPeriod::query()
                ->where('school_year_id', $year->id)
                ->whereNull('closed_at')
                ->get() as $period) {
                $period->forceFill([
                    'closed_at' => now()->subMinutes(3),
                    'closed_by' => $actor,
                    'close_reason' => 'Fechamento de período fictício',
                ])->save();
            }

            if ($confirmed) {
                $data = app(YearEndResults::class)->forClass($class, false);

                $record = $data['records']->firstWhere(
                    'enrollment.id',
                    $entry->id
                );

                $suggestion = $record['suggestion'] ?? 'cursando';

                StudentFinalResult::query()->create([
                    'id' => (string) Str::uuid(),
                    'school_class_id' => $class->id,
                    'student_enrollment_id' => $entry->id,
                    'suggested_result' => $suggestion,
                    'result' => 'aprovado',
                    'override_reason' => $suggestion === 'aprovado'
                        ? null
                        : 'Decisão acadêmica fictícia para ensaio',
                    'confirmed_by' => $actor,
                    'confirmed_at' => now()->subMinute(),
                    'assessment_policy_id' => $record['policy_id'],
                    'assessment_input_hash' => $record['input_hash'],
                    'assessment_needs_review' => false,
                ]);
            }

            if ($closed) {
                ClassYearClosure::query()
                    ->findOrFail($class->id)
                    ->forceFill([
                        'closed_at' => now(),
                        'closed_by' => $actor,
                        'close_reason' => 'Fechamento fictício da turma',
                    ])->save();
            }

            $prior = StudentPriorSchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_year' => 2024,
                'school_stage' => 'EJA - Ensino Fundamental - anos finais',
                'school_name' => 'Escola Anterior Fictícia',
                'city' => 'Monte Sereno',
                'state' => 'SP',
                'result' => 'Aprovado',
                'attendance_percent' => 90,
                'component_grades' => $components->mapWithKeys(
                    fn (CurricularComponent $component): array => [
                        $component->name => '8,0',
                    ]
                )->all(),
                'source_type' => 'historico',
                'source_reference' => 'HISTORICO-FICTICIO-EJA',
                'workload_hours' => '1600.00',
                'recorded_by' => $actor,
                'updated_by' => $actor,
            ]);

            $prior->forceFill([
                'confirmed_by' => $actor,
                'confirmed_at' => now(),
                'revision_reason' => 'Conferência documental fictícia',
                'updated_by' => $actor,
            ])->save();

            return [
                'student' => $student->id,
                'enrollment' => $entry->id,
                'class' => $class->id,
                'year' => $year->id,
                'policy' => $policy?->id,
                'requirements' => $requirements,
                'prior' => $prior->id,
                'sources' => collect($requirements)->mapWithKeys(
                    fn (array $unit): array => [
                        $unit['unit_id'] => 'estudos_anteriores:'.$prior->id,
                    ]
                )->all(),
            ];
        });
    }

    private function ejaPayload(
        array $fixture,
        int $version = 0,
    ): array {
        return [
            'policy_id' => $fixture['policy'],
            'expected_version' => $version,
            'decision' => 'reconhecida',
            'reason_code' => 'integralizacao_confirmada',
            'completed_on' => '2025-12-18',
            'sources' => $fixture['sources'],
            'ciencia' => '1',
        ];
    }
}
