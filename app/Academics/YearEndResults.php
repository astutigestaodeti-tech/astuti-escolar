<?php

namespace App\Academics;

use App\Attendance\AttendanceReview;
use App\Attendance\DailyAttendancePath;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\ClassYearClosure;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\SchoolClass;
use App\Models\Tenant\StudentEnrollment;
use App\Models\Tenant\StudentFinalResult;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class YearEndResults
{
    public const EXIT_LABELS = [
        'transferred' => 'Transferido',
        'left_network' => 'Transferido para fora da rede',
        'abandoned' => 'Abandono',
        'completed' => 'Matrícula concluída',
        'deceased' => 'Falecimento',
        'corrected_death' => 'Encerramento administrativo (óbito corrigido)',
    ];

    /**
     * Cálculo em lote. Mesma média do boletim: só notas lançadas compõem a
     * média, nunca se substitui período vazio por nota zero.
     * A decisão é apenas sugestão: nenhuma gravação acontece aqui.
     *
     * @return array{periods: Collection, components: Collection, records: Collection, closure: ClassYearClosure, minimum: float, attendanceMinimum: float, allPeriodsClosed: bool}
     */
    public function forClass(SchoolClass $class, bool $sameLink = true): array
    {
        $periods = AcademicPeriod::query()->where('school_year_id', $class->school_year_id)
            ->orderBy('number')->get();

        $enrollments = StudentEnrollment::query()
            ->where('school_id', $class->school_id)
            ->where('school_year_id', $class->school_year_id)
            ->where('school_class_id', $class->id)
            ->whereIn('status', ['active', ...array_keys(self::EXIT_LABELS)])
            ->whereHas('student', fn ($q) => $q->whereNull('deleted_at'))
            ->with('student:id,full_name')
            ->get()
            ->sortBy(fn (StudentEnrollment $item): string => Str::lower(Str::ascii($item->student->full_name)).'|'.$item->id)
            ->values();

        $ids = $enrollments->pluck('id');
        $gradeQuery = GradeEntry::query()->whereIn('academic_period_id', $periods->pluck('id'));
        $grades = $ids->isEmpty() ? collect() : ($sameLink
            ? app(EnrollmentAcademicPath::class)->scope($gradeQuery, $ids)
            : $gradeQuery->where('school_class_id', $class->id)->whereIn('student_enrollment_id', $ids))->get();
        $calculation = app(AssessmentCalculation::class);
        $supplemental = $calculation->supplemental($class->id, $ids, $periods, $sameLink);
        $usedComponentIds = $grades->pluck('curricular_component_id')
            ->merge($supplemental['attempts']->flatten(1)->pluck('curricular_component_id'))->unique();

        $components = CurricularComponent::query()
            ->where(fn ($q) => $q->where('active', true)->orWhereIn('id', $usedComponentIds))
            ->orderBy('display_order')->orderBy('name')->get();

        $infant = RenewalStage::isInfant($class);
        if ($infant) {
            $components = collect();
        }
        $byEnrollment = $grades->groupBy('student_enrollment_id');
        $year = $class->schoolYear;
        $marks = app(DailyAttendancePath::class)->localTotals($year, $enrollments, $year->end_date);

        $resultQuery = StudentFinalResult::query();
        $confirmed = $ids->isEmpty() ? collect() : ($sameLink
            ? app(EnrollmentAcademicPath::class)->scope($resultQuery, $ids)
            : $resultQuery->where('school_class_id', $class->id)->whereIn('student_enrollment_id', $ids))->get()->keyBy('student_enrollment_id');

        $allocationReview = $sameLink
            ? app(AttendanceReview::class)->flagged(StudentFinalResult::class, AttendanceReview::ALLOCATION_RESULT, $confirmed->pluck('id'))
            : collect();

        $policies = $calculation->policies($class->school_year_id);
        $classCode = AssessmentStage::classCode($class);
        $classPolicy = $calculation->forGroup($policies, AssessmentStage::group($classCode));
        $minGrade = $classPolicy['minimum'];
        $minAttendance = $classPolicy['attendance_minimum'];
        $final = $periods->isNotEmpty() && $periods->every(fn (AcademicPeriod $period): bool => $period->closed_at !== null);

        $noRetention = app(Literacy::class)->noRetention($class);

        $records = $enrollments->map(function (StudentEnrollment $enrollment) use (
            $byEnrollment, $components, $marks, $confirmed, $noRetention, $infant, $class, $calculation, $policies, $classCode, $periods, $final, $supplemental, $allocationReview
        ): array {
            $group = AssessmentStage::forEnrollment($classCode, $enrollment);
            $policy = $calculation->forGroup($policies, $group);
            $minGrade = $policy['minimum'];
            $minAttendance = $policy['attendance_minimum'];
            $infantEntry = $policy['compatible']
                ? ($group === 'infant' || $infant || (RenewalStage::isMulti($class) && in_array($enrollment->inep_stage_code, [1, 2], true)))
                : $group === 'infant';
            $entries = $byEnrollment->get($enrollment->id, collect())->groupBy('curricular_component_id');
            $studentAttempts = $supplemental['attempts']->get($enrollment->id, collect());
            $averages = [];
            $componentResults = [];
            $below = [];
            $pending = [];

            foreach ($infantEntry ? collect() : $components as $component) {
                $computed = $calculation->componentResult($entries->get($component->id, collect()), $periods, $policy,
                    $supplemental['instruments']->where('curricular_component_id', $component->id),
                    $studentAttempts->where('curricular_component_id', $component->id), $final);
                $componentResults[$component->id] = $computed;
                $average = $computed['mean'];
                $averages[$component->id] = $average;

                if ($average !== null && $average < $minGrade) {
                    $below[] = $component->name;
                } elseif ($average === null && ! $component->is_optional && $component->active) {
                    $pending[] = $component->name;
                }
            }

            $attendance = $marks->get($enrollment->id);
            $total = (int) ($attendance?->total ?? 0);
            $frequency = $total > 0 ? round(100 * (int) $attendance->present / $total, 1) : null;

            $reasons = [];
            if ($below !== []) {
                $reasons[] = 'Abaixo da média: '.implode(', ', $below);
            }
            if ($frequency !== null && $frequency < $minAttendance) {
                $reasons[] = 'Frequência '.number_format($frequency, 1, ',', '.').'% inferior a '.number_format($minAttendance, 1, ',', '.').'%';
            }

            if ($enrollment->status !== 'active') {
                $suggestion = null;
                $reasons = ['Situação da matrícula preservada: '.self::EXIT_LABELS[$enrollment->status]];
            } elseif ($infantEntry) {
                $suggestion = 'aprovado';
                $reasons = ['Continuidade da educação infantil, sem avaliação para promoção ou retenção'];
            } elseif (! AssessmentCalculation::numeric($policy)) {
                $suggestion = 'cursando';
                $reasons[] = 'Forma de avaliação não numérica: aguarda registro e decisão pedagógica';
            } elseif ($reasons !== []) {
                $suggestion = $noRetention ? 'acompanhado' : 'retido';
                if ($noRetention) {
                    $reasons[] = 'Ciclo de alfabetização sem retenção: sugere-se aprovação com acompanhamento pedagógico';
                }
            } elseif ($pending !== [] || $frequency === null) {
                $suggestion = 'cursando';
                if ($pending !== []) {
                    $reasons[] = 'Sem nota em: '.implode(', ', $pending);
                }
                if ($frequency === null) {
                    $reasons[] = 'Sem frequência registrada';
                }
            } else {
                $suggestion = 'aprovado';
                $reasons[] = 'Médias e frequência atingiram os limites de referência';
            }

            $record = $confirmed->get($enrollment->id);
            $policyId = $policy['compatible'] ? null : $policy['id'];
            $inputHash = $calculation->inputHash($byEnrollment->get($enrollment->id, collect()), $supplemental['instruments'], $studentAttempts, $policy);

            return [
                'enrollment' => $enrollment,
                'policy' => $policy,
                'policy_id' => $policyId,
                'input_hash' => $inputHash,
                'needsReview' => $record !== null && ($record->assessment_needs_review || ($record->school_class_id !== $class->id && $allocationReview->contains($record->id)) || $record->assessment_policy_id !== $policyId || $record->assessment_input_hash !== $inputHash),
                'infant' => $infantEntry,
                'averages' => $averages,
                'component_results' => $componentResults,
                'frequency' => $frequency,
                'suggestion' => $suggestion,
                'reason' => implode('. ', $reasons),
                'confirmed' => $record,
                'exitLabel' => self::EXIT_LABELS[$enrollment->status] ?? null,
            ];
        });

        $periodCount = $periods->count();
        $closure = ClassYearClosure::query()->findOrFail($class->id);

        return [
            'infant' => $infant,
            'periods' => $periods,
            'components' => $components,
            'records' => $records,
            'closure' => $closure,
            'minimum' => $minGrade,
            'policy' => $classPolicy,
            'noRetention' => $noRetention,
            'attendanceMinimum' => $minAttendance,
            'allPeriodsClosed' => $periodCount === ($periods->first()?->kind === 'trimestre' ? 3 : 4)
                && $periods->every(fn (AcademicPeriod $period): bool => $period->closed_at !== null),
        ];
    }
}
