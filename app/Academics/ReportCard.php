<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\CurricularComponent;
use App\Models\Tenant\GradeEntry;
use App\Models\Tenant\School;
use App\Models\Tenant\SchoolYear;
use App\Models\Tenant\StudentEnrollment;
use Illuminate\Support\Facades\DB;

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

        $entries = GradeEntry::query()->where('student_enrollment_id', $enrollment->id)
            ->where('school_class_id', $enrollment->school_class_id)
            ->whereIn('academic_period_id', $periods->pluck('id'))
            ->get();

        $calculation = app(AssessmentCalculation::class);
        $supplemental = $calculation->supplemental($enrollment->school_class_id, collect([$enrollment->id]), $periods);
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

        // A frequência vem da chamada diária existente. Justificadas contam
        // como ausência no percentual, igual ao relatório mensal da escola.
        $frequency = DB::connection('tenant')->table('attendance_marks as marca')
            ->join('attendance_sessions as sessao', 'sessao.id', '=', 'marca.attendance_session_id')
            ->join('school_classes as turma', 'turma.id', '=', 'sessao.school_class_id')
            ->where('marca.student_id', $enrollment->student_id)
            ->where('turma.school_id', $school->id)
            ->where('turma.school_year_id', $year->id)
            ->whereBetween('sessao.attendance_date', [
                $year->start_date->toDateString(),
                min(today()->toDateString(), $year->end_date->toDateString(), $through?->ends_on->toDateString() ?? $year->end_date->toDateString()),
            ])
            ->selectRaw("count(*) as total, sum(case when marca.status = 'present' then 1 else 0 end) as presentes")
            ->first();

        $sessions = (int) ($frequency?->total ?? 0);
        $present = (int) ($frequency?->presentes ?? 0);

        return [
            'periods' => $periods,
            'descriptive' => app(AssessmentProvenance::class)->descriptive($enrollment, $periods, $policy),
            'internalTransfers' => $includeTransfers ? app(AssessmentProvenance::class)->internal($enrollment, $year, $this, $through) : collect(),
            'externalTransfers' => app(AssessmentProvenance::class)->external($enrollment, $periods),
            'rows' => $rows,
            'minimum' => $minimum,
            'policy' => $policy,
            'sessions' => $sessions,
            'present' => $present,
            'frequency' => $sessions > 0 ? round(100 * $present / $sessions, 1) : null,
            'openPeriods' => $periods->filter(fn (AcademicPeriod $period): bool => $period->closed_at === null),
        ];
    }
}
