<?php

namespace Tests\Feature\Documents;

use App\Academics\YearEndResults;
use App\Documents\EjaCompletionRecords;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\IssuedDocument;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEjaCompletionVersion;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use App\Security\Totp;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\TwoMunicipalityTestCase;
use Throwable;

final class EjaCompletionRecordsTest extends TwoMunicipalityTestCase
{
    public function test_grava_decisao_reconhecida_sem_emitir_certificado(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $version = $this->recognize($request, $fixture);

            $this->assertSame(1, $version->version);
            $this->assertNull($version->previous_version_id);
            $this->assertSame('reconhecida', $version->decision);
            $this->assertSame(70, $version->inep_stage_code);
            $this->assertSame(96000, $version->required_minutes);
            $this->assertSame(96000, $version->recognized_minutes);
            $this->assertSame('2025-12-18', $version->completed_on->toDateString());
            $this->assertSame($request->user()->id, $version->confirmed_by);
            $this->assertNotNull($version->confirmed_at);
            $this->assertCount(4, $version->recognized_units);
            $this->assertMatchesRegularExpression(
                '/\A[0-9a-f]{64}\z/D',
                $version->evidence_sha256
            );

            foreach ($version->recognized_units as $unit) {
                $this->assertSame('estudos_anteriores', $unit['source_type']);
                $this->assertSame($fixture['prior_id'], $unit['source_id']);
                $this->assertSame(24000, $unit['minutes']);
                $this->assertArrayNotHasKey('source_reference', $unit);
                $this->assertArrayNotHasKey('student_name', $unit);
                $this->assertArrayNotHasKey('grade', $unit);
            }

            $this->assertSame(
                0,
                IssuedDocument::query()
                    ->where('student_id', $fixture['student_id'])
                    ->count()
            );

            $audit = DB::connection('tenant')
                ->table('audit_logs')
                ->where('action', 'academic.eja_completion.recognized')
                ->where('auditable_id', $version->id)
                ->sole();

            $this->assertSame($request->user()->id, $audit->user_id);
            $this->assertNull($audit->before);
            $this->assertNull($audit->after);
        });
    }

    public function test_reconhece_componentes_da_rede_com_resultado_e_matriz_identificados(): void
    {
        $request = $this->requestFor('school_secretary');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(network: true);

            $version = $this->recognize($request, $fixture);

            $this->assertSame(96000, $version->recognized_minutes);

            foreach ($version->recognized_units as $unit) {
                $this->assertSame('rede', $unit['source_type']);
                $this->assertSame($fixture['enrollment_id'], $unit['source_id']);
                $this->assertNotNull($unit['matrix_id']);
                $this->assertSame(1, $unit['source_revision']);
            }
        });
    }

    public function test_recusa_reconhecimento_abaixo_de_1600_horas(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $fixture['selections'] = array_slice(
                $fixture['selections'],
                0,
                3
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_grava_nao_reconhecimento_com_carga_parcial(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $version = app(EjaCompletionRecords::class)->confirm(
                $request,
                self::ESCOLA_A1,
                $fixture['enrollment_id'],
                0,
                'nao_reconhecida',
                'carga_insuficiente',
                null,
                array_slice($fixture['selections'], 0, 3)
            );

            $this->assertSame('nao_reconhecida', $version->decision);
            $this->assertSame(72000, $version->recognized_minutes);
            $this->assertNull($version->completed_on);
        });
    }

    public function test_recusa_unidade_duplicada(): void
    {
        $request = $this->requestFor('school_secretary');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $fixture['selections'][] = $fixture['selections'][0];

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_recusa_carga_maior_que_a_fonte_documentada(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(priorHours: '1200.00');

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    #[DataProvider('excludedStages')]
    public function test_recusa_codigo_fora_do_escopo(
        int $classCode,
        ?int $enrollmentCode,
    ): void {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use (
            $request,
            $classCode,
            $enrollmentCode,
        ): void {
            $fixture = $this->fixture(
                classCode: $classCode,
                enrollmentCode: $enrollmentCode
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'enrollment_id'
            );

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public static function excludedStages(): array
    {
        return [
            // A matrícula só aceita etapa individual de turma multisseriada
            // (student_enrollments_inep_stage_code_chk); na EJA ela fica nula.
            'anos iniciais' => [69, null],
            'ensino medio' => [71, null],
            'multietapas sem etapa individual' => [72, null],
            'fic integrado fundamental' => [73, null],
            'regular' => [41, 41],
            'turma 70 com etapa individual divergente' => [70, 41],
        ];
    }

    public function test_recusa_sem_resultado_confirmado(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(
                confirmed: false,
                closed: true
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    public function test_recusa_turma_aberta(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(
                confirmed: true,
                closed: false
            );

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    public function test_recusa_resultado_marcado_para_revisao(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(needsReview: true);

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                ValidationException::class,
                'recognized_units'
            );
        });
    }

    public function test_recusa_professor_e_gestao_municipal(): void
    {
        $teacher = $this->requestFor('teacher');
        $manager = $this->requestFor('municipal_manager');

        $this->inTenant(function () use ($teacher, $manager): void {
            $fixture = $this->fixture();

            foreach ([$teacher, $manager] as $request) {
                $this->rejects(
                    fn () => $this->recognize($request, $fixture),
                    AuthorizationException::class
                );
            }

            $this->assertSame(
                0,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_recusa_sem_segundo_fator_recente(): void
    {
        $request = $this->requestFor(
            'school_director',
            verified: false
        );

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                HttpException::class,
                status: 403
            );
        });
    }

    public function test_recusa_segundo_fator_expirado(): void
    {
        $request = $this->requestFor('school_director');

        $this->travel(16)->minutes();

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                HttpException::class,
                status: 403
            );
        });
    }

    public function test_configuracao_municipal_pode_restringir_autoridade(): void
    {
        $secretary = $this->requestFor('school_secretary');
        $director = $this->requestFor('school_director');

        $this->inTenant(function () use ($secretary, $director): void {
            $fixture = $this->fixture(
                confirmationRole: 'school_director'
            );

            $this->rejects(
                fn () => $this->recognize($secretary, $fixture),
                AuthorizationException::class
            );

            $version = $this->recognize($director, $fixture);

            $this->assertSame($director->user()->id, $version->confirmed_by);
        });
    }

    public function test_configuracao_municipal_pode_exigir_1800_horas(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(
                requiredMinutes: 108000,
                priorHours: '1800.00'
            );

            $version = $this->recognize($request, $fixture);

            $this->assertSame(108000, $version->required_minutes);
            $this->assertSame(108000, $version->recognized_minutes);
        });
    }

    public function test_sem_configuracao_municipal_nao_confirma(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture(withPolicy: false);

            $this->rejects(
                fn () => $this->recognize($request, $fixture),
                AuthorizationException::class
            );
        });
    }

    public function test_outra_escola_e_outro_municipio_nao_acessam_decisao(): void
    {
        $director = $this->requestFor('school_director');
        $otherSchool = $this->requestFor(
            'school_director',
            schoolId: self::ESCOLA_A2
        );
        $otherMunicipality = $this->requestFor(
            'school_director',
            schoolId: self::ESCOLA_B1,
            municipalityB: true
        );

        $this->inTenant(function () use (
            $director,
            $otherSchool,
            $otherMunicipality,
        ): void {
            $fixture = $this->fixture();
            $version = $this->recognize($director, $fixture);
            $service = app(EjaCompletionRecords::class);

            $this->assertSame(
                $version->id,
                $service->latestForSchool(
                    $director,
                    self::ESCOLA_A1,
                    $fixture['student_id']
                )?->id
            );

            foreach ([$otherSchool, $otherMunicipality] as $request) {
                $this->rejects(
                    fn () => $service->latestForSchool(
                        $request,
                        self::ESCOLA_A1,
                        $fixture['student_id']
                    ),
                    AuthorizationException::class
                );

                $this->rejects(
                    fn () => $this->recognize($request, $fixture),
                    AuthorizationException::class
                );
            }

            $this->rejects(
                fn () => $service->latestForSchool(
                    $otherSchool,
                    self::ESCOLA_A2,
                    $fixture['student_id']
                ),
                HttpException::class,
                status: 404
            );
        });
    }

    public function test_nova_versao_encadeia_anterior_e_hash_e_deterministico(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $first = $this->recognize($request, $fixture);

            $fixture['selections'] = array_reverse(
                $fixture['selections']
            );

            $second = $this->recognize(
                $request,
                $fixture,
                expectedVersion: 1
            );

            $this->assertSame(2, $second->version);
            $this->assertSame(1, $second->previous_version_number);
            $this->assertSame($first->id, $second->previous_version_id);
            $this->assertSame($first->evidence_sha256, $second->evidence_sha256);
            $this->assertSame($first->recognized_units, $second->recognized_units);
            $this->assertSame(
                2,
                StudentEjaCompletionVersion::query()->count()
            );

            $this->rejects(
                fn () => $this->recognize(
                    $request,
                    $fixture,
                    expectedVersion: 1
                ),
                ValidationException::class,
                'expected_version'
            );
        });
    }

    public function test_nova_versao_pode_nao_reconhecer_conclusao_anterior(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();

            $first = $this->recognize($request, $fixture);

            $second = app(EjaCompletionRecords::class)->confirm(
                $request,
                self::ESCOLA_A1,
                $fixture['enrollment_id'],
                1,
                'nao_reconhecida',
                'revisao_academica',
                null,
                []
            );

            $this->assertSame('nao_reconhecida', $second->decision);
            $this->assertSame($first->id, $second->previous_version_id);
            $this->assertSame(0, $second->recognized_minutes);
            $this->assertNull($second->completed_on);
            $this->assertSame('reconhecida', $first->refresh()->decision);
        });
    }

    public function test_banco_recusa_update_delete_e_revisao_fora_da_cadeia(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();
            $version = $this->recognize($request, $fixture);
            $db = DB::connection('tenant');

            $this->rejects(
                fn () => $db->transaction(
                    fn () => $db->table('student_eja_completion_versions')
                        ->where('id', $version->id)
                        ->update(['recognized_minutes' => 120000])
                ),
                QueryException::class,
                sqlState: '23514'
            );

            $this->rejects(
                fn () => $db->transaction(
                    fn () => $db->table('student_eja_completion_versions')
                        ->where('id', $version->id)
                        ->delete()
                ),
                QueryException::class,
                sqlState: '23514'
            );

            $this->rejects(
                fn () => $db->transaction(
                    fn () => StudentEjaCompletionVersion::query()->create([
                        ...$version->only([
                            'student_id',
                            'school_id',
                            'school_year_id',
                            'student_enrollment_id',
                            'policy_id',
                            'inep_stage_code',
                            'decision',
                            'required_minutes',
                            'recognized_minutes',
                            'completed_on',
                            'recognized_units',
                            'evidence_sha256',
                            'reason_code',
                            'confirmed_by',
                        ]),
                        'id' => (string) Str::uuid(),
                        'version' => 3,
                        'previous_version_id' => $version->id,
                    ])
                ),
                QueryException::class,
                sqlState: '23514'
            );

            $this->assertSame(
                96000,
                $version->refresh()->recognized_minutes
            );

            $this->assertSame(
                1,
                StudentEjaCompletionVersion::query()->count()
            );
        });
    }

    public function test_banco_recusa_configuracao_abaixo_do_piso(): void
    {
        $this->inTenant(function (): void {
            $fixture = $this->fixture();
            $db = DB::connection('tenant');

            $this->rejects(
                fn () => $db->transaction(
                    fn () => EjaCompletionPolicy::query()->create([
                        'id' => (string) Str::uuid(),
                        'version' => 2,
                        'inep_stage_code' => 70,
                        'required_minutes' => 95999,
                        'confirmation_role' => 'both',
                        'normative_reference' => 'Norma municipal fictícia',
                        'curricular_requirements' => $fixture['requirements'],
                        'recorded_by' => $this->auditFixtureUser->id,
                    ])
                ),
                QueryException::class,
                sqlState: '23514'
            );
        });
    }

    public function test_down_recusa_reversao_com_registro_preservado(): void
    {
        $request = $this->requestFor('school_director');

        $this->inTenant(function () use ($request): void {
            $fixture = $this->fixture();
            $version = $this->recognize($request, $fixture);

            $migration = require database_path(
                'migrations/tenant/2026_12_11_000097_create_student_eja_completion_versions.php'
            );

            $this->rejects(
                fn () => DB::connection('tenant')->transaction(
                    fn () => $migration->down()
                ),
                RuntimeException::class
            );

            $this->assertTrue(
                StudentEjaCompletionVersion::query()
                    ->whereKey($version->id)
                    ->exists()
            );
        });
    }

    /**
     * Cada cenário reverte todos os seus dados no tenant descartável.
     * Não altera a rotina compartilhada de limpeza, não suspende
     * gatilhos e não usa TRUNCATE.
     */
    private function inTenant(callable $callback): void
    {
        app(TenantContext::class)->runFor(
            $this->municipioA,
            function () use ($callback): void {
                $db = DB::connection('tenant');

                if (! preg_match(
                    '/\A[a-z0-9_]+_test\z/D',
                    $db->getDatabaseName()
                )) {
                    throw new RuntimeException('Teste exige banco descartável.');
                }

                $level = $db->transactionLevel();
                $db->beginTransaction();

                try {
                    $callback();
                } finally {
                    $db->rollBack($level);
                }
            }
        );
    }

    private function requestFor(
        string $role,
        string $schoolId = self::ESCOLA_A1,
        bool $verified = true,
        bool $municipalityB = false,
    ): Request {
        $user = $this->criarUsuario(
            Str::uuid()->toString().'@example.invalid'
        );

        $this->vincular(
            $user,
            $municipalityB ? $this->municipioB : $this->municipioA,
            $role,
            $role === 'municipal_manager' ? [] : [$schoolId]
        );

        $user->forceFill([
            'two_factor_secret' => app(Totp::class)->generateSecret(),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $request = Request::create('/teste-interno-eja', 'POST');

        $session = new Store(
            'eja-test',
            new ArraySessionHandler(120)
        );

        $session->start();

        $request->setLaravelSession($session);
        $request->setUserResolver(fn () => $user);

        if ($verified) {
            app(TwoFactorSession::class)->markVerified($request, $user);
        }

        return $request;
    }

    private function fixture(
        int $classCode = 70,
        ?int $enrollmentCode = null,
        bool $confirmed = true,
        bool $closed = true,
        bool $needsReview = false,
        bool $network = false,
        bool $withPolicy = true,
        int $requiredMinutes = 96000,
        string $priorHours = '1600.00',
        string $confirmationRole = 'both',
    ): array {
        $actorId = $this->auditFixtureUser->id;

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
            'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year->id,
            'name' => 'Turma Fictícia '.Str::uuid()->toString(),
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
            'full_name' => 'Estudante Fictício Integralização',
            'birth_date' => '1995-03-10',
        ]);

        $entry = StudentEnrollment::query()->create([
            'id' => (string) Str::uuid(),
            'student_id' => $student->id,
            'school_id' => self::ESCOLA_A1,
            'school_year_id' => $year->id,
            'school_class_id' => $class->id,
            'inep_stage_code' => $enrollmentCode,
            'started_at' => '2025-02-01',
            'status' => 'active',
        ]);

        $areaByCode = [
            'lingua-portuguesa' => 'linguagens',
            'matematica' => 'matematica',
            'ciencias' => 'ciencias_natureza',
            'historia' => 'ciencias_humanas',
        ];

        $components = CurricularComponent::query()
            ->whereIn('code', array_keys($areaByCode))
            ->orderBy('code')
            ->get();

        $this->assertCount(4, $components);

        $requirements = $components->map(
            fn (CurricularComponent $component): array => [
                'unit_id' => (string) Str::uuid(),
                'component_id' => $component->id,
                'area' => $areaByCode[$component->code],
                'module' => 1,
                'minutes' => intdiv($requiredMinutes, 4),
            ]
        )->values()->all();

        if ($withPolicy) {
            EjaCompletionPolicy::query()->create([
                'id' => (string) Str::uuid(),
                'version' => 1,
                'inep_stage_code' => 70,
                'required_minutes' => $requiredMinutes,
                'confirmation_role' => $confirmationRole,
                'normative_reference' => 'Norma municipal fictícia de Monte Sereno',
                'curricular_requirements' => $requirements,
                'recorded_by' => $actorId,
            ]);
        }

        $periods = AcademicPeriod::query()
            ->where('school_year_id', $year->id)
            ->orderBy('number')
            ->get();

        $this->assertCount(4, $periods);

        if ($network) {
            $matrix = CurriculumMatrix::query()->create([
                'id' => (string) Str::uuid(),
                'school_year_id' => $year->id,
                'inep_stage_code' => 70,
                'version' => 1,
                'components' => $components->map(
                    fn (CurricularComponent $component): array => [
                        'component_id' => $component->id,
                        'name' => $component->name,
                        'hours' => intdiv($requiredMinutes, 240),
                    ]
                )->all(),
                'created_by' => $actorId,
                'created_at' => now(),
            ]);

            $counts = $components->mapWithKeys(
                fn (CurricularComponent $component): array => [
                    $component->id => [2, 2, 2, 2, 2, 0, 0],
                ]
            )->all();

            WeeklyLessonSchedule::query()->create([
                'id' => (string) Str::uuid(),
                'school_class_id' => $class->id,
                'curriculum_matrix_id' => $matrix->id,
                'version' => 1,
                'starts_on' => '2025-02-01',
                'ends_on' => '2025-12-18',
                'lesson_minutes' => 60,
                'weekly_counts' => $counts,
                'created_by' => $actorId,
                'created_at' => now(),
                'reason' => 'Vigência retroativa exclusivamente fictícia',
            ]);

            foreach ($periods as $period) {
                foreach ($components as $component) {
                    GradeEntry::query()->create([
                        'id' => (string) Str::uuid(),
                        'student_enrollment_id' => $entry->id,
                        'school_class_id' => $class->id,
                        'academic_period_id' => $period->id,
                        'curricular_component_id' => $component->id,
                        'grade' => 8,
                        'absences' => 0,
                        'recorded_by' => $actorId,
                        'updated_by' => $actorId,
                    ]);
                }
            }
        }

        foreach ($periods as $period) {
            $period->forceFill([
                'closed_at' => now()->subMinutes(2),
                'closed_by' => $actorId,
                'close_reason' => 'Fechamento fictício do período',
            ])->save();
        }

        if ($confirmed) {
            $data = app(YearEndResults::class)->forClass($class, false);

            $record = $data['records']->firstWhere(
                'enrollment.id',
                $entry->id
            );

            $this->assertNotNull($record);

            $suggested = $record['suggestion'] ?? 'cursando';

            StudentFinalResult::query()->create([
                'id' => (string) Str::uuid(),
                'school_class_id' => $class->id,
                'student_enrollment_id' => $entry->id,
                'suggested_result' => $suggested,
                'result' => 'aprovado',
                'override_reason' => $suggested === 'aprovado'
                    ? null
                    : 'Decisão acadêmica exclusivamente fictícia',
                'confirmed_by' => $actorId,
                'confirmed_at' => now()->subMinute(),
                'assessment_policy_id' => $record['policy_id'],
                'assessment_input_hash' => $record['input_hash'],
                'assessment_needs_review' => $needsReview,
            ]);
        }

        if ($closed) {
            ClassYearClosure::query()
                ->findOrFail($class->id)
                ->forceFill([
                    'closed_at' => now(),
                    'closed_by' => $actorId,
                    'close_reason' => 'Fechamento fictício da turma',
                ])->save();
        }

        $prior = null;

        if (! $network) {
            $grades = $components->mapWithKeys(
                fn (CurricularComponent $component): array => [
                    $component->name => '8,0',
                ]
            )->all();

            $prior = StudentPriorSchoolYear::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $student->id,
                'school_year' => 2024,
                'school_stage' => 'EJA - Ensino Fundamental',
                'school_name' => 'Escola Anterior Fictícia',
                'city' => 'Monte Sereno',
                'state' => 'SP',
                'result' => 'Aprovado',
                'attendance_percent' => 90,
                'component_grades' => $grades,
                'source_type' => 'historico',
                'source_reference' => 'HISTORICO-FICTICIO-001',
                'workload_hours' => $priorHours,
                'recorded_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            $prior->forceFill([
                'confirmed_by' => $actorId,
                'confirmed_at' => now(),
                'revision_reason' => 'Conferência exclusivamente fictícia',
                'updated_by' => $actorId,
            ])->save();

            $prior->refresh();
        }

        $selections = array_map(
            fn (array $unit): array => [
                'unit_id' => $unit['unit_id'],
                'source_type' => $network ? 'rede' : 'estudos_anteriores',
                'source_id' => $network ? $entry->id : $prior->id,
            ],
            $requirements
        );

        return [
            'student_id' => $student->id,
            'enrollment_id' => $entry->id,
            'prior_id' => $prior?->id,
            'requirements' => $requirements,
            'selections' => $selections,
        ];
    }

    private function recognize(
        Request $request,
        array $fixture,
        int $expectedVersion = 0,
    ): StudentEjaCompletionVersion {
        return app(EjaCompletionRecords::class)->confirm(
            $request,
            self::ESCOLA_A1,
            $fixture['enrollment_id'],
            $expectedVersion,
            'reconhecida',
            'integralizacao_confirmada',
            '2025-12-18',
            $fixture['selections']
        );
    }

    private function rejects(
        callable $action,
        string $exceptionClass,
        ?string $field = null,
        ?int $status = null,
        ?string $sqlState = null,
    ): void {
        try {
            $action();
        } catch (Throwable $exception) {
            $this->assertInstanceOf(
                $exceptionClass,
                $exception
            );

            if ($field !== null) {
                $this->assertInstanceOf(
                    ValidationException::class,
                    $exception
                );

                $this->assertArrayHasKey(
                    $field,
                    $exception->errors()
                );
            }

            if ($status !== null) {
                $this->assertInstanceOf(
                    HttpException::class,
                    $exception
                );

                $this->assertSame(
                    $status,
                    $exception->getStatusCode()
                );
            }

            if ($sqlState !== null) {
                $this->assertInstanceOf(
                    QueryException::class,
                    $exception
                );

                $this->assertSame(
                    $sqlState,
                    (string) $exception->getCode()
                );
            }

            return;
        }

        $this->fail(
            'A operação deveria ter sido recusada por '.$exceptionClass.'.'
        );
    }
}
