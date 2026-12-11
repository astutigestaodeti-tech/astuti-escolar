<?php

namespace App\Documents;

use App\Academics\AssessmentCalculation;
use App\Academics\AssessmentStage;
use App\Academics\YearEndResults;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\CurriculumMatrix;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use App\Models\Tenant\StudentPriorSchoolYear;
use App\Models\Tenant\WeeklyLessonSchedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EjaCompletionEvidence
{
    public function __construct(
        private readonly YearEndResults $results,
    ) {}

    public function isSecondSegment(StudentEnrollment $entry): bool
    {
        $class = $entry->schoolClass;

        if ($class === null
            || $class->trashed()
            || $class->school_id !== $entry->school_id
            || $class->school_year_id !== $entry->school_year_id
            || AssessmentStage::classCode($class) !== 70) {
            return false;
        }

        $classification = EjaCertificateStage::forEnrollment($entry);

        return $classification['modality'] === 'eja'
            && $classification['segment'] === 'segundo'
            && $classification['impediment'] === 'conclusao_integral_nao_comprovada';
    }

    /**
     * Reutiliza o resultado existente, sem alterar sua regra ou seus registros.
     *
     * @return array{
     *     result: StudentFinalResult,
     *     closure: ClassYearClosure,
     *     record: array
     * }
     */
    public function approvedResult(
        StudentEnrollment $entry,
        bool $lock = true,
    ): array {
        if (! $this->isSecondSegment($entry)
            || ! in_array($entry->status, ['active', 'completed'], true)) {
            self::reject('A matrícula não pertence ao segundo segmento elegível da EJA.');
        }

        $class = $entry->schoolClass;

        $closure = ClassYearClosure::query()
            ->whereKey($class->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($closure === null
            || $closure->closed_at === null
            || $closure->closed_at->isFuture()) {
            self::reject('A turma precisa estar efetivamente fechada.');
        }

        $result = StudentFinalResult::query()
            ->where('student_enrollment_id', $entry->id)
            ->where('school_class_id', $class->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($result === null
            || $result->result !== 'aprovado'
            || $result->confirmed_by === null
            || $result->confirmed_at === null
            || $result->confirmed_at->isFuture()
            || $result->confirmed_at->gt($closure->closed_at)
            || $result->assessment_needs_review) {
            self::reject('É necessário resultado aprovado, confirmado e sem revisão pendente.');
        }

        $data = $this->results->forClass($class, false);
        $record = $data['records']->firstWhere('enrollment.id', $entry->id);

        if (! $data['allPeriodsClosed']
            || $record === null
            || $record['needsReview']
            || $record['confirmed']?->id !== $result->id) {
            self::reject('O resultado acadêmico precisa ser conferido novamente.');
        }

        return [
            'result' => $result,
            'closure' => $closure,
            'record' => $record,
        ];
    }

    /**
     * A matrícula de origem é obtida de consulta previamente delimitada
     * ao estudante e à escola, dentro da transação.
     */
    public function network(
        StudentEnrollment $entry,
        array $requirement,
        bool $lock = true,
    ): array {
        $academic = $this->approvedResult($entry, $lock);
        $result = $academic['result'];
        $record = $academic['record'];

        $componentId = $requirement['component_id'];

        // Sem equivalência automática de conceito ou parecer em nota.
        // Essas formas precisam de reconhecimento documental específico.
        $mean = $record['averages'][$componentId] ?? null;

        if (! AssessmentCalculation::numeric($record['policy'])
            || $mean === null
            || $mean < $record['policy']['minimum']) {
            self::reject('Não há aprovação numérica comprovada no componente curricular.');
        }

        $schedules = WeeklyLessonSchedule::query()
            ->where('school_class_id', $entry->school_class_id)
            ->orderBy('version')
            ->get();

        $matrixIds = $schedules->pluck('curriculum_matrix_id')
            ->unique()
            ->values();

        // Não presumir qual matriz foi cursada quando a oferta é ambígua.
        if ($matrixIds->count() !== 1) {
            self::reject('A matriz curricular da fonte exige conferência.');
        }

        $matrix = CurriculumMatrix::query()
            ->where('school_year_id', $entry->school_year_id)
            ->where('inep_stage_code', 70)
            ->find($matrixIds->first());

        if ($matrix === null) {
            self::reject('A fonte não possui matriz curricular EJA compatível.');
        }

        $components = collect($matrix->components)
            ->where('component_id', $componentId)
            ->values();

        if ($components->count() !== 1) {
            self::reject('Componente curricular não identificado de forma inequívoca na matriz.');
        }

        $capacity = self::hoursToMinutes(
            $components->first()['hours'] ?? null
        );

        if ($capacity < 1) {
            self::reject('Carga curricular da fonte não comprovada.');
        }

        $grades = GradeEntry::query()
            ->where('student_enrollment_id', $entry->id)
            ->where('school_class_id', $entry->school_class_id)
            ->where('curricular_component_id', $componentId)
            ->orderBy('id')
            ->get()
            ->map(fn (GradeEntry $grade): array => [
                'id' => $grade->id,
                'period_id' => $grade->academic_period_id,
                'grade' => $grade->grade,
                'absences' => $grade->absences,
                'updated_at' => $grade->updated_at?->toIso8601String(),
            ])->all();

        $hash = TranscriptFingerprint::fromSnapshot([
            'source_type' => 'rede',
            'enrollment_id' => $entry->id,
            'class_id' => $entry->school_class_id,
            'stage_code' => 70,
            'final_result_id' => $result->id,
            'confirmed_at' => $result->confirmed_at->toIso8601String(),
            'closed_at' => $academic['closure']->closed_at->toIso8601String(),
            'assessment_policy_id' => $result->assessment_policy_id,
            'assessment_input_hash' => $result->assessment_input_hash,
            'component_id' => $componentId,
            'component_mean' => $mean,
            'frequency' => $record['frequency'],
            'matrix_id' => $matrix->id,
            'matrix_version' => $matrix->version,
            'capacity_minutes' => $capacity,
            'schedule_versions' => $schedules->map(
                fn (WeeklyLessonSchedule $schedule): array => [
                    'id' => $schedule->id,
                    'version' => $schedule->version,
                ]
            )->all(),
            'grades' => $grades,
        ]);

        // Uma mesma aprovação anual de componente não pode ser usada
        // como se comprovasse dois módulos curriculares distintos.
        $key = 'rede:'.$entry->id.':'.$componentId;

        return [
            'source_sha256' => $hash,
            'source_revision' => $matrix->version,
            'matrix_id' => $matrix->id,
            'budget_key' => $key,
            'capacity_minutes' => $capacity,
            'exclusive_key' => $key,
        ];
    }

    /**
     * Reconhecimento expresso de estudos anteriores pelo responsável escolar.
     * A mera existência de uma nota externa não gera crédito de horas.
     */
    public function prior(
        StudentEnrollment $terminal,
        array $requirement,
        array $selection,
        bool $lock = true,
    ): array {
        $prior = StudentPriorSchoolYear::query()
            ->where('student_id', $terminal->student_id)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->find($selection['source_id']);

        if ($prior === null
            || $prior->confirmed_by === null
            || $prior->confirmed_at === null
            || $prior->confirmed_at->isFuture()
            || $prior->source_type === null
            || $prior->source_reference === null
            || trim($prior->source_reference) === ''
            || $prior->school_year >= (int) $terminal->schoolYear->year) {
            self::reject('Registro de estudos anteriores sem comprovação suficiente.');
        }

        // Não contar o mesmo ano como registro externo e vínculo da rede.
        $overlap = StudentEnrollment::query()
            ->where('student_id', $terminal->student_id)
            ->whereHas(
                'schoolYear',
                fn ($query) => $query->where('year', $prior->school_year)
            )
            ->exists();

        if ($overlap) {
            self::reject('Registro anterior sobreposto a vínculo escolar da rede.');
        }

        if ($selection['source_type'] === 'aproveitamento_formal') {
            // Nesta primeira etapa, o aproveitamento formal deve estar
            // comprovado por ata referenciada e registro conferido.
            if ($prior->source_type !== 'ata') {
                self::reject('O aproveitamento formal exige referência à ata correspondente.');
            }
        } else {
            $component = CurricularComponent::query()
                ->find($requirement['component_id']);

            $grades = $prior->component_grades ?? [];

            if ($component === null
                || ! array_key_exists($component->name, $grades)
                || ! is_string($grades[$component->name])
                || trim($grades[$component->name]) === '') {
                self::reject('O registro anterior não identifica o componente reconhecido.');
            }
        }

        $capacity = self::hoursToMinutes($prior->workload_hours);

        if ($capacity < 1) {
            self::reject('A carga horária dos estudos anteriores não está comprovada.');
        }

        $revisionExists = DB::connection('tenant')
            ->table('student_prior_school_year_revisions')
            ->where('prior_school_year_id', $prior->id)
            ->where('revision_number', $prior->revision_number)
            ->exists();

        if (! $revisionExists) {
            self::reject('Revisão documental de origem indisponível.');
        }

        // Não persistir nome da escola de origem, notas, documentos,
        // pareceres ou referências textuais no JSON da integralização.
        $hash = TranscriptFingerprint::fromSnapshot([
            'prior_school_year_id' => $prior->id,
            'revision_number' => $prior->revision_number,
            'school_year' => $prior->school_year,
            'source_type' => $prior->source_type,
            'confirmed_at' => $prior->confirmed_at->toIso8601String(),
            'capacity_minutes' => $capacity,
        ]);

        // Os dois tipos de reconhecimento compartilham o mesmo limite.
        // Alterar o tipo não permite duplicar as horas da fonte.
        return [
            'source_sha256' => $hash,
            'source_revision' => $prior->revision_number,
            'matrix_id' => null,
            'budget_key' => 'anterior:'.$prior->id,
            'capacity_minutes' => $capacity,
            'exclusive_key' => null,
        ];
    }

    private static function hoursToMinutes(mixed $hours): int
    {
        if (! is_numeric($hours)
            || ! is_finite((float) $hours)
            || (float) $hours <= 0
            || (float) $hours > 99999.99) {
            return 0;
        }

        // Conversão conservadora, sem arredondar fração para cima.
        return (int) floor(((float) $hours * 60) + 0.000001);
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages([
            'recognized_units' => $message,
        ]);
    }
}
