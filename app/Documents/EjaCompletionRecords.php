<?php

namespace App\Documents;

use App\Audit\AuditTrail;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\EjaCompletionPolicy;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\SchoolClassCensus;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\Student;
use App\Models\Tenant\StudentEjaCompletionVersion;
use App\Models\Tenant\StudentEnrollment;
use App\Models\User;
use App\Security\TwoFactorSession;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class EjaCompletionRecords
{
    private const LOCK_NAMESPACE = 'student_eja_completion:';

    public const POLICY_LOCK = 'eja_completion_policy_publication';

    public const RECOGNIZED = 'reconhecida';

    public const NOT_RECOGNIZED = 'nao_reconhecida';

    public const REASONS = [
        'integralizacao_confirmada',
        'carga_insuficiente',
        'evidencia_pendente',
        'revisao_academica',
    ];

    public function __construct(
        private readonly EjaCompletionEvidence $evidence,
        private readonly EjaCompletionAccess $access,
        private readonly TwoFactorSession $twoFactor,
        private readonly AuditTrail $audit,
    ) {}

    /**
     * Leitura restrita aos registros da própria escola.
     * Não representa necessariamente a última versão de toda a rede.
     */
    public function latestForSchool(
        Request $request,
        string $schoolId,
        string $studentId,
    ): ?StudentEjaCompletionVersion {
        $municipality = app(TenantContext::class)->current();

        abort_unless($municipality !== null, 403);

        $actor = $this->actor($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);

        Gate::forUser($actor)->authorize(
            'viewEjaCompletion',
            [$school, $municipality]
        );

        abort_unless(
            StudentEnrollment::query()
                ->where('student_id', $studentId)
                ->where('school_id', $school->id)
                ->exists(),
            404
        );

        return StudentEjaCompletionVersion::query()
            ->where('school_id', $school->id)
            ->where('student_id', $studentId)
            ->orderByDesc('version')
            ->first();
    }

    /**
     * Confirma nova versão da decisão acadêmica, não emite certificado.
     *
     * expectedVersion = 0 indica que ainda não existe decisão.
     * selections contém somente unit_id, source_type e source_id.
     */
    public function confirm(
        Request $request,
        string $schoolId,
        string $enrollmentId,
        int $expectedVersion,
        string $decision,
        string $reasonCode,
        ?string $completedOn,
        array $selections,
        ?string $expectedPolicyId = null,
    ): StudentEjaCompletionVersion {
        $municipality = app(TenantContext::class)->current();

        abort_unless($municipality !== null, 403);

        $actor = $this->actor($request);
        $school = School::query()->where('status', 'active')->findOrFail($schoolId);

        Gate::forUser($actor)->authorize(
            'confirmEjaCompletion',
            [$school, $municipality]
        );

        abort_unless(
            $this->twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor),
            403
        );

        Validator::make([
            'enrollment_id' => $enrollmentId,
            'expected_version' => $expectedVersion,
            'decision' => $decision,
            'reason_code' => $reasonCode,
            'completed_on' => $completedOn,
        ], [
            'enrollment_id' => ['required', 'uuid'],
            'expected_version' => ['required', 'integer', 'min:0', 'max:2147483646'],
            'decision' => ['required', 'in:reconhecida,nao_reconhecida'],
            'reason_code' => ['required', 'in:'.implode(',', self::REASONS)],
            'completed_on' => [
                'nullable',
                'date_format:Y-m-d',
                'before_or_equal:today',
                'required_if:decision,reconhecida',
                'prohibited_if:decision,nao_reconhecida',
            ],
        ])->validate();

        if (($decision === self::RECOGNIZED)
            !== ($reasonCode === 'integralizacao_confirmada')) {
            self::reject('reason_code', 'Motivo incompatível com a decisão.');
        }

        $selections = EjaCompletionUnits::selections($selections);

        return DB::connection('tenant')->transaction(function () use (
            $request,
            $municipality,
            $schoolId,
            $enrollmentId,
            $expectedVersion,
            $decision,
            $reasonCode,
            $completedOn,
            $selections,
            $expectedPolicyId,
        ): StudentEjaCompletionVersion {
            $db = DB::connection('tenant');

            // Ordem de travas: política, estudante e fontes acadêmicas.
            // A publicação administrativa usa trava exclusiva neste namespace.
            $db->selectOne(
                'SELECT pg_advisory_xact_lock_shared(hashtextextended(?, 0))',
                [self::POLICY_LOCK]
            );

            $candidate = StudentEnrollment::query()
                ->where('school_id', $schoolId)
                ->findOrFail($enrollmentId);

            $studentId = $candidate->student_id;

            // Mesmo namespace do gatilho de encadeamento da 000097.
            $db->selectOne(
                'SELECT pg_advisory_xact_lock(hashtextextended(?, 0))',
                [self::LOCK_NAMESPACE.$studentId]
            );

            $actor = $this->actor($request);

            $networkIds = collect($selections)
                ->where('source_type', 'rede')
                ->pluck('source_id')
                ->push($enrollmentId)
                ->unique()
                ->sort()
                ->values();

            $candidates = StudentEnrollment::query()
                ->where('school_id', $schoolId)
                ->where('student_id', $studentId)
                ->whereIn('id', $networkIds)
                ->get()
                ->keyBy('id');

            if ($candidates->count() !== $networkIds->count()) {
                self::reject(
                    'recognized_units',
                    'Uma das fontes não pertence ao percurso escolar autorizado.'
                );
            }

            if ($candidates->contains(
                fn (StudentEnrollment $entry): bool => $entry->school_class_id === null
            )) {
                self::reject('enrollment_id', 'Matrícula sem turma vinculada.');
            }

            // Ordem compatível com o fechamento acadêmico e a mudança
            // de alocação: turmas, escola, anos, Censo, fechamento,
            // estudante, matrículas e resultados.
            $classIds = $candidates->pluck('school_class_id')
                ->unique()->sort()->values();

            $classes = SchoolClass::query()
                ->whereIn('id', $classIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $school = School::query()
                ->where('status', 'active')
                ->sharedLock()
                ->findOrFail($schoolId);

            $yearIds = $candidates->pluck('school_year_id')
                ->unique()->sort()->values();

            $years = SchoolYear::query()
                ->whereIn('id', $yearIds)
                ->orderBy('id')
                ->sharedLock()
                ->get()
                ->keyBy('id');

            SchoolClassCensus::query()
                ->whereIn('school_class_id', $classIds)
                ->orderBy('school_class_id')
                ->sharedLock()
                ->get();

            ClassYearClosure::query()
                ->whereIn('school_class_id', $classIds)
                ->orderBy('school_class_id')
                ->lockForUpdate()
                ->get();

            Student::query()
                ->lockForUpdate()
                ->findOrFail($studentId);

            $entries = StudentEnrollment::query()
                ->where('school_id', $schoolId)
                ->where('student_id', $studentId)
                ->whereIn('id', $networkIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($entries->count() !== $networkIds->count()) {
                self::reject('enrollment_id', 'Percurso escolar alterado. Confira novamente.');
            }

            foreach ($entries as $entry) {
                $original = $candidates->get($entry->id);
                $class = $classes->get($entry->school_class_id);
                $year = $years->get($entry->school_year_id);

                if ($original === null
                    || $entry->school_class_id !== $original->school_class_id
                    || $entry->school_year_id !== $original->school_year_id
                    || $class === null
                    || $year === null
                    || $year->status === 'planned'
                    || $class->school_id !== $schoolId
                    || $class->school_year_id !== $year->id) {
                    self::reject(
                        'enrollment_id',
                        'Vínculo acadêmico alterado ou indisponível.'
                    );
                }

                $entry->setRelation('schoolClass', $class);
                $entry->setRelation('schoolYear', $year);
            }

            Gate::forUser($actor)->authorize(
                'confirmEjaCompletion',
                [$school, $municipality]
            );

            abort_unless(
                $this->twoFactor->isRecentlyVerifiedWithoutBypass($request, $actor),
                403
            );

            $policy = EjaCompletionPolicy::query()
                ->where('inep_stage_code', 70)
                ->orderByDesc('version')
                ->first();

            if ($policy === null) {
                self::reject(
                    'decision',
                    'Não existe configuração municipal aprovada para a EJA.'
                );
            }

            if ($expectedPolicyId !== null && $policy->id !== $expectedPolicyId) {
                self::reject(
                    'decision',
                    'A política municipal mudou. Reabra a conferência antes de confirmar.'
                );
            }

            abort_unless(
                $this->access->confirmUnderPolicy(
                    $actor,
                    $school,
                    $municipality,
                    $policy
                ),
                403
            );

            $terminal = $entries->get($enrollmentId);

            if (! $this->evidence->isSecondSegment($terminal)
                || ! in_array($terminal->status, ['active', 'completed'], true)) {
                self::reject(
                    'enrollment_id',
                    'Somente matrícula coerente de turma 70 admite esta decisão.'
                );
            }

            $previous = StudentEjaCompletionVersion::query()
                ->where('student_id', $studentId)
                ->orderByDesc('version')
                ->first();

            // A transferência da responsabilidade por uma decisão existente
            // entre escolas depende de fluxo específico futuro.
            if ($previous !== null && $previous->school_id !== $schoolId) {
                self::reject(
                    'expected_version',
                    'A revisão não está disponível no escopo escolar atual.'
                );
            }

            if (($previous?->version ?? 0) !== $expectedVersion) {
                self::reject(
                    'expected_version',
                    'A decisão mudou. Confira a versão atual antes de confirmar.'
                );
            }

            $requirements = EjaCompletionUnits::requirements(
                $policy->curricular_requirements,
                $policy->required_minutes
            );

            $componentIds = collect($requirements)
                ->pluck('component_id')
                ->unique()
                ->values();

            if (CurricularComponent::query()->whereIn('id', $componentIds)->count()
                !== $componentIds->count()) {
                self::reject(
                    'decision',
                    'A configuração municipal contém componente curricular indisponível.'
                );
            }

            $academic = null;

            if ($decision === self::RECOGNIZED) {
                $academic = $this->evidence->approvedResult($terminal);

                if ($completedOn < $terminal->schoolYear->start_date->toDateString()
                    || $completedOn > $terminal->schoolYear->end_date->toDateString()
                    || $completedOn > $academic['closure']->closed_at->toDateString()) {
                    self::reject(
                        'completed_on',
                        'A data de conclusão é incompatível com o percurso acadêmico.'
                    );
                }
            }

            $compiled = EjaCompletionUnits::compile(
                $requirements,
                $selections,
                function (array $requirement, array $selection) use (
                    $entries,
                    $terminal,
                ): array {
                    if ($selection['source_type'] === 'rede') {
                        $source = $entries->get($selection['source_id']);

                        if ($source === null
                            || (int) $source->schoolYear->year
                                > (int) $terminal->schoolYear->year) {
                            self::reject(
                                'recognized_units',
                                'Fonte acadêmica posterior ou indisponível.'
                            );
                        }

                        return $this->evidence->network(
                            $source,
                            $requirement
                        );
                    }

                    return $this->evidence->prior(
                        $terminal,
                        $requirement,
                        $selection
                    );
                }
            );

            $recognizedMinutes = $compiled['total'];

            if ($decision === self::RECOGNIZED
                && ($recognizedMinutes < $policy->required_minutes
                    || ! $compiled['complete'])) {
                self::reject(
                    'recognized_units',
                    'A carga horária e todos os requisitos curriculares precisam estar integralizados.'
                );
            }

            if ($reasonCode === 'carga_insuficiente'
                && $recognizedMinutes >= $policy->required_minutes) {
                self::reject(
                    'reason_code',
                    'A carga reconhecida não é compatível com o motivo selecionado.'
                );
            }

            // Hash canônico; a ordem da seleção enviada não muda a evidência.
            // A política é imutável e seu identificador permanece referenciado.
            $hash = TranscriptFingerprint::fromSnapshot([
                'contract_version' => 1,
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'school_year_id' => $terminal->school_year_id,
                'enrollment_id' => $terminal->id,
                'policy_id' => $policy->id,
                'policy_version' => $policy->version,
                'stage_code' => 70,
                'decision' => $decision,
                'reason_code' => $reasonCode,
                'completed_on' => $completedOn,
                'required_minutes' => $policy->required_minutes,
                'recognized_minutes' => $recognizedMinutes,
                'requirements' => array_values($requirements),
                'units' => $compiled['units'],
                'terminal_result' => $academic === null ? null : [
                    'id' => $academic['result']->id,
                    'confirmed_at' => $academic['result']->confirmed_at->toIso8601String(),
                    'assessment_policy_id' => $academic['result']->assessment_policy_id,
                    'assessment_input_hash' => $academic['result']->assessment_input_hash,
                    'closed_at' => $academic['closure']->closed_at->toIso8601String(),
                ],
            ]);

            // A política é somente leitura para o papel web.
            // Não confirmar silenciosamente se outra versão entrou em uso.
            if (EjaCompletionPolicy::query()
                ->orderByDesc('version')
                ->value('id') !== $policy->id) {
                self::reject(
                    'decision',
                    'A configuração municipal mudou. Confira novamente.'
                );
            }

            $version = StudentEjaCompletionVersion::query()->create([
                'id' => (string) Str::uuid(),
                'student_id' => $studentId,
                'school_id' => $schoolId,
                'school_year_id' => $terminal->school_year_id,
                'student_enrollment_id' => $terminal->id,
                'policy_id' => $policy->id,
                'inep_stage_code' => 70,
                'version' => $expectedVersion + 1,
                'previous_version_id' => $previous?->id,
                'decision' => $decision,
                'required_minutes' => $policy->required_minutes,
                'recognized_minutes' => $recognizedMinutes,
                'completed_on' => $completedOn,
                'recognized_units' => $compiled['units'],
                'evidence_sha256' => $hash,
                'reason_code' => $reasonCode,
                'confirmed_by' => $actor->id,
            ]);

            $this->audit->record(
                'tenant',
                $decision === self::RECOGNIZED
                    ? 'academic.eja_completion.recognized'
                    : 'academic.eja_completion.not_recognized',
                StudentEjaCompletionVersion::class,
                $version->id,
                null,
                null,
                $actor->id
            );

            return $version->refresh();
        }, 3);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        $actor = $actor->fresh();

        abort_unless($actor !== null && $actor->status === 'active', 403);

        return $actor;
    }

    private static function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([
            $field => $message,
        ]);
    }
}
