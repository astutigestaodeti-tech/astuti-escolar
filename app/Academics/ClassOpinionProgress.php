<?php

namespace App\Academics;

use App\Models\Tenant\AcademicPeriod;
use App\Models\Tenant\AssessmentPolicy;
use App\Models\Tenant\DescriptiveAssessment;
use App\Models\Tenant\SchoolClassCensus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Projeção por turma e etapa: nenhum nome ou identificador de aluno sai da agregação. */
final class ClassOpinionProgress
{
    public function summarize(Collection $classes): Collection
    {
        if ($classes->isEmpty()) {
            return collect();
        }

        $years = $classes->pluck('school_year_id')->unique()->values();
        $today = today('America/Sao_Paulo');
        $periods = AcademicPeriod::query()->whereIn('school_year_id', $years)->orderBy('number')->get()->groupBy('school_year_id')
            ->map(fn (Collection $items) => $items->first(fn (AcademicPeriod $item): bool => $today->betweenIncluded($item->starts_on, $item->ends_on)) ?? $items->first());
        $policies = AssessmentPolicy::query()->whereIn('school_year_id', $years)->orderByDesc('version')->get()->groupBy('school_year_id')
            ->map(fn (Collection $items): Collection => $items->unique('stage_group')->keyBy('stage_group'));
        $codes = SchoolClassCensus::query()->whereIn('school_class_id', $classes->pluck('id'))->pluck('inep_stage_code', 'school_class_id');

        $opinion = app(EnrollmentAcademicPath::class)->provenance(DescriptiveAssessment::query())
            ->whereColumn('descriptive_assessments.student_enrollment_id', 'e.id')
            ->whereIn('descriptive_assessments.academic_period_id', $periods->filter()->pluck('id'))
            ->selectRaw('1');
        $counts = DB::connection('tenant')->table('student_enrollments as e')
            ->join('students as s', 's.id', '=', 'e.student_id')
            ->join('school_classes as c', function ($join): void {
                $join->on('c.id', '=', 'e.school_class_id')->on('c.school_id', '=', 'e.school_id')
                    ->on('c.school_year_id', '=', 'e.school_year_id');
            })
            ->whereIn('c.id', $classes->pluck('id'))
            ->where('e.status', 'active')->whereNull('e.deleted_at')->whereNull('s.deleted_at')
            ->select('c.id as class_id', 'e.inep_stage_code')
            ->selectRaw('count(*) AS total')
            ->selectRaw('count(*) FILTER (WHERE EXISTS ('.$opinion->toSql().')) AS completed', $opinion->getBindings())
            ->groupBy('c.id', 'e.inep_stage_code')->get()->groupBy('class_id');

        $calculation = app(AssessmentCalculation::class);

        return $classes->map(function ($class) use ($counts, $codes, $policies, $periods, $calculation): array {
            $classCode = $codes->get($class->id);
            $classCode = $classCode === null ? null : (int) $classCode;
            $policy = $policies->get($class->school_year_id, collect());
            $total = $eligible = $completed = 0;
            foreach ($counts->get($class->id, collect()) as $row) {
                $code = $classCode === null || in_array($classCode, [22, 23, 56], true)
                    ? ($row->inep_stage_code === null ? null : (int) $row->inep_stage_code) : $classCode;
                $total += (int) $row->total;
                if (AssessmentProvenance::hasOpinion($calculation->forGroup($policy, AssessmentStage::group($code)))) {
                    $eligible += (int) $row->total;
                    $completed += (int) $row->completed;
                }
            }
            $hasOpinion = $eligible > 0 || AssessmentProvenance::hasOpinion($calculation->forGroup($policy, AssessmentStage::group($classCode)));

            return ['class' => $class, 'period' => $periods->get($class->school_year_id), 'total' => $total,
                'eligible' => $eligible, 'completed' => $completed, 'hasOpinion' => $hasOpinion];
        });
    }
}
