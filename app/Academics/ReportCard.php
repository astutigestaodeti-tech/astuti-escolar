<?php

namespace App\Academics;

use App\Attendance\DailyAttendancePath;
use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;

class ReportCard
{
    /**
     * Média aritmética apenas das notas efetivamente lançadas, sem zeros para
     * períodos não avaliados. Nunca confundir resultado parcial com aprovação.
     */
    public function build(School $school, SchoolYear $year, StudentEnrollment $enrollment, bool $includeTransfers = true, ?AcademicPeriod $through = null): array
    {
        $periods = AcademicPeriod::query()->where('school_year_id', $year->id)
            ->orderBy('number')->get();
        $final = $periods->isNotEmpty() && $periods->every(fn (AcademicPeriod $period): bool => $period->closed_at !== null)
            && ($through === null || $periods->last()?->id === $through->id);
        if ($through !== null) {
            $periods = $periods->where('number', '<=', $through->number)->values();
        }

        $entries = app(EnrollmentAcademicPath::class)->scope(GradeEntry::query(), collect([$enrollment->id]))
            ->whereIn('academic_period_id', $periods->pluck('id'))
            ->get();

        $calculation = app(AssessmentCalculation::class);
        $supplemental = $calculation->supplemental($enrollment->school_class_id, collect([$enrollment->id]), $periods, true);
        $attempts = $supplemental['attempts']->get($enrollment->id, collect());
        $componentIds = $entries->pluck('curricular_component_id')->merge($attempts->pluck('curricular_component_id'))->unique();
        $components = CurricularComponent::query()
            ->where(function ($query) use ($componentIds): void {
                $query->where('active', true)->orWhereIn('id', $componentIds);
            })
            ->orderBy('display_order')->orderBy('name')->get();

        $gradeMap = $entries->groupBy('curricular_component_id');
        $classCode = $enrollment->schoolClass === null ? null : AssessmentStage::classCode($enrollment->schoolClass);
        $policy = $calculation->forEnrollment($calculation->policies($year->id), $classCode, $enrollment);
        $minimum = $policy['minimum'];
        $rows = $components->map(function (CurricularComponent $component) use ($periods, $gradeMap, $minimum, $policy, $final, $calculation, $supplemental, $attempts): array {
            $calculated = $calculation->componentResult($gradeMap->get($component->id, collect()), $periods, $policy,
                $supplemental['instruments']->where('curricular_component_id', $component->id), $attempts->where('curricular_component_id', $component->id), $final);
            $marks = [];
            foreach ($periods as $period) {
                $marks[$period->id] = $calculated['marks'][$period->number];
            }
            $mean = $calculated['mean'];

            return [
                'component' => $component,
                'marks' => $marks,
                'mean' => $mean,
                'calculation' => $calculated,
                'below' => $mean !== null && $mean < $minimum,
                'status' => $mean === null ? 'Sem lançamento' : (
                    $mean < $minimum ? 'Abaixo da média' : 'Em acompanhamento'
                ),
            ];
        });

        // Somente marcas oficiais do vínculo; a origem comprovada continua
        // separada no bloco de transferências, sem somar duas vezes.
        $frequency = app(DailyAttendancePath::class)->localTotals($year, collect([$enrollment]), $through?->ends_on ?? $year->end_date)->get($enrollment->id);
        $sessions = (int) ($frequency?->total ?? 0);
        $present = (int) ($frequency?->present ?? 0);

        return [
            'periods' => $periods,
            'descriptive' => app(AssessmentProvenance::class)->descriptive($enrollment, $periods, $policy, true),
            'internalTransfers' => $includeTransfers ? app(AssessmentProvenance::class)->internal($enrollment, $year, $this, $through) : collect(),
            'externalTransfers' => app(AssessmentProvenance::class)->external($enrollment, $periods, true),
            'rows' => $rows,
            'minimum' => $minimum,
            'policy' => $policy,
            'sessions' => $sessions,
            'present' => $present,
            'justified' => (int) ($frequency?->justified ?? 0),
            'frequency' => AssessmentCalculation::attendance($frequency, $policy),
            'openPeriods' => $periods->filter(fn (AcademicPeriod $period): bool => $period->closed_at === null),
        ];
    }
}
